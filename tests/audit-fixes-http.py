"""Exercise manual fulfillment/COD/audit rules only against the fixture server."""
from pathlib import Path
from decimal import Decimal
import html
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parent.parent
BASE = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8089"
DB = sys.argv[2] if len(sys.argv) > 2 else ""
if not re.fullmatch(r"wbdv_verify_[0-9]{14}", DB):
    raise SystemExit("Supply a marked fixture database name.")
checks = 0


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def fixture(action, *args):
    result = subprocess.run(
        [r"C:\xampp\php\php.exe", str(ROOT / "tests/fixture-database.php"), action, DB, *args],
        capture_output=True, text=True
    )
    if result.returncode:
        raise AssertionError(result.stderr)


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def request(self, path, form=None, payload=None, csrf=None):
        body = urllib.parse.urlencode(form, doseq=True).encode() if form is not None else None
        headers = {}
        if payload is not None:
            body = json.dumps(payload).encode()
            headers = {"Content-Type": "application/json", "Accept": "application/json"}
        if csrf:
            headers["X-CSRF-Token"] = csrf
        try:
            response = self.opener.open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8"), response.geturl()

    def token(self, path):
        status, page, _ = self.request(path)
        check(status == 200, "Token page loads")
        match = re.search(r'name="csrf-token" content="([^"]+)"', page)
        if not match:
            match = re.search(r'name="_csrf" value="([^"]+)"', page)
        check(bool(match), "CSRF token exists")
        return html.unescape(match.group(1)), page

    def login(self, email, password):
        token, _ = self.token("/login.php")
        status, _, url = self.request("/login.php", form={
            "_csrf": token, "email": email, "password": password, "next": "account.php"
        })
        check(status == 200 and "/login.php" not in url, "Fixture sign-in")


guest = Client()
token, page = guest.token("/checkout.php")
for card_id in ("cardholder", "card-number", "card-expiry", "card-cvv"):
    tag = re.search(r'<input\b[^>]*id="' + card_id + r'"[^>]*>', page)
    check(bool(tag) and not re.search(r'\bname=', tag[0]),
          "Inline card field is excluded from native PHP form submission: " + card_id)
check('id="checkout-turnaround"' in page, "Checkout policy has a live update target")
barangays = json.loads((ROOT / "data/metro-manila-barangays.json").read_text("utf-8"))
payload = {
    "first_name": "Manual", "last_name": "Fixture", "email": "manual-fixture@example.test",
    "phone": "09123456789", "address": "12 Test St., Unit 3-A", "city": "Manila",
    "barangay": barangays["cities"]["Manila"][0], "barangay_custom": False, "zip": "1000",
    "payment_method": "cod", "submission_key": "c" * 48,
    "items": [{"slug": "printed-mattress-blue", "quantity": 1, "variant_id": None}],
}
for changes, field in [
    ({"barangay": "Marulas@%", "barangay_custom": True}, "barangay"),
    ({"payment_method": "card"}, "payment_method"),
]:
    status, body, _ = guest.request("/api.php?action=checkout_create",
        payload={**payload, **changes}, csrf=token)
    check(status == 422 and field in json.loads(body).get("field_errors", {}),
          "Server blocks invalid/unconfigured " + field)
status, body, _ = guest.request("/api.php?action=checkout_create", payload=payload, csrf=token)
check(status == 200, "COD fixture checkout")
order = json.loads(body)["order"]
ref = order["order_ref"]
order_id = order["id"]
receipt_path = "/" + order["receipt_url"]
tracking_path = "/track.php?" + urllib.parse.urlencode({"ref": ref, "email": payload["email"]})

admin = Client()
admin.login("admin@example.com", "admin123")
admin_token, _ = admin.token("/admin.php?tab=orders")
status, body, _ = admin.request("/admin.php?tab=orders", form={
    "_csrf": admin_token, "action": "cod_collect", "order_id": order_id
})
check(status == 200 and ("delivery" in body.lower() or "delivered" in body.lower()),
      "COD collection requires actual delivery")
status, body, _ = guest.request(receipt_path)
check("Order summary" in body and "Cash collected on delivery" not in body,
      "Rejected collection keeps unpaid receipt state")

for stage in ("Processing", "Preparing for Shipment", "Waiting for Courier Pickup", "Shipped"):
    status, body, _ = admin.request("/admin.php?tab=orders", form={
        "_csrf": admin_token, "action": "order_status", "order_id": order_id, "status": stage,
        "courier_name": "Fixture Courier", "courier_tracking_number": "FIXTURE-TRACK-1001",
    })
    check(status == 200, "Authorized next fulfillment stage " + stage)
fixture("age", ref)
status, body, _ = guest.request(tracking_path)
check(status == 200 and re.search(r'class="status-pill">Shipped<', body),
      "Old timestamp and tracking page visit do not auto-deliver")
status, _, _ = admin.request("/admin.php")
status, body, _ = guest.request(tracking_path)
check(re.search(r'class="status-pill">Shipped<', body),
      "Admin page visit does not mutate shipment status")
status, _, _ = admin.request("/admin.php?tab=orders", form={
    "_csrf": admin_token, "action": "order_status", "order_id": order_id, "status": "In Transit",
})
fixture("age", ref)
status, body, _ = guest.request(tracking_path)
check(re.search(r'class="status-pill">In Transit<', body),
      "Transit does not become delivery from elapsed time")
status, _, _ = admin.request("/admin.php?tab=orders", form={
    "_csrf": admin_token, "action": "order_status", "order_id": order_id, "status": "Delivered",
})
status, body, _ = guest.request(tracking_path)
check(re.search(r'class="status-pill">Delivered<', body), "Staff confirms actual delivery")
check("Delivery confirmed by authorized staff." in body, "Delivery history identifies confirmation")

limited = Client()
limited.login("staff@example.test", "fixture-password-123")
staff_token, _ = limited.token("/admin.php")
status, _, _ = limited.request("/admin.php?tab=orders", form={
    "_csrf": staff_token, "action": "cod_collect", "order_id": order_id,
})
check(status == 403, "Orders-only staff cannot assert cash collection")
for _ in range(2):
    status, _, _ = admin.request("/admin.php?tab=orders", form={
        "_csrf": admin_token, "action": "cod_collect", "order_id": order_id,
    })
    check(status == 200, "Authorized COD collection/retry")
status, body, _ = guest.request(receipt_path)
check("Cash collected on delivery" in body, "Receipt recognizes recorded COD cash")

fixture("fail-audit-on")
try:
    status, body, _ = admin.request("/admin.php?tab=categories", form={
        "_csrf": admin_token, "action": "category_save",
        "category_id": 0, "name": "Atomic Audit Fixture", "slug": "atomic-audit-fixture",
    })
finally:
    fixture("fail-audit-off")
status, categories, _ = admin.request("/admin.php?tab=categories")
check("Atomic Audit Fixture" not in categories, "Audit failure rolls back category creation through actual admin route")

status, audit, _ = admin.request("/audit-report.php?start=2000-01-01&end=2099-12-31")
check(status == 200 and "payment.cod_collected" in audit, "COD collection has a central audit event")
status, report, _ = admin.request("/sales-report.php?period=monthly&start=2000-01-01&end=2099-12-31")
check(status == 200 and "₱2,770.00" in report, "Collected COD contributes to merchandise sales; sandbox cards excluded")
status, health, _ = guest.request("/health.php")
check(status == 200 and json.loads(health).get("database") is True, "Deployment health confirms PHP/MySQL runtime")
print(f"{checks} manual fulfillment, COD, audit rollback and report HTTP checks passed.")
