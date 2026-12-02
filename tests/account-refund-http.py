"""Customer refund submission through actual account/admin HTTP routes.

Run: python tests/account-refund-http.py
Owns and removes a marked fixture database and local PHP server. No live writes.
"""
from pathlib import Path
from datetime import datetime
import html
import http.cookiejar
import json
import os
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parent.parent
PHP = r"C:\xampp\php\php.exe"
DATABASE = "wbdv_verify_" + datetime.now().strftime("%Y%m%d%H%M%S")
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE}
checks = 0
prepared = False
server = None
log = tempfile.TemporaryFile()
BASE = ""


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def fixture(action):
    return subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                          cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


def sql(code):
    guard = """
    ini_set('session.save_path',sys_get_temp_dir());
    require 'includes/bootstrap.php'; $p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
       ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


def saved():
    return sql("""
    $tables=[];
    foreach(['refund_requests','tickets','ticket_messages','ticket_events','refund_review_events',
             'customer_notifications','audit_logs'] as $table)
        $tables[$table]=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();
    $tables['orders']=$p->query('SELECT id,order_ref,user_id,payment_status,fulfillment_status FROM orders ORDER BY id')->fetchAll();
    echo json_encode($tables);
    """)


def reset_rates():
    sql(" $p->exec('DELETE FROM rate_limits'); ")


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, form=None):
        body = urllib.parse.urlencode(form, doseq=True).encode() if form is not None else None
        try:
            response = self.opener.open(urllib.request.Request(BASE + path, data=body), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8"), response.geturl()

    def token(self, path="/account.php"):
        status, page, _ = self.request(path)
        check(status == 200, "Token source page loads")
        match = re.search(r'name="_csrf" value="([^"]+)"', page)
        if not match:
            match = re.search(r'name="csrf-token" content="([^"]+)"', page)
        check(bool(match), "CSRF token exists")
        return html.unescape(match[1])

    def login(self, email, password="fixture-password-123"):
        token = self.token("/login.php")
        status, _, url = self.request("/login.php", {
            "_csrf": token, "email": email, "password": password, "next": "account.php"})
        check(status == 200 and "/login.php" not in url, "Fixture account sign-in")

    def refund(self, order_id, reason, token=None):
        reset_rates()
        return self.request("/account.php", {
            "_csrf": token or self.token(), "action": "request_refund",
            "order_id": order_id, "reason": reason})


def order_card(page, order_id):
    match = re.search(r'<article\b[^>]*\bid="order-' + str(order_id) + r'"[^>]*>(.*?)</article>', page, re.S)
    check(bool(match), "Account order card exists")
    return match[1]


try:
    fixture("prepare")
    prepared = True
    fixture("users")
    orders = sql("""
    $one=(int)$p->query("SELECT id FROM users WHERE email='customer-one@example.test'")->fetchColumn();
    $two=(int)$p->query("SELECT id FROM users WHERE email='customer-two@example.test'")->fetchColumn();
    $result=[];
    foreach([
        ['delivered',$one,'Delivered','customer-one@example.test'],
        ['rollback',$one,'Delivered','customer-one@example.test'],
        ['unicode',$one,'Delivered','customer-one@example.test'],
        ['rejected',$one,'Delivered','customer-one@example.test'],
        ['pending',$one,'Order Received','customer-one@example.test'],
        ['other',$two,'Delivered','customer-two@example.test'],
        ['guest',null,'Delivered','guest@example.test'],
    ] as [$key,$user,$status,$email]){
        $ref='BBPT-'.strtoupper(bin2hex(random_bytes(9)));
        $p->prepare("INSERT INTO orders(order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status)
          VALUES (?,?, 'Fixture Customer',?,'09123456789','12 Test St','Barangay 1','Manila','1000',125,70,195,'cod','cod_collected',?)")
          ->execute([$ref,$user,$email,$status]);
        $id=(int)$p->lastInsertId();
        $p->prepare("INSERT INTO order_items(order_id,product_slug,product_name,image_path,unit_price,quantity,line_total) VALUES (?,'fixture-product','Fixture Product','images/boy-product1.png',125,1,125)")
          ->execute([$id]);
        $result[$key]=['id'=>$id,'ref'=>$ref,'email'=>$email];
    }
    echo json_encode($result);
    """)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    BASE = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(
        [PHP, "-d", "session.save_path=" + tempfile.gettempdir(), "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
        cwd=ROOT, env=ENV, stdout=log, stderr=log)
    guest = Client()
    for _ in range(60):
        try:
            status, _, _ = guest.request("/health.php")
            if status == 200:
                break
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.1)
    else:
        raise AssertionError("Fixture PHP server did not become ready")

    customer = Client()
    customer.login("customer-one@example.test")
    other = Client()
    other.login("customer-two@example.test")
    admin = Client()
    admin.login("admin@example.com", "admin123")
    staff = Client()
    staff.login("staff@example.test")
    _, page, _ = customer.request("/account.php")
    card = order_card(page, orders["delivered"]["id"])
    check("Request Refund" in card and 'name="reason"' in card, "Delivered order offers reason form")
    check('maxlength="2000"' in card and "required" in card, "Reason has browser bounds")
    pending_card = order_card(page, orders["pending"]["id"])
    check('name="reason"' not in pending_card, "Undelivered order has no refund form")

    token = customer.token()
    initial = saved()
    status, _, _ = customer.refund(orders["delivered"]["id"], "Damaged package", token="invalid")
    check(status == 403, "CSRF is enforced")
    status, _, url = guest.request("/account.php", {"action": "request_refund", "order_id": orders["delivered"]["id"], "reason": "Guest attempt"})
    check("/login.php" in url, "Anonymous account submission requires sign-in")
    status, _, _ = staff.request("/account.php", {"action": "request_refund", "order_id": orders["delivered"]["id"], "reason": "Staff attempt"})
    check(saved()["refund_requests"] == initial["refund_requests"], "Staff cannot submit as a customer")

    for key in ("pending", "other", "guest"):
        status, _, _ = customer.refund(orders[key]["id"], "Invalid ownership/status attempt", token)
        check(saved()["refund_requests"] == initial["refund_requests"], "Rejected order ownership/status: " + key)
    for reason in ("", "   ", "x" * 2001, "\u00e9" * 2001):
        customer.refund(orders["delivered"]["id"], reason, token)
        check(saved()["refund_requests"] == initial["refund_requests"], "Empty/oversized reason cannot create a review")
    reset_rates()
    customer.request("/account.php", {"_csrf": token, "action": "request_refund", "order_id": orders["delivered"]["id"], "reason[]": "array payload"})
    check(saved()["refund_requests"] == initial["refund_requests"], "Array reason is rejected safely")

    reason = "The pillow arrived torn.\n<script>alert(1)</script> & damaged stitching"
    status, page, url = customer.refund(orders["delivered"]["id"], reason, token)
    check(status == 200, "Successful submission returns account page after redirect")
    state = saved()
    check(len(state["refund_requests"]) == 1, "Submission persists one refund request")
    refund = state["refund_requests"][0]
    check(int(refund["order_id"]) == orders["delivered"]["id"] and refund["request_type"] == "refund",
          "Request belongs to selected delivered order and has refund type")
    check(refund["review_status"] == "pending", "New request awaits admin review")
    check(refund["refund_ref"] in page, "Customer sees saved request reference")
    check("#refund-" + str(refund["id"]) in url, "Success uses redirect to saved request")
    check(len(state["tickets"]) == 1 and int(refund["ticket_id"]) == int(state["tickets"][0]["id"]),
          "Refund is linked to one support conversation")
    check(reason in state["ticket_messages"][0]["message_text"], "Exact reason persists as customer message")
    check(any(row["event_key"] == "refund.request_created" for row in state["audit_logs"]), "Submission has strict audit event")
    check(any(row["target_type"] == "refund" for row in state["customer_notifications"]), "Submission notifies customer")
    check(len(state["refund_review_events"]) == 1, "Initial review event recorded")
    check(state["orders"] == initial["orders"], "Request does not change payment/delivery states")
    check('name="reason"' not in order_card(page, orders["delivered"]["id"]), "Pending request replaces new form with status")
    customer.refund(orders["delivered"]["id"], reason, token)
    after = saved()
    check(len(after["refund_requests"]) == 1 and len(after["tickets"]) == 1, "Repeated POST reuses pending review")
    check(len(after["ticket_messages"]) == 1 and len(after["refund_review_events"]) == 1, "Duplicate creates no extra messages/events")
    reset_rates()
    customer.request("/track.php", {"_csrf": token, "action": "return_request", "order_ref": orders["delivered"]["ref"], "email": orders["delivered"]["email"]})
    check(len(saved()["refund_requests"]) == 1, "Tracking shares duplicate protection")

    status, queue, _ = admin.request("/admin.php?tab=refunds")
    check(status == 200 and refund["refund_ref"] in queue, "Request appears in admin Refund Requests queue")
    check("The pillow arrived torn." in queue, "Admin can read submitted reason")
    check("&lt;script&gt;alert(1)&lt;/script&gt; &amp; damaged stitching" in queue and "<script>alert(1)</script>" not in queue,
          "Reason is escaped in admin HTML")
    admin_token = admin.token("/admin.php?tab=refunds")
    status, _, _ = staff.request("/admin.php?tab=refunds", {"_csrf": staff.token("/admin.php"), "action": "refund_review", "refund_id": refund["id"], "decision": "approved"})
    check(status == 403, "Staff without refund-review permission cannot approve")
    reset_rates()
    status, _, _ = admin.request("/admin.php?tab=refunds", {
        "_csrf": admin_token, "action": "refund_review", "refund_id": refund["id"],
        "decision": "information_requested", "decision_message": "Please describe the damage.", "internal_notes": "Fixture internal note"})
    check(saved()["refund_requests"][0]["review_status"] == "information_requested", "Admin can request more information")
    customer.refund(orders["delivered"]["id"], reason, token)
    check(len(saved()["refund_requests"]) == 1, "Information-requested review blocks duplicates")
    status, page, _ = customer.request("/account.php")
    check("Please describe the damage." in page and "Fixture internal note" not in page, "Customer sees review message without staff notes")
    reset_rates()
    status, _, _ = admin.request("/admin.php?tab=refunds", {
        "_csrf": admin_token, "action": "refund_review", "refund_id": refund["id"],
        "decision": "approved", "decision_message": "Refund request approved for review processing.", "internal_notes": ""})
    state = saved()
    check(state["refund_requests"][0]["review_status"] == "approved", "Admin approval persists")
    check(any(row["event_key"] == "refund.reviewed" for row in state["audit_logs"]), "Admin approval audited")
    check(state["orders"] == initial["orders"], "Approval does not fabricate payment transfer")
    _, page, _ = customer.request("/account.php")
    check("Refund request approved for review processing." in page, "Customer sees approval decision")
    customer.refund(orders["delivered"]["id"], reason, token)
    reset_rates()
    customer.request("/track.php", {"_csrf": token, "action": "return_request", "order_ref": orders["delivered"]["ref"], "email": orders["delivered"]["email"]})
    check(len(saved()["refund_requests"]) == 1, "Approved requests cannot be duplicated through account or tracking")
    _, other_page, _ = other.request("/account.php")
    check(refund["refund_ref"] not in other_page and reason not in other_page, "Other account cannot see refund/private reason")

    before_fault = saved()
    fixture("fail-audit-on")
    try:
        _, fault_page, _ = customer.refund(orders["rollback"]["id"], "Audit failure fixture & damaged", token)
    finally:
        fixture("fail-audit-off")
    after_fault = saved()
    for table in ("refund_requests", "tickets", "ticket_messages", "ticket_events", "refund_review_events", "customer_notifications"):
        check(after_fault[table] == before_fault[table], "Audit failure rolls back " + table)
    fault_card = order_card(fault_page, orders["rollback"]["id"])
    check('class="account-refund-request" open' in fault_card, "Failed submission reopens the matching reason form")
    check("Audit failure fixture &amp; damaged" in fault_card, "Failed submission preserves and escapes the reason draft")
    customer.refund(orders["unicode"]["id"], "\u00e9" * 2000, token)
    check(len(saved()["refund_requests"]) == 2, "Exactly 2000 Unicode characters accepted")
    customer.refund(orders["rejected"]["id"], "First reason for rejected test request", token)
    rejected = next(row for row in saved()["refund_requests"] if int(row["order_id"]) == orders["rejected"]["id"])
    reset_rates()
    admin.request("/admin.php?tab=refunds", {
        "_csrf": admin_token, "action": "refund_review", "refund_id": rejected["id"],
        "decision": "rejected", "decision_message": "Please file a new request with corrected details.", "internal_notes": ""})
    _, rejected_page, _ = customer.request("/account.php")
    check('name="reason"' in order_card(rejected_page, orders["rejected"]["id"]), "Rejected review allows a corrected new request")
    customer.refund(orders["rejected"]["id"], "Corrected reason for a new review", token)
    requests = [row for row in saved()["refund_requests"] if int(row["order_id"]) == orders["rejected"]["id"]]
    check(len(requests) == 2 and {row["review_status"] for row in requests} == {"rejected", "pending"},
          "Resubmission preserves rejected history and creates a fresh pending review")
    reset_rates()
    guest_token = guest.token("/track.php")
    before_guest = saved()
    guest.request("/track.php", {
        "_csrf": guest_token, "action": "return_request", "order_ref": orders["guest"]["ref"],
        "email": orders["guest"]["email"], "phone": "09999999999"})
    check(saved()["refund_requests"] == before_guest["refund_requests"], "Wrong guest checkout phone cannot create a review")
    reset_rates()
    _, denied_tracking, _ = other.request("/track.php", {
        "_csrf": other.token("/track.php"), "action": "return_request", "order_ref": orders["delivered"]["ref"],
        "email": orders["delivered"]["email"], "phone": "09123456789"})
    check("Sign in to that account" in denied_tracking, "Tracking requires the account order owner even with known checkout details")
    check(saved()["refund_requests"] == before_guest["refund_requests"], "Other account tracking submission creates no refund")
    reset_rates()
    status, _, _ = guest.request("/track.php", {
        "_csrf": guest_token, "action": "return_request", "order_ref": orders["guest"]["ref"],
        "email": orders["guest"]["email"], "phone": "09123456789"})
    guest_requests = [row for row in saved()["refund_requests"] if int(row["order_id"]) == orders["guest"]["id"]]
    check(status == 200 and len(guest_requests) == 1, "Legacy guest tracking request still works after phone verification")
    check(guest_requests[0]["customer_user_id"] is None and guest_requests[0]["request_type"] == "return_and_refund",
          "Guest tracking request retains guest ownership and existing request type")
    _, guest_queue, _ = admin.request("/admin.php?tab=refunds")
    check(guest_requests[0]["refund_ref"] in guest_queue, "Verified guest tracking review appears in the admin queue")
    print(f"{checks} account refund HTTP/database/review checks passed in isolated {DATABASE}.")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    log_bytes = log.read()
    log.close()
    if prepared:
        fixture("drop")
    if b"PHP Fatal error" in log_bytes:
        raise AssertionError("Unexpected PHP fatal error in fixture server log")
