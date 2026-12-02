"""Invoice/reorder/tracking regression against a marked disposable DB/server.

Run: python tests/customer-orders-http.py
No live store rows, customer sessions, or provider requests are used.
"""
from datetime import datetime
from pathlib import Path
import html
import http.cookiejar
import io
import json
import os
import re
import socket
import subprocess
import sys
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
sys.path.insert(0, str(ROOT / "storage/private/deployment/pdf-verification"))
try:
    from pypdf import PdfReader
except ImportError:
    PdfReader = None


def check(value, label):
    global checks
    if not value:
        raise AssertionError(label)
    checks += 1


def fixture(action):
    subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                   cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


def sql(code, session=""):
    if session and not re.fullmatch(r"[A-Za-z0-9,-]{16,128}", session):
        raise AssertionError("Invalid fixture session ID")
    guard = "ini_set('session.save_path',sys_get_temp_dir());"
    if session:
        guard += "session_id('" + session + "');"
    guard += """
    require 'includes/bootstrap.php';$p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
       ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


class Client:
    def __init__(self):
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path, form=None, method=None):
        body = urllib.parse.urlencode(form).encode() if form is not None else None
        try:
            response = self.opener.open(urllib.request.Request(BASE + path, data=body, method=method), timeout=25)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read(), response.headers, response.geturl()

    def page(self, path="/account.php"):
        status, body, _, _ = self.request(path)
        check(status == 200, "Page loads: " + path)
        return body.decode("utf-8")

    def token(self, path="/account.php"):
        page = self.page(path)
        match = re.search(r'name="(?:_csrf|csrf-token)" (?:value|content)="([^"]+)"', page)
        check(bool(match), "Page supplies CSRF")
        return html.unescape(match[1])

    def login(self, email, password="fixture-password-123"):
        status, _, _, url = self.request("/login.php", {"_csrf": self.token("/login.php"),
            "email": email, "password": password, "next": "account.php"})
        check(status == 200 and "/login.php" not in url, "Fixture sign-in")

    def session(self):
        return next(cookie.value for cookie in self.cookies if cookie.name == "PHPSESSID")


def card(page, order_id):
    match = re.search(r'<article\b[^>]*\bid="order-' + str(order_id) + r'"[^>]*>(.*?)</article>', page, re.S)
    check(bool(match), "Account displays owned order card")
    return match[1]


def reorder_fields(customer, order_id):
    page = customer.page()
    fragment = card(page, order_id)
    token = re.search(r'name="reorder_token" value="([^"]+)"', fragment)
    check(bool(token), "Past order has one-time reorder token")
    return {"_csrf": customer.token(), "order_id": order_id, "reorder_token": token[1]}


def cart_state():
    return sql("echo json_encode($p->query('SELECT c.user_id,ci.product_id,ci.variant_id,ci.quantity FROM carts c JOIN cart_items ci ON ci.cart_id=c.id ORDER BY c.user_id,ci.product_id,ci.variant_id')->fetchAll());")


def business_state():
    return sql("""$out=[];foreach(['orders','order_items','products','product_variants','payment_records','refund_requests'] as $table)
      $out[$table]=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();echo json_encode($out);""")


def pdf_text(body):
    check(body.startswith(b"%PDF-1.7") and body.endswith(b"%%EOF\n"), "Real PDF header/trailer")
    check(b"/Type /Font /Subtype /Type0" in body and b"/ToUnicode" in body, "PDF embeds Unicode-capable font")
    if PdfReader is None:
        return None
    reader = PdfReader(io.BytesIO(body), strict=True)
    return reader, "\n".join(page.extract_text() for page in reader.pages)


try:
    fixture("prepare");prepared = True;fixture("users")
    facts = sql(r"""
    $one=(int)$p->query("SELECT id FROM users WHERE email='customer-one@example.test'")->fetchColumn();
    $two=(int)$p->query("SELECT id FROM users WHERE email='customer-two@example.test'")->fetchColumn();
    $insert=$p->prepare("INSERT INTO products(slug,name,description,price,category,image_path,available,stock_qty) VALUES (?,?,'Fixture catalog',?,'Uncategorized','images/boy-product1.png',?,?)");
    $ids=[];
    foreach([['simple','Current Simple',999.50,1,3],['variant','Current Options',999,1,90],['hidden','Hidden Product',100,0,20],['empty','Empty Product',100,1,0]] as [$key,$name,$price,$visible,$stock]){
      $insert->execute(['reorder-fixture-'.$key,$name,$price,$visible,$stock]);$ids[$key]=(int)$p->lastInsertId();
    }
    $p->prepare("INSERT INTO product_variants(product_id,label,price,stock_qty,is_available) VALUES (?,'Blue',888,2,1)")->execute([$ids['variant']]);
    $variant=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO product_variants(product_id,label,price,stock_qty,is_available) VALUES (?,'Hidden Pink',100,10,0)")->execute([$ids['variant']]);
    $result=['one'=>$one,'two'=>$two,'products'=>$ids,'variant'=>$variant];
    foreach([['owned',$one,'Delivered','customer-one@example.test',1750,1820],['many',$one,'Delivered','customer-one@example.test',10000,10070],
      ['pending',$one,'Order Received','customer-one@example.test',100,170],['cancelled',$one,'Cancelled','customer-one@example.test',100,170],
      ['other',$two,'Delivered','customer-two@example.test',100,170],['guest',null,'Delivered','guest@example.test',125,195]] as [$key,$user,$status,$email,$subtotal,$total]){
      $ref=make_reference('BBPT',9);
      $p->prepare("INSERT INTO orders(order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status) VALUES (?,?,?,?,'09123456789','12 Test St','Barangay 1','Manila','1000',?,70,?,'cod','cod_collected',?)")
        ->execute([$ref,$user,"Ren\u{00E9}e Pe\u{00F1}a",$email,$subtotal,$total,$status]);
      $id=(int)$p->lastInsertId();$result[$key]=['id'=>$id,'ref'=>$ref,'email'=>$email];
    }
    $item=$p->prepare("INSERT INTO order_items(order_id,product_id,product_slug,product_name,variant_id,variant_label,image_path,quantity,unit_price,line_total) VALUES (?,?,'saved-fixture',?,?,?,'images/boy-product1.png',?,?,?)");
    foreach([[$ids['simple'],'Original Simple',null,null,4,125,500],[$ids['variant'],'Original Blue Option',$variant,'Blue',4,145,580],
      [$ids['hidden'],'Hidden Product',null,null,1,100,100],[$ids['empty'],'Empty Product',null,null,1,100,100],
      [$ids['variant'],'Removed Option',null,'Old Option',1,145,145],[$ids['variant'],'Old Base Product',null,null,1,100,100],
      [null,'Removed Product',null,null,1,100,100],[$ids['simple'],'Duplicate Saved Line',null,null,1,125,125]] as $line)
      $item->execute(array_merge([$result['owned']['id']],$line));
    for($n=1;$n<=80;$n++)$item->execute([$result['many']['id'],null,'Saved item '.$n.' Pe'."\u{00F1}".'a with a sufficiently long item description for invoice wrapping',null,'Blue / Large',1,125,125]);
    foreach(['pending','cancelled','other','guest'] as $key)$item->execute([$result[$key]['id'],$key==='guest'?null:$ids['simple'],'Saved '.$key,null,null,1,$key==='guest'?125:100,$key==='guest'?125:100]);
    $p->prepare('INSERT INTO order_status_history(order_id,status,note) VALUES (?,\'Order Received\',\'Recorded milestone\')')->execute([$result['owned']['id']]);
    $p->prepare('INSERT INTO carts(user_id) VALUES (?)')->execute([$one]);$cart=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO cart_items(cart_id,product_id,variant_key,quantity) VALUES (?,?,'',1)")->execute([$cart,$ids['simple']]);
    echo json_encode($result);
    """)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0));port = sock.getsockname()[1]
    BASE = f"http://127.0.0.1:{port}"
    server = subprocess.Popen([PHP, "-d", "session.save_path=" + tempfile.gettempdir(), "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
                              cwd=ROOT, env=ENV, stdout=log, stderr=log)
    guest = Client()
    for _ in range(60):
        try:
            if guest.request("/health.php")[0] == 200: break
        except (OSError, urllib.error.URLError): pass
        time.sleep(.1)
    else: raise AssertionError("Fixture server did not start")
    customer = Client();customer.login("customer-one@example.test")
    other = Client();other.login("customer-two@example.test")
    staff = Client();staff.login("staff@example.test")
    page = customer.page()
    check("Download PDF Invoice" in card(page, facts["owned"]["id"]), "Completed order offers PDF invoice")
    pending = card(page, facts["pending"]["id"])
    check("Download PDF Invoice" not in pending and "Quick Reorder" not in pending, "Active order is not presented as completed/past")
    check("Quick Reorder" in card(page, facts["cancelled"]["id"]), "Cancelled past order offers reorder")
    ref = facts["owned"]["ref"]
    for client, reference in [(guest, ref), (other, ref), (customer, facts["pending"]["ref"])]:
        status, body, _, _ = client.request("/invoice.php?ref=" + reference)
        check(status == 404 and not body.startswith(b"%PDF"), "Invoice enforces ownership/completion")
    check(customer.request("/invoice.php?ref=" + ref, {}, method="POST")[0] == 405, "Invoice method is GET only")
    status, body, headers, _ = customer.request("/invoice.php?ref=" + ref)
    check(status == 200 and headers.get_content_type() == "application/pdf", "Invoice response is application/pdf")
    check("attachment;" in headers["Content-Disposition"] and ref in headers["Content-Disposition"], "Invoice downloads under a safe order filename")
    check("no-store" in headers["Cache-Control"], "Private invoice is not cached")
    parsed = pdf_text(body)
    if parsed:
        _, text = parsed
        check("Ren\u00e9e Pe\u00f1a" in text and "\u20b11,820.00" in text, "Invoice preserves Unicode customer and saved total")
        check("Original Blue Option" in text and "\u20b1145.00" in text, "Invoice uses old saved item/variant prices")
        check("999.50" not in text and "888.00" not in text, "Invoice does not replace snapshots with current catalog prices")
    _, body, _, _ = customer.request("/invoice.php?ref=" + facts["many"]["ref"])
    parsed = pdf_text(body)
    if parsed:
        reader, text = parsed
        check(len(reader.pages) >= 3 and "Saved item 80" in text, "Long invoices paginate without dropping last items")
        check("\u20b110,070.00" in text and "Ren\u00e9e Pe\u00f1a" in text, "Multipage Unicode and totals remain intact")
    sandbox_id = int(facts["many"]["id"])
    sql(f"$p->exec(\"UPDATE orders SET payment_method='card',payment_status='approved' WHERE id={sandbox_id}\");"
        f"$p->prepare(\"INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json) VALUES (?,'PDF-SANDBOX-FIXTURE','card','approved',10070,?)\")->execute([{sandbox_id},json_encode(['provider'=>'paymongo','provider_confirmation'=>true,'livemode'=>false])]);")
    _, body, _, _ = customer.request("/invoice.php?ref=" + facts["many"]["ref"])
    parsed = pdf_text(body)
    if parsed:
        check("TEST MODE" in parsed[1] and "No real funds were transferred" in parsed[1],
              "Sandbox confirmation remains clearly labeled in the downloaded invoice")
    _, body, _, _ = staff.request("/invoice.php?ref=" + ref)
    parsed = pdf_text(body)
    if parsed: check("Customer information restricted" in parsed[1] and "customer-one@example.test" not in parsed[1], "Staff invoice respects customer-information permission")
    guest_ref = facts["guest"]["ref"]
    check(guest.request("/invoice.php?ref=" + guest_ref)[0] == 404, "Guest invoice needs verified receipt access")
    guest.request("/receipt.php", {"_csrf": guest.token("/receipt.php"), "order_ref": guest_ref,
                                  "email": "guest@example.test", "phone": "09123456789"})
    check(guest.request("/invoice.php?ref=" + guest_ref)[0] == 200, "Verified guest receipt grant allows completed invoice")
    sql("$_SESSION['receipt_order_grants'][(int)" + str(facts["guest"]["id"]) + "]=time()-1;session_write_close();", guest.session())
    check(guest.request("/invoice.php?ref=" + guest_ref)[0] == 404, "Expired guest grant cannot download invoice")
    sql("$p->exec('DELETE FROM rate_limits');")
    for status, step in [("Order Received", 0), ("Processing", 1), ("Preparing for Shipment", 1), ("Waiting for Courier Pickup", 1), ("Shipped", 2), ("In Transit", 2), ("Delivered", 3), ("Cancelled", -1)]:
        sql("$p->prepare('UPDATE orders SET fulfillment_status=? WHERE id=?')->execute([" + json.dumps(status) + "," + str(facts["owned"]["id"]) + "]);$p->exec('DELETE FROM rate_limits');")
        tracked = customer.page("/track.php?" + urllib.parse.urlencode({"ref": ref, "email": facts["owned"]["email"]}))
        check(f'data-current-step="{step}"' in tracked and "Recorded milestone" in tracked, "Tracking maps saved stage and retains history: " + status)
        check(tracked.count('aria-current="step"') == (0 if step == -1 else 1), "Tracking has exactly one real current milestone: " + status)
    sql("$p->prepare(\"UPDATE orders SET fulfillment_status='Delivered' WHERE id=?\")->execute([" + str(facts["owned"]["id"]) + "]);$p->exec('DELETE FROM rate_limits');")
    fields = reorder_fields(customer, facts["owned"]["id"])
    before_cart = cart_state();before_business = business_state()
    check(customer.request("/reorder.php")[0] == 405, "Reorder cannot mutate through GET")
    check(customer.request("/reorder.php", {**fields, "_csrf": "invalid"})[0] == 403, "Reorder enforces CSRF")
    customer.request("/reorder.php", {**fields, "order_id": facts["other"]["id"]})
    check(cart_state() == before_cart, "Reorder cannot copy another customer's order")
    status, body, _, url = customer.request("/reorder.php", fields)
    feedback = body.decode("utf-8")
    check(status == 200 and "/account.php" in url and "4 units added to your cart" in feedback, "Reorder adds available quantities through POST/redirect")
    after = cart_state()
    own = [line for line in after if int(line["user_id"]) == facts["one"]]
    check(len(own) == 2 and {int(line["quantity"]) for line in own} == {2, 3}, "Reorder respects existing cart, product and variant stock caps")
    check("original option is unavailable" in feedback and "Removed Product" in feedback, "Skipped unavailable/deleted items receive clear feedback")
    check(business_state() == before_business, "Reorder never mutates old orders, payment/refund records, products or stock")
    status, body, _, _ = customer.request("/api.php?action=cart")
    data = json.loads(body)
    check(status == 200 and {float(line["price"]) for line in data["items"]} == {999.5, 888}, "Reordered cart uses current catalog/variant prices")
    customer.request("/reorder.php", fields)
    check(cart_state() == after, "Repeated form token cannot add twice")
    # Simulate a login identity switch inside this test-owned session only.
    sql("$_SESSION['user_id']=" + str(facts["two"]) + ";session_write_close();", customer.session())
    _, body, _, _ = customer.request("/reorder.php", fields)
    check(cart_state() == after and ref.encode() not in body, "Completed token is bound to its original user, even after an identity switch")
    customer = Client();customer.login("customer-one@example.test")
    fields = reorder_fields(customer, facts["cancelled"]["id"])
    sql("$p->exec('DELETE FROM cart_items');")
    before_cart = cart_state()
    sql("$p->exec(\"CREATE TRIGGER reorder_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture audit failure'\");")
    customer.request("/reorder.php", fields)
    check(cart_state() == before_cart, "A failed strict audit rolls the cart change back")
    sql("$p->exec('DROP TRIGGER reorder_audit_failure');")
    customer.request("/reorder.php", fields)
    check(len(cart_state()) == 1 and int(cart_state()[0]["quantity"]) == 1, "Cancelled past order can be reordered after retry")
    print(f"{checks} customer invoice/reorder/tracking HTTP and PDF checks passed in isolated {DATABASE}. Unicode parser: {PdfReader is not None}.")
finally:
    if server is not None:
        server.terminate();server.wait(timeout=10)
    log.seek(0);content=log.read();log.close()
    if prepared: fixture("drop")
    if b"PHP Fatal error" in content or b"PHP Warning" in content:
        raise AssertionError("PHP warning/fatal error in fixture server")
