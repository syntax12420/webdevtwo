"""Customer wishlist/shop/presentation integration checks on an owned fixture.

Run: python tests/customer-experience-http.py
Optional: WBDV_CUSTOMER_BROWSER_CHECK points to a private workspace .mjs script.
Never submits to the live store or makes payment-provider requests.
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

ROOT = Path(__file__).resolve().parents[1]
PHP = r"C:\xampp\php\php.exe"
DATABASE = "wbdv_verify_" + datetime.now().strftime("%Y%m%d%H%M%S")
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE,
       "WBDV_PAYMONGO_PUBLIC_KEY": "", "WBDV_PAYMONGO_SECRET_KEY": "",
       "WBDV_PAYMONGO_WEBHOOK_SECRET": "", "WBDV_APP_BASE_URL": "http://localhost/webdevtwo"}
BASE = ""
checks = 0
prepared = False
server = None
log = tempfile.TemporaryFile()


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


def fixture(action):
    subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                   cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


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
        self.token = ""

    def request(self, path, form=None, payload=None, csrf=True):
        headers = {}
        body = None
        if payload is not None:
            body = json.dumps(payload).encode()
            headers = {"Content-Type": "application/json", "Accept": "application/json"}
            if csrf:
                headers["X-CSRF-Token"] = self.token
        elif form is not None:
            body = urllib.parse.urlencode(form).encode()
        try:
            response = self.opener.open(urllib.request.Request(BASE + path, data=body, headers=headers), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        data = response.read()
        return response.code, data.decode("utf-8", errors="replace"), response.headers

    def page(self, path):
        status, source, headers = self.request(path)
        token = re.search(r'<meta\b[^>]*name="csrf-token"[^>]*content="([^"]+)"', source)
        if token:
            self.token = html.unescape(token[1])
        return status, source, headers

    def login(self, email, password="fixture-password-123"):
        _, page, _ = self.page("/login.php")
        token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', page)[1])
        status, source, _ = self.request("/login.php", form={"_csrf": token, "email": email,
                                                           "password": password, "next": "shop.php"})
        check(status == 200 and "Invalid email or password" not in source, "Fixture customer/admin sign-in")
        self.page("/shop.php")

    def wishlist(self, payload=None, csrf=True):
        status, body, _ = self.request("/wishlist-api.php", payload=payload, csrf=csrf)
        try:
            data = json.loads(body)
        except json.JSONDecodeError as error:
            raise AssertionError("Wishlist response must be JSON, HTTP " + str(status)) from error
        return status, data


try:
    fixture("prepare")
    prepared = True
    fixture("users")
    facts = sql("""
    $p->exec(file_get_contents('database/migrations/005_customer_wishlist.sql'));
    $p->exec('UPDATE products SET available=0');
    $insert=$p->prepare("INSERT INTO products(slug,name,description,price,category,image_path,available,stock_qty,created_at)
      VALUES (?,?,'Customer experience fixture',?,'Fixture Care','images/boy-product1.png',?,?,?)");
    $ids=[];
    foreach([
      ['hundred','Fixture Hundred',100,1,8,'2026-01-01 12:00:00'],
      ['ten','Fixture Ten',10,1,8,'2026-03-01 12:00:00'],
      ['twenty','Fixture Twenty',20,1,8,'2026-02-01 12:00:00'],
      ['variant','Fixture Variant',999,1,0,'2025-12-01 12:00:00'],
      ['hidden','Fixture Hidden',7,0,8,'2026-04-01 12:00:00'],
      ['empty','Fixture Empty',30,1,0,'2025-11-01 12:00:00']
    ] as [$key,$name,$price,$available,$stock,$created]){
      $insert->execute(['fixture-sort-'.$key,$name,$price,$available,$stock,$created]);$ids[$key]=(int)$p->lastInsertId();
    }
    $p->prepare("INSERT INTO product_variants(product_id,label,price,stock_qty,is_available) VALUES (?,'Fixture Small',5,8,1),(?,'Fixture Large',15,4,1)")
      ->execute([$ids['variant'],$ids['variant']]);
    $user=(int)$p->query("SELECT id FROM users WHERE email='customer-one@example.test'")->fetchColumn();
    $other=(int)$p->query("SELECT id FROM users WHERE email='customer-two@example.test'")->fetchColumn();
    $p->prepare('INSERT INTO carts(user_id) VALUES (?)')->execute([$user]);$cart=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO cart_items(cart_id,product_id,variant_key,quantity) VALUES (?,?,'',2)")->execute([$cart,$ids['hundred']]);
    $order=$p->prepare("INSERT INTO orders(order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,
      subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status)
      VALUES (?,?,'Customer One','customer-one@example.test','09123456789','12 Fixture St','Barangay 1','Manila','1000',20,70,90,'cod',?,?)");
    $line=$p->prepare("INSERT INTO order_items(order_id,product_id,product_slug,product_name,image_path,unit_price,quantity,line_total)
      VALUES (?,?,'fixture-sort-ten','Saved Fixture Ten','images/boy-product1.png',10,2,20)");
    foreach([['BBPT-CUSTOMER-DONE-001','Delivered','cod_collected'],['BBPT-CUSTOMER-SHIP-001','Shipped','cod_pending'],['BBPT-CUSTOMER-CANCEL-001','Cancelled','cod_pending']] as [$ref,$status,$payment]){
      $order->execute([$ref,$user,$payment,$status]);$oid=(int)$p->lastInsertId();$line->execute([$oid,$ids['ten']]);
      $p->prepare("INSERT INTO order_status_history(order_id,status,note) VALUES (?,'Order Received','Fixture order placed'),(?,?,'Fixture actual status')")
        ->execute([$oid,$oid,$status]);
    }
    echo json_encode(['ids'=>$ids,'user'=>$user,'other'=>$other]);
    """)
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        port = listener.getsockname()[1]
    BASE = f"http://127.0.0.1:{port}"
    server = subprocess.Popen([PHP, "-d", "session.save_path=" + tempfile.gettempdir(), "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
                              cwd=ROOT, env=ENV, stdout=log, stderr=log)
    guest = Client()
    for _ in range(60):
        try:
            if guest.request("/health.php")[0] == 200:
                break
        except (OSError, urllib.error.URLError):
            time.sleep(.1)
    else:
        raise AssertionError("Fixture server did not become ready")

    status, shop, _ = guest.page("/shop.php")
    check(status == 200, "Shop loads with fixture catalog")
    check('id="shop-sort"' in shop and all(value in shop for value in ('value="price-asc"','value="price-desc"','value="newest"')),
          "Shop supplies all three sorting choices")
    check('id="shop-wishlist-only"' in shop and 'id="wishlist-status"' in shop,
          "Wishlist filter and accessible feedback are rendered")
    hearts = re.findall(r'<button\b[^>]*data-wishlist-slug="([^"]+)"[^>]*>', shop)
    check(len(hearts) == 5 and len(set(hearts)) == 5, "Each visible product card has its own wishlist button")
    check("fixture-sort-hidden" not in hearts, "Hidden products do not leak into wishlist card controls")
    status, catalog_source, _ = guest.request("/api.php?action=catalog")
    catalog = json.loads(catalog_source)
    check(status == 200 and len(catalog["products"]) == 5, "Existing catalog API remains usable")
    check(all("id" in row and "created_at" in row for row in catalog["products"]),
          "Fresh catalog carries real ID/date metadata for sorting")

    status, data = guest.wishlist()
    check(status == 200 and data["mode"] == "guest" and data["slugs"] == [], "Guest server wishlist remains separate and empty")
    status, data = guest.wishlist({"slug":"fixture-sort-ten","saved":True})
    check(status in (401,403), "Guest cannot write to an account wishlist")

    first, second, staff = Client(), Client(), Client()
    first.login("customer-one@example.test")
    second.login("customer-two@example.test")
    staff.login("admin@example.com", "admin123")
    before_cart = sql("echo json_encode($p->query('SELECT cart_id,product_id,variant_id,variant_key,quantity FROM cart_items ORDER BY id')->fetchAll());")
    status, data = first.wishlist({"slug":"fixture-sort-ten","saved":True}, csrf=False)
    check(status == 403, "Wishlist changes require CSRF")
    status, data = first.wishlist({"slug":"fixture-sort-ten","saved":True})
    check(status == 200 and data["slugs"] == ["fixture-sort-ten"], "Customer saves a product")
    status, data = first.wishlist({"slug":"fixture-sort-ten","saved":True})
    check(status == 200 and data["slugs"] == ["fixture-sort-ten"], "Repeat save is idempotent")
    check(sql("echo json_encode((int)$p->query('SELECT COUNT(*) FROM customer_wishlist')->fetchColumn());") == 1,
          "Unique wishlist record is saved once")
    status, data = second.wishlist()
    check(status == 200 and data["slugs"] == [], "Another customer cannot read the first wishlist")
    status, data = first.wishlist({"slug":"fixture-sort-twenty","saved":True,"user_id":facts["other"]})
    check(status == 200 and "fixture-sort-twenty" in data["slugs"], "Server binds wishlist write to the signed-in account")
    check(second.wishlist()[1]["slugs"] == [], "Forged user ID cannot write another customer's list")
    for payload in ({"slug":"fixture-sort-ten","saved":"false"}, {"slug":["fixture-sort-ten"],"saved":True},
                    {"slug":"not-a-real-product","saved":True},{"slug":"fixture-sort-hidden","saved":True}):
        status, data = first.wishlist(payload)
        check(400 <= status < 500 and data.get("ok") is False, "Invalid or unavailable wishlist save is rejected")
    status, data = first.wishlist({"slug":"fixture-sort-empty","saved":True})
    check(status == 200 and "fixture-sort-empty" in data["slugs"], "Visible out-of-stock products may be saved for later")
    sql("$p->exec(\"UPDATE products SET available=0 WHERE slug='fixture-sort-ten'\");")
    status, data = first.wishlist({"slug":"fixture-sort-ten","saved":False})
    check(status == 200 and "fixture-sort-ten" not in data["slugs"], "A saved product can be removed after it becomes hidden")
    sql("$p->exec(\"UPDATE products SET available=1 WHERE slug='fixture-sort-ten'\");")
    status, data = staff.wishlist()
    check(status == 403, "Staff/admin do not share customer wishlists")
    status, data = staff.wishlist({"slug":"fixture-sort-ten","saved":True})
    check(status == 403, "Staff/admin cannot create customer wishlist rows")
    after_cart = sql("echo json_encode($p->query('SELECT cart_id,product_id,variant_id,variant_key,quantity FROM cart_items ORDER BY id')->fetchAll());")
    check(after_cart == before_cart, "Wishlist mutations preserve all saved cart lines/quantities")
    for slug in first.wishlist()[1]["slugs"]:
        first.wishlist({"slug":slug,"saved":False})
    check(first.wishlist()[1]["slugs"] == [], "Customer can clear saved products without affecting another session")

    for route in ("index.php","shop.php","contact.php","track.php","checkout.php","pages.php","login.php","signup.php","forgot-password.php","receipt.php","terms.php"):
        status, page, _ = guest.page("/" + route)
        check(status == 200 and "customer-experience.css" in page
              and re.search(r'<body\b[^>]*class="[^"]*\bcustomer-experience\b', page),
              "Shared customer visual assets load: " + route)
    _, account, _ = first.page("/account.php")
    check("customer-experience.css" in account, "Signed-in account receives shared customer styling")
    status, contact, _ = guest.page("/contact.php")
    check('id="customer-faq"' in contact and len(re.findall(r'<details\b[^>]*class="[^"]*\bfaq-item\b',contact)) >= 3,
          "Contact page provides native collapsible FAQ items")
    check(re.search(r"shipping|delivery",contact,re.I) and re.search(r"return|refund",contact,re.I),
          "FAQ covers delivery and return/refund questions")
    for asset in ("customer-experience.css","wishlist.js"):
        status, body, _ = guest.request("/" + asset)
        check(status == 200 and len(body) > 100, "New public customer asset serves: " + asset)
    status, admin_source, _ = staff.page("/admin.php")
    check(status == 200 and "customer-experience.css" not in admin_source,
          "Customer theme stays separate from Admin Workspace")
    browser_script = os.environ.get("WBDV_CUSTOMER_BROWSER_CHECK", "")
    if browser_script:
        script = Path(browser_script).resolve(strict=True)
        allowed = (ROOT / "storage/private/deployment").resolve()
        if not script.is_relative_to(allowed) or script.suffix != ".mjs" or not script.is_file():
            raise RuntimeError("Browser checker must be a private workspace .mjs file")
        subprocess.run(["node",str(script),BASE],cwd=ROOT,env=ENV,check=True)
    print(f"{checks} customer wishlist/shop/presentation HTTP checks passed in isolated {DATABASE}.")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    content=log.read()
    log.close()
    if prepared:
        fixture("drop")
    if b"PHP Fatal error" in content or b"PHP Warning" in content:
        raise AssertionError("Unexpected PHP warning/fatal error in the fixture server")
