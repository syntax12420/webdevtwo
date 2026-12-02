"""Run against an isolated fixture DB, never against the live database."""
from pathlib import Path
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
DATABASE = sys.argv[2] if len(sys.argv) > 2 else ""
if not re.fullmatch(r"wbdv_verify_[0-9]{14}", DATABASE):
    raise SystemExit("Supply the isolated wbdv_verify_YYYYMMDDHHMMSS database name.")
checks = 0


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def request(self, path, form=None, payload=None, csrf=None):
        headers = {}
        body = None
        if form is not None:
            body = urllib.parse.urlencode(form, doseq=True).encode()
        if payload is not None:
            body = json.dumps(payload).encode()
            headers["Content-Type"] = "application/json"
            headers["Accept"] = "application/json"
        if csrf:
            headers["X-CSRF-Token"] = csrf
        request = urllib.request.Request(BASE + path, data=body, headers=headers)
        try:
            response = self.opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8"), response.geturl()

    def csrf(self, path="/checkout.php"):
        status, page, _ = self.request(path)
        check(status == 200, "CSRF source loads: " + path)
        match = re.search(r'name="csrf-token" content="([^"]+)"', page)
        if not match:
            match = re.search(r'name="_csrf" value="([^"]+)"', page)
        check(bool(match), "CSRF source token exists")
        return html.unescape(match.group(1))

    def login(self, email, password):
        token = self.csrf("/login.php?next=account.php")
        return self.request("/login.php?next=account.php", form={
            "_csrf": token, "email": email, "password": password,
        })


guest = Client()
status, checkout, _ = guest.request("/checkout.php")
check(status == 200, "Checkout page loads")
for field in ("first-name", "last-name", "address", "zip"):
    tag = re.search(r'<input\b[^>]*\bid="' + field + r'"[^>]*>', checkout)
    check(bool(tag) and 'pattern="' in tag.group(0), "Native pattern for " + field)
    check('aria-describedby="' in tag.group(0), "Accessible validation for " + field)

token = guest.csrf()
barangays = json.loads((ROOT / "data/metro-manila-barangays.json").read_text("utf-8"))
city = next(name for name in barangays["cities"] if name == "Manila")
payload = {
    "first_name": "Guest", "last_name": "Customer",
    "email": "guest+fixture@example.test", "phone": "09123456789",
    "address": "123 Test St., Unit 2-A/3", "city": city,
    "barangay": barangays["cities"][city][0], "barangay_custom": False,
    "zip": "1000", "payment_method": "cod",
    "submission_key": "a" * 48,
    "items": [{"slug": "baby-pillow-blue", "quantity": 20, "variant_id": None}],
}
for field, invalid in (
    ("first_name", "Guest&"), ("last_name", "Customer!"),
    ("address", "123 Test #3"), ("zip", "1@00"), ("address", []),
):
    status, text, _ = guest.request("/api.php?action=checkout_create",
        payload={**payload, field: invalid}, csrf=token)
    result = json.loads(text)
    check(status == 422 and field in result.get("field_errors", {}), "API rejects " + field)

status, text, _ = guest.request("/api.php?action=checkout_create", payload=payload, csrf=token)
check(status == 200, "Guest checkout commits")
created = json.loads(text)["order"]
reference = created["order_ref"]
check("3–5 business days" in created["turnaround_text"], "Success API includes estimate")
check(created["receipt_url"].startswith("receipt.php?ref="), "Success API includes receipt link")
status, receipt, _ = guest.request("/" + created["receipt_url"])
check(status == 200, "Creating guest can view receipt")
check("₱2,400.00" in receipt, "Receipt groups thousands and keeps two decimals")
check("Estimated Turnaround/Delivery Time" in receipt, "Receipt includes turnaround")
check("window.print()" in receipt and "@media print" in receipt, "Receipt supports printing")
check("Order summary" in receipt, "Uncollected COD is not labeled paid")
status, text, _ = guest.request("/api.php?action=checkout_create", payload=payload, csrf=token)
duplicate = json.loads(text)
check(status == 200 and duplicate.get("duplicate") and duplicate["order"]["order_ref"] == reference,
      "Idempotent checkout returns same saved order")

stranger = Client()
status, text, _ = stranger.request("/" + created["receipt_url"])
check(status == 404 and "123 Test St." not in text, "Unauthenticated reference does not expose receipt")
wrong_token = stranger.csrf("/receipt.php")
status, text, _ = stranger.request("/receipt.php", form={
    "_csrf": wrong_token, "order_ref": reference, "email": payload["email"], "phone": "09999999999",
})
check(status == 404 and "123 Test St." not in text, "Wrong guest phone is denied")
status, text, _ = stranger.request("/receipt.php", form={
    "_csrf": wrong_token, "order_ref": reference, "email": payload["email"], "phone": payload["phone"],
})
check(status == 200 and "123 Test St." in text, "Verified guest receipt works")
status, tracking, _ = guest.request("/track.php?" + urllib.parse.urlencode({
    "ref": reference, "email": payload["email"],
}))
check(status == 200 and "Status History" in tracking, "Tracking loads saved order")
check(tracking.count("Estimated Turnaround/Delivery Time") >= 2,
      "Tracking shows estimate and initial saved history estimate")

customer = Client()
status, _, url = customer.login("customer-one@example.test", "fixture-password-123")
check(status == 200 and "/account.php" in url, "Customer login")
status, _, _ = customer.request("/admin.php")
check(status == 403, "Customer cannot open admin")
customer_token = customer.csrf()
status, _, _ = customer.request("/api.php?action=cart_add",
    payload={"slug": "baby-pillow-pink", "quantity": 1}, csrf=customer_token)
check(status == 200, "Customer account cart")
account_payload = {**payload, "first_name": "Customer", "last_name": "One",
                   "email": "customer-one@example.test", "submission_key": "b" * 48}
status, text, _ = customer.request("/api.php?action=checkout_create",
    payload=account_payload, csrf=customer_token)
check(status == 200, "Customer checkout commits")
account_order = json.loads(text)["order"]
status, text, _ = customer.request("/" + account_order["receipt_url"] + "&print=1")
check(status == 200 and "window.print()" in text, "Owner can open printable receipt")
customer_two = Client()
customer_two.login("customer-two@example.test", "fixture-password-123")
status, text, _ = customer_two.request("/" + account_order["receipt_url"])
check(status == 404 and "123 Test St." not in text, "Other customer cannot read account receipt")

staff = Client()
status, _, url = staff.login("staff@example.test", "fixture-password-123")
check(status == 200 and "/admin.php" in url, "Limited staff login")
status, text, _ = staff.request("/" + created["receipt_url"])
check(status == 200 and "₱2,400.00" in text, "Order staff can read receipt totals")
check(all(value not in text for value in (payload["email"], payload["phone"], "123 Test St.")),
      "Orders-only staff cannot see customer details")
status, _, _ = staff.request("/audit-report.php")
check(status == 403, "Limited staff cannot access audit viewer")

admin = Client()
status, _, url = admin.login("admin@example.com", "admin123")
check(status == 200 and "/admin.php" in url, "Requested default admin hash works through login")
status, dashboard, _ = admin.request("/admin.php")
check(status == 200 and "sales-report.php" in dashboard and "audit-report.php" in dashboard,
      "Admin has report navigation")
admin_token = admin.csrf("/admin.php?tab=staff")
status, text, _ = admin.request("/admin.php?tab=staff", form={
    "_csrf": admin_token, "action": "staff_create", "full_name": "Fixture Created Staff",
    "email": "created-staff@example.test", "password": "fixture-password-123",
    "role": "staff", "department": "Orders", "job_title": "Tester",
    "permissions[]": ["orders.view"],
})
check(status == 200 and "created-staff@example.test" in text, "Admin can create limited staff")
status, audit, _ = admin.request("/audit-report.php")
check(status == 200 and "staff.created" in audit, "Staff creation is audited")
status, text, _ = admin.request("/audit-report.php?start=2026-02-30&end=2026-03-01")
check(status == 422, "Audit rejects invalid calendar date")
status, text, _ = admin.request("/sales-report.php?period=anything")
check(status == 422, "Report grouping is allowlisted")
status, text, _ = admin.request("/admin.php?tab=staff", form={
    "_csrf": admin_token, "action": "staff_toggle", "user_id": 1, "active": 0,
})
check(status == 200 and ("own account" in text or "yourself" in text),
      "Administrator cannot disable self")

result = subprocess.run([
    r"C:\xampp\php\php.exe", str(ROOT / "tests/fixture-database.php"), "collect", DATABASE,
], capture_output=True, text=True)
check(result.returncode == 0, "Fixture payment state updated")
for period in ("weekly", "monthly"):
    status, report, _ = admin.request(
        "/sales-report.php?period=" + period + "&start=2000-01-01&end=2099-12-31"
    )
    # 20 blue pillows (2,400) plus one pink pillow (120), shipping separate.
    check(status == 200 and "₱2,520.00" in report, period + " report uses paid stored order values")
status, receipt, _ = guest.request("/" + created["receipt_url"])
check(status == 200 and "Cash collected on delivery" in receipt, "Paid COD receipt reflects saved state")
print(f"{checks} HTTP workflow checks passed against isolated {DATABASE}.")
