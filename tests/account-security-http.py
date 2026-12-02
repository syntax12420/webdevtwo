"""Verify audited password writes, cross-device revocation and safe PDO responses.

All writes use a newly created marked fixture database. No real account password
or merchant configuration is changed; provider network execution is disabled.
"""
from pathlib import Path
from datetime import datetime
import html
import http.cookiejar
import json
import os
import re
import secrets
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
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE, "WBDV_LOCAL_CARD_TEST_MODE": "false",
       "WBDV_PAYMONGO_SECRET_KEY": "", "WBDV_PAYMONGO_PUBLIC_KEY": ""}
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
    subprocess.run([PHP, "tests/fixture-database.php", action, DATABASE], cwd=ROOT, env=ENV,
                   capture_output=True, text=True, check=True)


def sql(code):
    guard = """
    ini_set('session.save_path',sys_get_temp_dir());require 'includes/bootstrap.php';$p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
        ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, form=None, payload=None, csrf=None):
        body = None
        headers = {}
        if form is not None:
            body = urllib.parse.urlencode(form).encode()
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

    def token(self, path="/login.php"):
        status, body, _ = self.request(path)
        match = re.search(r'name="(?:_csrf|csrf-token)" (?:value|content)="([^"]+)"', body)
        check(status == 200 and bool(match), "CSRF form loads")
        return html.unescape(match[1])

    def login(self, password="fixture-password-123"):
        status, _, url = self.request("/login.php", form={"_csrf": self.token(),
            "email": "customer-one@example.test", "password": password, "next": "account.php"})
        check(status == 200 and "/account.php" in url, "Customer sign-in succeeds")

    def authenticated(self):
        status, _, url = self.request("/account.php")
        return status == 200 and "/account.php" in url


def token_for(user_id):
    token = secrets.token_hex(32)
    sql("$p->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))')->execute(["
        + str(user_id) + ",hash('sha256','" + token + "')]);")
    return token


def unused(token):
    return sql("$q=$p->prepare('SELECT used_at IS NULL FROM password_reset_tokens WHERE token_hash=?');"
               + "$q->execute([hash('sha256','" + token + "')]);echo json_encode((bool)$q->fetchColumn());")


def digest(user_id):
    return sql("echo json_encode($p->query('SELECT SHA2(password_hash,256) FROM users WHERE id=" + str(user_id) + "')->fetchColumn());")


def audit_failure(enable):
    sql("$p->exec('DROP TRIGGER IF EXISTS security_audit_failure');"
        + ("$p->exec(\"CREATE TRIGGER security_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SECURITY_INTERNAL_SQL_SENTINEL'\");" if enable else ""))


try:
    fixture("prepare")
    prepared = True
    fixture("users")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    BASE = f"http://127.0.0.1:{port}"
    server = subprocess.Popen([PHP, "-d", "session.save_path=" + tempfile.gettempdir(),
        "-d", "disable_functions=curl_exec", "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
        cwd=ROOT, env=ENV, stdout=log, stderr=log)
    for _ in range(80):
        try:
            if urllib.request.urlopen(BASE + "/health.php", timeout=1).status == 200:
                break
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.1)
    else:
        raise AssertionError("Fixture server did not start")

    ids = sql("echo json_encode($p->query(\"SELECT email,id FROM users\")->fetchAll(PDO::FETCH_KEY_PAIR));")
    customer_id = ids["customer-one@example.test"]
    admin_id = ids["admin@example.com"]
    admin_digest = digest(admin_id)
    first, second, recovery = Client(), Client(), Client()
    first.login()
    second.login()
    reset_token = token_for(customer_id)
    other_token = token_for(customer_id)
    before = digest(customer_id)
    audit_failure(True)
    reset_form = {"_csrf": recovery.token("/reset-password.php?token=" + reset_token),
                  "token": reset_token, "password": "new-reset-password-123", "confirm_password": "new-reset-password-123"}
    _, body, _ = recovery.request("/reset-password.php", form=reset_form)
    check("The reset could not be completed. Please try again later." in body, "Reset audit failure returns a generic message")
    check("SECURITY_INTERNAL_SQL_SENTINEL" not in body and "SQLSTATE" not in body, "Reset never exposes SQL diagnostics")
    check(digest(customer_id) == before and unused(reset_token) and unused(other_token), "Failed reset rolls back password and every token")
    check(first.authenticated() and second.authenticated(), "Failed reset preserves existing sessions")
    audit_failure(False)
    _, body, _ = recovery.request("/reset-password.php", form=reset_form)
    check("Password reset completed" in body, "Audited reset completes")
    check(not unused(reset_token) and not unused(other_token), "Reset consumes all outstanding reset links")
    check(not first.authenticated() and not second.authenticated(), "Reset revokes both previously authenticated devices")
    _, body, _ = recovery.request("/reset-password.php", form=reset_form)
    check("invalid or expired" in body, "Consumed reset link cannot be reused")

    first, second = Client(), Client()
    first.login("new-reset-password-123")
    second.login("new-reset-password-123")
    change_token = token_for(customer_id)
    change_form = {"_csrf": first.token("/change-password.php"), "current_password": "new-reset-password-123",
                   "new_password": "new-changed-password-123", "confirm_password": "new-changed-password-123"}
    before = digest(customer_id)
    audit_failure(True)
    _, body, _ = first.request("/change-password.php", form=change_form)
    check("The password could not be changed. Please try again later." in body, "Change audit failure returns generic feedback")
    check("SQLSTATE" not in body and "SECURITY_INTERNAL_SQL_SENTINEL" not in body, "Change never exposes SQL diagnostics")
    check(digest(customer_id) == before and unused(change_token), "Failed change rolls back password and tokens")
    check(first.authenticated() and second.authenticated(), "Failed change preserves both sessions")
    audit_failure(False)
    _, body, _ = first.request("/change-password.php", form=change_form)
    check("Your password has been updated." in body, "Audited password change completes")
    check(first.authenticated() and not second.authenticated(), "Change retains initiating session and revokes the other device")
    check(not unused(change_token), "Password change consumes outstanding reset links")
    admin_token = token_for(admin_id)
    _, body, _ = recovery.request("/reset-password.php", form={**reset_form, "token": admin_token})
    check("invalid or expired" in body and unused(admin_token) and digest(admin_id) == admin_digest, "Customer recovery cannot alter administrator passwords")

    legacy_id = sql("$_SESSION=['user_id'=>" + str(customer_id) + "];echo json_encode(session_id());session_write_close();")
    legacy = Client()
    legacy.opener.addheaders = [("Cookie", "PHPSESSID=" + legacy_id)]
    check(not legacy.authenticated(), "Pre-update sessions without fingerprints fail closed")
    timezone = sql("echo json_encode(['php'=>date_default_timezone_get(),'mysql'=>$p->query('SELECT @@session.time_zone')->fetchColumn(),'seconds'=>abs(time()-strtotime($p->query('SELECT NOW()')->fetchColumn()))]);")
    check(timezone["php"] == "Asia/Manila" and timezone["mysql"] == "+08:00" and timezone["seconds"] < 3, "PHP and application MySQL clocks agree in Philippine time")

    guest = Client()
    csrf = guest.token("/checkout.php")
    barangays = json.loads((ROOT / "data/metro-manila-barangays.json").read_text(encoding="utf-8"))
    fields = {"first_name": "Security", "last_name": "Fixture", "email": "security@example.test", "phone": "09123456789",
              "address": "12 Fixture St", "city": "Manila", "barangay": barangays["cities"]["Manila"][0], "zip": "1000",
              "payment_method": "cod", "submission_key": secrets.token_hex(24), "items": [{"slug": "printed-mattress-blue", "quantity": 1}]}
    sql("$p->exec('UPDATE products SET stock_qty=20');$p->exec(\"CREATE TRIGGER checkout_sql_failure BEFORE INSERT ON orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CHECKOUT_INTERNAL_SQL_SENTINEL'\");")
    before = sql("echo json_encode(['orders'=>(int)$p->query('SELECT COUNT(*) FROM orders')->fetchColumn(),'stock'=>$p->query('SELECT id,stock_qty FROM products ORDER BY id')->fetchAll()]);")
    status, body, _ = guest.request("/api.php?action=checkout_create", payload=fields, csrf=csrf)
    check(status == 503 and json.loads(body)["error"] == "The order could not be saved. Please try again later.", "Checkout PDO failure returns generic unavailable feedback")
    check("CHECKOUT_INTERNAL_SQL_SENTINEL" not in body and "SQLSTATE" not in body, "Checkout never exposes internal database details")
    after = sql("echo json_encode(['orders'=>(int)$p->query('SELECT COUNT(*) FROM orders')->fetchColumn(),'stock'=>$p->query('SELECT id,stock_qty FROM products ORDER BY id')->fetchAll()]);")
    check(before == after, "Failed checkout preserves order count and inventory")
    check(sql("echo json_encode((int)$p->query(\"SELECT COUNT(*) FROM audit_logs WHERE event_key='auth.password_reset'\")->fetchColumn());") == 1, "Only successful reset writes its audit event")
    check(sql("echo json_encode((int)$p->query(\"SELECT COUNT(*) FROM audit_logs WHERE event_key='auth.password_changed'\")->fetchColumn());") == 1, "Only successful change writes its audit event")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    output = log.read()
    log.close()
    if prepared:
        fixture("drop")
check(b"SECURITY_INTERNAL_SQL_SENTINEL" in output and b"CHECKOUT_INTERNAL_SQL_SENTINEL" in output,
      "Detailed SQL failures are logged on the server")
check(b"PHP Fatal error" not in output, "Fixture server has no uncaught PHP errors")
print(f"{checks} account-security/error/timezone HTTP checks passed. Fixture database and server removed.")
