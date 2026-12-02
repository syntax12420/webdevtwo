"""Exercise selectable inline card checkout without external processor requests.

Run: python tests/inline-card-http.py
Owns a marked fixture database and PHP server. cURL execution is disabled in
the HTTP fixture so even a routing regression cannot reach the payment API.
"""
from pathlib import Path
from datetime import datetime
from html.parser import HTMLParser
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
       "WBDV_PAYMONGO_SECRET_KEY": "", "WBDV_PAYMONGO_PUBLIC_KEY": "",
       "WBDV_PAYMONGO_WEBHOOK_SECRET": "", "WBDV_PAYMONGO_LIVE": "false",
       "WBDV_APP_BASE_URL": "http://localhost/webdevtwo"}
checks = 0
server = None
prepared = False
log = tempfile.TemporaryFile()
BASE = ""


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def fixture(action):
    subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                   cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


def sql(code):
    guard = """
    ini_set('session.save_path',sys_get_temp_dir());require 'includes/bootstrap.php';
    $p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
       ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


def saved():
    return sql("""
    echo json_encode([
      'orders'=>$p->query('SELECT id,payment_method,payment_status,fulfillment_status,total FROM orders ORDER BY id')->fetchAll(),
      'products'=>$p->query('SELECT id,stock_qty FROM products ORDER BY id')->fetchAll(),
      'payments'=>$p->query('SELECT id,order_id,status,amount FROM payment_records ORDER BY id')->fetchAll()
    ]);
    """)


class Page(HTMLParser):
    def __init__(self, source):
        super().__init__()
        self.inputs = {}
        self.scripts = []
        self.links = []
        self.feed(source)

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "input" and attrs.get("id"):
            self.inputs[attrs["id"]] = attrs
        if tag == "script" and attrs.get("src"):
            self.scripts.append(attrs["src"])
        if tag == "link" and attrs.get("href"):
            self.links.append(attrs["href"])


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, payload=None, form=None, csrf=None):
        headers = {}
        body = None
        if payload is not None:
            body = json.dumps(payload).encode()
            headers = {"Content-Type": "application/json", "Accept": "application/json"}
        elif form is not None:
            body = urllib.parse.urlencode(form).encode()
        if csrf:
            headers["X-CSRF-Token"] = csrf
        try:
            response = self.opener.open(
                urllib.request.Request(BASE + path, data=body, headers=headers), timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8"), response.geturl()

    def token(self, path="/checkout.php"):
        status, page, _ = self.request(path)
        check(status == 200, "CSRF source page loads")
        match = re.search(r'name="csrf-token" content="([^"]+)"', page)
        if not match:
            match = re.search(r'name="_csrf" value="([^"]+)"', page)
        check(bool(match), "CSRF source token exists")
        return html.unescape(match[1]), page

    def login(self, email):
        token, _ = self.token("/login.php")
        status, _, url = self.request("/login.php", form={
            "_csrf": token, "email": email, "password": "fixture-password-123",
            "next": "account.php"})
        check(status == 200 and "/login.php" not in url, "Fixture customer sign-in")


def start_server(environment):
    global server, BASE
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    BASE = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(
        [PHP, "-d", "session.save_path=" + tempfile.gettempdir(),
         "-d", "disable_functions=curl_exec", "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
        cwd=ROOT, env=environment, stdout=log, stderr=log)
    for _ in range(60):
        try:
            if urllib.request.urlopen(BASE + "/health.php", timeout=1).status == 200:
                return
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.1)
    raise AssertionError("Fixture server did not become ready")


def stop_server():
    global server
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
        server = None


try:
    fixture("prepare")
    prepared = True
    fixture("users")
    start_server(ENV)
    guest = Client()
    token, page = guest.token()
    document = Page(page)
    card_tag = re.search(r'<input\b[^>]*name="payment"[^>]*value="card"[^>]*>', page)
    check(bool(card_tag) and not re.search(r"\bdisabled(?:\s|=|>)", card_tag[0]),
          "Credit/debit option remains selectable without processor keys")
    for field, autocomplete in [
        ("cardholder", "cc-name"), ("card-number", "cc-number"),
        ("card-expiry", "cc-exp"), ("card-cvv", None),
    ]:
        attrs = document.inputs.get(field)
        check(bool(attrs), "Inline field exists: " + field)
        check("name" not in attrs, "Native form cannot submit card field to PHP: " + field)
        check(bool(attrs.get("aria-describedby")), "Inline field has accessible feedback: " + field)
        if autocomplete:
            check(attrs.get("autocomplete") == autocomplete, "Standard card autocomplete: " + field)
        else:
            check(attrs.get("autocomplete") in {"off", "cc-csc"}, "CVV autocomplete is intentional")
            check(attrs.get("type") == "password", "Security code is visually masked")
    check("Cardholder" in page and "Expiry" in page, "Professional inline card labels render")
    check('name="payment" value="gcash"' in page and 'name="payment" value="cod"' in page,
          "Existing GCash/COD options remain available")
    check('id="receipt-form"' in page and 'id="terms-checkbox"' in page
          and 'id="summary-total"' in page, "Existing receipt, terms and summary hooks remain")
    inline_assets = [src for src in document.scripts + document.links
                     if src.split("?")[0] in {"inline-card.js", "inline-card.css"}]
    check(len(inline_assets) == 2, "Inline card script and stylesheet are included")
    for asset in inline_assets:
        status, _, _ = guest.request("/" + asset)
        check(status == 200, "Inline asset is served: " + asset.split("?")[0])
    before = saved()
    status, body, _ = guest.request("/paymongo-intent.php")
    check(status == 405 and json.loads(body)["ok"] is False, "Intent endpoint requires POST")
    status, body, _ = guest.request("/paymongo-intent.php", payload={"order_ref": "CARD-FIXTURE"})
    check(status == 403, "Intent endpoint rejects missing CSRF")
    for extra in [
        {"card_number": "4343434343434345"}, {"cvv": "123"}, {"cvc": "123"},
        {"card": {"number": "4343434343434345", "cvv": "123"}},
        {"payment_details": {"expiry": "12/30"}}, {"unexpected": "field"},
    ]:
        status, body, _ = guest.request("/paymongo-intent.php",
            payload={"order_ref": "CARD-FIXTURE", **extra}, csrf=token)
        check(status == 422 and json.loads(body)["ok"] is False,
              "Intent endpoint rejects extra/sensitive input before configuration")
        check("4343434343434345" not in body and '"123"' not in body,
              "Sensitive input is never echoed")
    for payload in [
        {"order_ref": "bad?"}, {"order_ref": ["CARD-FIXTURE"]},
        {"order_ref": "CARD-FIXTURE", "action": "approve"},
    ]:
        status, body, _ = guest.request("/paymongo-intent.php", payload=payload, csrf=token)
        check(status == 422, "Intent endpoint rejects malformed reference/action")
    for action in ("prepare", "status"):
        status, body, _ = guest.request("/paymongo-intent.php",
            payload={"order_ref": "CARD-FIXTURE", "action": action}, csrf=token)
        check(status == 503 and json.loads(body)["ok"] is False,
              "Missing processor configuration has a clear unavailable result")
    check(saved() == before, "Unavailable/rejected card endpoint leaves orders, payments and stock unchanged")
    barangays = json.loads((ROOT / "data/metro-manila-barangays.json").read_text("utf-8"))
    checkout = {
        "first_name": "Inline", "last_name": "Fixture", "email": "inline-fixture@example.test",
        "phone": "09123456789", "address": "12 Test St., Unit 3-A", "city": "Manila",
        "barangay": barangays["cities"]["Manila"][0], "barangay_custom": False, "zip": "1000",
        "payment_method": "card", "submission_key": secrets.token_hex(24),
        "items": [{"slug": "printed-mattress-blue", "quantity": 1, "variant_id": None}],
    }
    status, body, _ = guest.request("/api.php?action=checkout_create", payload=checkout, csrf=token)
    result = json.loads(body)
    check(status == 422 and "payment_method" in result.get("field_errors", {}),
          "Unconfigured card submission cannot pretend to process a charge")
    check(saved() == before, "Unconfigured card checkout does not reserve stock or create orders")
    for method, expected in (("cod", "cod_pending"), ("gcash", "pending")):
        status, body, _ = guest.request("/api.php?action=checkout_create",
            payload={**checkout, "payment_method": method, "submission_key": secrets.token_hex(24)},
            csrf=token)
        check(status == 200 and json.loads(body)["order"]["payment_status"] == expected,
              "Existing " + method + " checkout still saves correct unpaid state")

    # Syntactically valid but fake provider keys permit authorization-only checks.
    # curl_exec is disabled above: this fixture cannot make provider requests.
    stop_server()
    card_orders = sql("""
    $one=(int)$p->query("SELECT id FROM users WHERE email='customer-one@example.test'")->fetchColumn();
    $two=(int)$p->query("SELECT id FROM users WHERE email='customer-two@example.test'")->fetchColumn();
    $result=[];
    foreach(['own'=>$one,'other'=>$two,'guest'=>null] as $key=>$owner){
        $ref='BBPT-'.strtoupper(bin2hex(random_bytes(9)));
        $p->prepare("INSERT INTO orders(order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status)
          VALUES (?,?,'Fixture Customer','inline-fixture@example.test','09123456789','12 Test St','Barangay 1','Manila','1000',125,70,195,'card','pending','Order Received')")
          ->execute([$ref,$owner]);
        $result[$key]=$ref;
    }
    echo json_encode($result);
    """)
    configured = {**ENV, "WBDV_PAYMONGO_SECRET_KEY": "sk_test_fixtureonly12345678",
                  "WBDV_PAYMONGO_PUBLIC_KEY": "pk_test_fixtureonly12345678",
                  "WBDV_PAYMONGO_WEBHOOK_SECRET": "fixture-endpoint-secret-123",
                  "WBDV_APP_BASE_URL": "https://payments-fixture.company.net/webdevtwo"}
    start_server(configured)
    customer = Client()
    customer.login("customer-one@example.test")
    customer_token, page = customer.token()
    check("sk_test_fixtureonly12345678" not in page
          and "fixture-endpoint-secret-123" not in page, "Secret API/webhook keys never enter checkout HTML")
    status, body, _ = customer.request("/paymongo-intent.php",
        payload={"order_ref": "CARD-NONEXISTENT"}, csrf=customer_token)
    check(status == 403 and json.loads(body)["ok"] is False,
          "Unknown order cannot expose or create a payment intent")
    authorization_before = saved()
    for key in ("other", "guest"):
        status, body, _ = customer.request("/paymongo-intent.php",
            payload={"order_ref": card_orders[key]}, csrf=customer_token)
        check(status == 403 and json.loads(body)["ok"] is False,
              "Customer cannot prepare another customer's or unverified guest's card payment: " + key)
    visitor = Client()
    visitor_token, _ = visitor.token()
    status, body, _ = visitor.request("/paymongo-intent.php",
        payload={"order_ref": card_orders["own"], "action": "status"}, csrf=visitor_token)
    check(status == 403, "Unauthenticated visitor cannot inspect an account payment intent")
    status, body, _ = customer.request("/paymongo-intent.php",
        payload={"order_ref": card_orders["own"], "action": "status"}, csrf=customer_token)
    check(status == 503 and "No card payment has been started" in json.loads(body).get("error", ""),
          "Owner status query without a saved intent cannot create a charge")
    count = sql("echo json_encode((int)$p->query('SELECT COUNT(*) FROM card_payment_intents')->fetchColumn());")
    check(count == 0 and saved() == authorization_before,
          "Authorization and read-only status checks create no intent/payment/order changes")
    status, receipt_page, _ = customer.request('/receipt.php?ref=' + card_orders['own'])
    receipt_document = Page(receipt_page)
    check(status == 200 and 'receipt-inline-card-form' in receipt_page,
          'Owner can resume inline payment on a saved receipt without placing another order')
    check(all(field in receipt_document.inputs for field in ('cardholder','card-number','card-expiry','card-cvv')),
          'Receipt recovery renders the shared card details module')
    check('Test mode.' in receipt_page and '.receipt-inline-card { display: none !important; }' in receipt_page,
          'Test receipt recovery is labeled and card fields are excluded from printing')
    check('hosted-card.js' not in receipt_page and 'inline-card.js' in receipt_page,
          'A new inline receipt cannot start a hosted payment for the same order')
    status, hidden_receipt, _ = visitor.request('/receipt.php?ref=' + card_orders['own'])
    check(status == 404 and 'receipt-inline-card-form' not in hidden_receipt,
          'An unauthorized visitor cannot read the inline recovery form')
    stop_server()
    api_configured={**configured,'WBDV_PAYMONGO_CONFIRMATION_MODE':'api','WBDV_PAYMONGO_WEBHOOK_SECRET':'',
                    'WBDV_PAYMONGO_AUTO_PROCESSING':'true'}
    start_server(api_configured)
    customer_token,api_page=customer.token()
    check('"enabled":true' in api_page and '"confirmationMode":"api"' in api_page,
          'API mode works without webhook signing credentials and exposes no secret keys')
    status,body,_=customer.request('/paymongo-intent.php',payload={'order_ref':card_orders['own'],'action':'status'},csrf=customer_token)
    check(status==503 and 'No card payment has been started' in json.loads(body).get('error',''),
          'API status cannot fabricate an unstarted payment')
    status,body,_=customer.request('/paymongo-intent.php',payload={'order_ref':card_orders['other'],'action':'status'},csrf=customer_token)
    check(status==403,'API confirmation still requires order ownership')
    status,api_receipt,_=customer.request('/receipt.php?ref='+card_orders['own'])
    check(status==200 and '"confirmationMode":"api"' in api_receipt and "if(enabled&&window.WBDV_INLINE_CARD.confirmationMode==='api')run(true)" in api_receipt,
          'Protected 3DS receipt return checks the provider through a CSRF-protected POST')
    admin=Client();admin_token,_=admin.token('/login.php')
    admin.request('/login.php',form={'_csrf':admin_token,'email':'admin@example.com','password':'admin123','next':'admin.php'})
    admin_token,orders=admin.token('/admin.php?tab=orders')
    check('Verify Gateway Payment' in orders and 'name="action" value="card_reconcile"' in orders,
          'Admin can request provider reconciliation without manually approving a card')
    own_id=sql("echo json_encode((int)$p->query(\"SELECT id FROM orders WHERE order_ref='"+card_orders['own']+"'\")->fetchColumn());")
    status,_,_=admin.request('/admin.php?tab=orders',form={'action':'card_reconcile','order_id':own_id})
    check(status==403,'Admin reconciliation requires CSRF')
    limited=Client();limited.login('staff@example.test');limited_token,_=limited.token('/admin.php?tab=orders')
    status,_,_=limited.request('/admin.php?tab=orders',form={'_csrf':limited_token,'action':'card_reconcile','order_id':own_id})
    check(status==403,'Orders-view staff cannot reconcile payments without payment-review permission')
    before_api=saved()
    status,body,_=admin.request('/admin.php?tab=orders',form={'_csrf':admin_token,'action':'card_reconcile','order_id':own_id})
    check(status==200 and 'No card payment has been started' in body and saved()==before_api,
          'Admin cannot fabricate payment for an order without a provider intent')
    print(f"{checks} inline card HTTP, validation, privacy and checkout checks passed in isolated {DATABASE}.")
finally:
    stop_server()
    log.seek(0)
    log_bytes = log.read()
    log.close()
    if prepared:
        fixture("drop")
    if b"PHP Fatal error" in log_bytes or b"PHP Warning" in log_bytes:
        raise AssertionError("Unexpected PHP warning/fatal error in isolated server")
