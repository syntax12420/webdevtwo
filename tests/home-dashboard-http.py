"""Exercise the home/dashboard experience on a self-owned fixture DB/server.

Run: python tests/home-dashboard-http.py
No live database writes, external provider calls, or browser/CDN requests.
"""
from pathlib import Path
from datetime import datetime
from html.parser import HTMLParser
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
DEADLINE = "2099-12-31T23:59:59+08:00"
START = "2099-12-01T00:00:00+08:00"
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE,
       "WBDV_FLASH_SALE_STARTS_AT": START, "WBDV_FLASH_SALE_ENDS_AT": DEADLINE,
       "WBDV_FLASH_SALE_LABEL": "Fixture promotion & collection"}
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


class Tags(HTMLParser):
    def __init__(self, source):
        super().__init__()
        self.tags = []
        self.feed(source)

    def handle_starttag(self, tag, attrs):
        self.tags.append((tag, dict(attrs)))

    def having(self, key, value=None):
        return [attrs for _, attrs in self.tags if key in attrs and (value is None or attrs[key] == value)]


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
        return response.code, response.read().decode("utf-8", errors="replace"), response.geturl()

    def login(self, email, password):
        status, page, _ = self.request("/login.php")
        token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', page)[1])
        status, _, url = self.request("/login.php", {
            "_csrf": token, "email": email, "password": password, "next": "account.php"})
        check(status == 200 and "/login.php" not in url, "Fixture account sign-in")


def chart_json(page):
    match = re.search(r'<script\b[^>]*\bid="dashboard-chart-data"[^>]*>(.*?)</script>', page, re.S)
    check(bool(match), "Authorized dashboard embeds chart JSON")
    return json.loads(match[1])


def catalog_product_card(page, name):
    for card in re.findall(r'<article class="catalog-product-card">(.*?)</article>', page, re.S):
        heading = re.search(r'<h3>(.*?)</h3>', card, re.S)
        if heading and html.unescape(heading[1]) == name:
            return card
    raise AssertionError("Missing product card: " + name)


def catalog_variant_summary(card, label):
    for summary in re.findall(r'<details class="catalog-variant-row"[^>]*><summary>(.*?)</summary>', card, re.S):
        name = re.search(r'<span class="catalog-variant-name">([^<]*)', summary)
        if name and html.unescape(name[1]) == label:
            return summary
    raise AssertionError("Missing variant summary: " + label)


def check_catalog_status(fragment, label, css_class, message):
    badge = re.search(r'<span\b[^>]*class="([^"]*\bcatalog-status\b[^"]*)"[^>]*>([^<]*)</span>', fragment)
    check(bool(badge) and html.unescape(badge[2]).strip() == label
          and css_class in badge[1].split(), message)


try:
    fixture("prepare")
    prepared = True
    fixture("users")
    facts = sql("""
    $p->exec('UPDATE products SET available=0');
    $p->exec("INSERT INTO categories(name,slug,description) VALUES ('Fixture Pillows','fixture-pillows',''),('Fixture Mattresses','fixture-mattresses','')");
    $cats=$p->query("SELECT id,name FROM categories WHERE slug LIKE 'fixture-%'")->fetchAll();
    $category=[];foreach($cats as $c)$category[$c['name']]=(int)$c['id'];
    $product=$p->prepare("INSERT INTO products(slug,name,description,price,category,category_id,image_path,available,stock_qty)
       VALUES (?,?, 'Fixture catalog entry',?,?,?,'images/boy-product1.png',?,?)");
    $ids=[];
    foreach([
      ['winner','Soft <Pillow> & Calm',150,'Fixture Pillows',1,10],
      ['variant','Variant Mattress',999,'Fixture Mattresses',1,0],
      ['sandbox','Sandbox Candidate',50,'Fixture Pillows',1,7],
      ['four','Four Unit Pillow',60,'Fixture Pillows',1,4],
      ['five','Five Unit Pillow',65,'Fixture Pillows',1,5],
      ['empty','Empty Shelf',70,'Fixture Pillows',1,0],
      ['hidden','Hidden Product',80,'Fixture Pillows',0,50],
      ['blocked-variants','Unavailable Options',100,'Fixture Mattresses',1,50],
    ] as [$key,$name,$price,$cat,$available,$stock]){
      $product->execute(['fixture-'.$key,$name,$price,$cat,$category[$cat],$available,$stock]);
      $ids[$key]=(int)$p->lastInsertId();
    }
    $variant=$p->prepare("INSERT INTO product_variants(product_id,label,price,stock_qty,is_available) VALUES (?,?,?,?,?)");
    foreach([[$ids['variant'],'Available option',85,2,1],[$ids['variant'],'Hidden cheap option',1,20,0],
      [$ids['variant'],'Empty cheap option',5,0,1],[$ids['blocked-variants'],'Hidden option',1,25,0],
      [$ids['blocked-variants'],'Empty option',1,0,1]] as $v)$variant->execute($v);
    $order=$p->prepare("INSERT INTO orders(order_ref,customer_name,customer_email,phone,address,barangay,city,zip_code,
      subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status,created_at)
      VALUES (?, 'Fixture Buyer','buyer@example.test','09123456789','12 Test St','Barangay 1','Manila','1000',?,70,?,?,?, ?,DATE_SUB(CURDATE(),INTERVAL ? DAY)+INTERVAL 12 HOUR)");
    $item=$p->prepare("INSERT INTO order_items(order_id,product_id,product_slug,product_name,image_path,unit_price,quantity,line_total)
      VALUES (?,? ,?,'Saved fixture item','images/boy-product1.png',?,?,?)");
    foreach([
      ['winner',8,150,'cod','cod_collected','Delivered',0],
      ['variant',2,85,'gcash','approved','Delivered',2],
      ['sandbox',999,50,'card','approved','Delivered',0],
      ['four',999,60,'cod','cod_pending','Order Received',0],
      ['five',999,65,'gcash','approved','Cancelled',0],
      ['five',1000,65,'cod','cod_collected','Delivered',40]
    ] as [$key,$qty,$price,$method,$payment,$status,$days]){
      $subtotal=$qty*$price;
      $order->execute(['BBPT-'.strtoupper(bin2hex(random_bytes(9))),$subtotal,$subtotal+70,$method,$payment,$status,$days]);
      $oid=(int)$p->lastInsertId();$item->execute([$oid,$ids[$key],'fixture-'.$key,$price,$qty,$subtotal]);
      if($method==='card')$p->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json)
        VALUES (?,?,'card','approved',?,?)")->execute([$oid,'TEST-'.bin2hex(random_bytes(10)),$subtotal+70,
         json_encode(['provider'=>'paymongo','provider_confirmation'=>true,'livemode'=>false])]);
    }
    $staff=(int)$p->query("SELECT id FROM users WHERE email='staff@example.test'")->fetchColumn();
    $p->prepare('DELETE FROM user_permissions WHERE user_id=?')->execute([$staff]);
    $p->prepare("INSERT INTO user_permissions(user_id,permission_key) VALUES (?,'products.inventory')")->execute([$staff]);
    echo json_encode(['ids'=>$ids,'today'=>$p->query('SELECT CURDATE()')->fetchColumn()]);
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

    status, home, _ = guest.request("/index.php")
    check(status == 200, "Guest home page loads")
    tags = Tags(home)
    check(len(tags.having("data-home-slide")) == 3, "Home has three promotional slides")
    for key in ["data-carousel-prev", "data-carousel-next", "data-carousel-pause"]:
        check(bool(tags.having(key)), "Carousel has " + key)
    check(len(tags.having("data-carousel-dot")) == 3, "Carousel has three slide choices")
    check(bool(tags.having("id", "bagSidebar")) and bool(tags.having("id", "home-cart-count")), "Existing guest cart hooks remain")
    check('data-authenticated="0"' in home and "Sign In" in home, "Guest authentication navigation remains")
    check(bool(tags.having("name", "csrf-token")), "Home retains CSRF token")
    sale = tags.having("id", "home-flash-sale")
    check(bool(sale) and sale[0].get("data-countdown-end") == DEADLINE, "Configured campaign uses exact fixed deadline")
    check(sale[0].get("data-countdown-start") == START and sale[0].get("data-countdown-state") == "scheduled",
          "Configured fixed start overrides the private local date and renders a scheduled campaign")
    check("Sale starts in" in home and 'datetime="'+START+'"' in home and 'datetime="'+DEADLINE+'"' in home,
          "Both PHT campaign dates and opening countdown status are rendered")
    check("Fixture promotion &amp; collection" in home, "Configured offer is escaped and displayed")
    _, reload_home, _ = guest.request("/index.php")
    check(Tags(reload_home).having("id", "home-flash-sale")[0].get("data-countdown-end") == DEADLINE,
          "Reload does not restart the campaign deadline")
    check(Tags(reload_home).having("id", "home-flash-sale")[0].get("data-countdown-start") == START,
          "Reload cannot move the opening date")
    campaigns = sql("""
    require 'includes/home-merchandising.php';
    $now=new DateTimeImmutable('2030-01-01T00:00:00+08:00');
    echo json_encode([
      home_flash_sale([],$now),
      home_flash_sale(['flash_sale_ends_at'=>'2029-12-31T23:59:59+08:00'],$now),
      home_flash_sale(['flash_sale_ends_at'=>'2030-02-30T00:00:00+08:00'],$now),
      home_flash_sale(['flash_sale_ends_at'=>'2030-12-31T23:59:59'],$now)
    ]);
    """)
    check(campaigns[0]["status"] == "coming-soon", "Unconfigured sale does not imply an active promotion")
    check(campaigns[1]["status"] == "ended", "Expired sale stays ended without restarting")
    check(campaigns[2]["status"] == campaigns[3]["status"] == "coming-soon", "Invalid date or missing timezone cannot activate a sale")
    for asset in ["/home-experience.js", "/home-experience.css", "/images/baby-image.png"]:
        check(guest.request(asset)[0] == 200, "Local homepage asset serves: " + asset)
    for attrs in tags.having("src"):
        source = attrs.get("src", "")
        if source.startswith("images/"):
            check((ROOT / source).is_file(), "Home image asset exists: " + source)

    recommendations = sql("require 'includes/home-merchandising.php';echo json_encode(home_recommendations($p,8));")
    by_slug = {row["slug"]: row for row in recommendations}
    check(recommendations[0]["slug"] == "fixture-winner", "Recommendations rank recent recognized sales first")
    check(int(by_slug["fixture-winner"]["units_30d"]) == 8, "Recorded COD contributes recommendation units")
    check(int(by_slug["fixture-variant"]["units_30d"]) == 2, "Approved GCash contributes recommendation units")
    check(int(by_slug["fixture-sandbox"]["units_30d"]) == 0, "Sandbox card sales do not influence ranking")
    check(int(by_slug["fixture-five"]["units_30d"]) == 0, "Old and cancelled sales do not influence ranking")
    check("fixture-empty" not in by_slug and "fixture-hidden" not in by_slug, "OOS and hidden products are not recommended")
    check("fixture-blocked-variants" not in by_slug, "Stale parent stock cannot recommend unavailable variants")
    check(float(by_slug["fixture-variant"]["display_price"]) == 85 and int(by_slug["fixture-variant"]["sellable_stock"]) == 2,
          "Recommendations use lowest in-stock available variant price and stock")
    check("Soft &lt;Pillow&gt; &amp; Calm" in home and "<Pillow>" not in home, "Recommendation product names are escaped")
    for row in recommendations[:4]:
        check("shop.php#product-" + row["slug"] in home, "Recommendation links to its shop product")
    _, shop, _ = guest.request("/shop.php")
    for row in recommendations[:4]:
        check(bool(Tags(shop).having("id", "product-" + row["slug"])), "Shop supplies matching product anchor")

    customer = Client()
    customer.login("customer-one@example.test", "fixture-password-123")
    _, customer_home, _ = customer.request("/index.php")
    check('data-authenticated="1"' in customer_home and "My Orders" in customer_home, "Customer home preserves account navigation")
    admin = Client()
    admin.login("admin@example.com", "admin123")
    status, dashboard, _ = admin.request("/admin.php")
    check(status == 200, "Admin dashboard loads")
    payload = chart_json(dashboard)
    sales = payload["sales"]
    check(len(sales["labels"]) == len(sales["values"]) == len(sales["orders"]) == 14, "Sales chart contains exactly fourteen complete slots")
    check(sales["labels"][-1] == facts["today"], "Sales chart ends on database calendar today")
    check(sum(sales["values"]) == 1510, "Sales graph recognizes only COD collected and approved GCash totals with shipping")
    check(sales["values"][-1] == 1270 and sales["values"][-3] == 240, "Sales graph groups actual order dates")
    check(sales["values"][-2] == 0 and sales["orders"][-2] == 0, "No-order dates are filled with zero")
    categories = dict(zip(payload["categories"]["labels"], payload["categories"]["values"]))
    check(sum(categories.values()) == 66370, "Category graph uses recognized item values including older recognized merchandise")
    check(categories.get("Fixture Mattresses") == 170, "Category graph uses actual saved merchandise amount")
    check(bool(Tags(dashboard).having("id", "sales-trends-chart")) and bool(Tags(dashboard).having("id", "category-performance-chart")),
          "Dashboard has both chart canvases")
    check(bool(re.search(r'https://[^"]+/chart\.js@4\.5\.1/[^"]+', dashboard)), "Chart.js CDN version is pinned")
    for asset in ["/admin-dashboard.js", "/admin-dashboard.css"]:
        check(admin.request(asset)[0] == 200, "Local dashboard asset serves: " + asset)
    for key, name, expected in [
        ("empty", "Empty Shelf", "inventory-stock-out"),
        ("four", "Four Unit Pillow", "inventory-stock-low"),
        ("five", "Five Unit Pillow", "inventory-stock-healthy"),
        ("variant", "Variant Mattress", "inventory-stock-healthy"),
    ]:
        row = re.search(r'<tr\b[^>]*class="([^"]*)"[^>]*>(?:(?!</tr>).)*' + re.escape(name) + r'(?:(?!</tr>).)*</tr>', dashboard, re.S)
        check(bool(row) and expected in row[1], "Inventory state for " + key)
    _, other_tab, _ = admin.request("/admin.php?tab=products")
    check("dashboard-chart-data" not in other_tab and "chart.js@" not in other_tab, "Chart library/data only appear on dashboard")
    for name, label, css_class in [
        ("Empty Shelf", "Out of Stock", "is-out-of-stock"),
        ("Four Unit Pillow", "Available", "is-available"),
        ("Five Unit Pillow", "Available", "is-available"),
        ("Hidden Product", "Hidden", "is-hidden"),
        ("Variant Mattress", "Available", "is-available"),
    ]:
        check_catalog_status(catalog_product_card(other_tab, name), label, css_class,
                             "Products inventory badge for " + name)
    empty_card = catalog_product_card(other_tab, "Empty Shelf")
    check("checked" in Tags(empty_card).having("name", "available")[0],
          "Zero stock changes display status without clearing the shop visibility control")
    variant_card = catalog_product_card(other_tab, "Variant Mattress")
    check_catalog_status(catalog_variant_summary(variant_card, "Empty cheap option"),
                         "Out of Stock", "is-out-of-stock", "Zero-stock visible variant is out of stock")
    check_catalog_status(catalog_variant_summary(variant_card, "Hidden cheap option"),
                         "Hidden", "is-hidden", "Hidden variant remains hidden with positive stock")
    # Deliberately leave stale positive parent stock: saved variant inventory must win.
    variant_id = int(facts["ids"]["variant"])
    hidden_id = int(facts["ids"]["hidden"])
    sql(f"$p->exec('UPDATE products SET stock_qty=50 WHERE id={variant_id}');"
        f"$p->exec('UPDATE product_variants SET stock_qty=0 WHERE product_id={variant_id}');"
        f"$p->exec('UPDATE products SET stock_qty=0 WHERE id={hidden_id}');")
    _, depleted, _ = admin.request("/admin.php?tab=products")
    depleted_card = catalog_product_card(depleted, "Variant Mattress")
    check_catalog_status(depleted_card, "Out of Stock", "is-out-of-stock",
                         "All-zero variants override stale positive product stock")
    check_catalog_status(catalog_variant_summary(depleted_card, "Available option"),
                         "Out of Stock", "is-out-of-stock", "Depleted variant changes its own badge")
    check_catalog_status(catalog_variant_summary(depleted_card, "Hidden cheap option"),
                         "Hidden", "is-hidden", "Hidden variant remains hidden with zero stock")
    check_catalog_status(catalog_product_card(depleted, "Hidden Product"),
                         "Hidden", "is-hidden", "Hidden product remains hidden with zero stock")
    sql(f"$p->exec(\"UPDATE product_variants SET stock_qty=3 WHERE product_id={variant_id} AND label='Available option'\");")
    _, restocked, _ = admin.request("/admin.php?tab=products")
    restocked_card = catalog_product_card(restocked, "Variant Mattress")
    check_catalog_status(restocked_card, "Available", "is-available",
                         "Restocked variant restores product availability badge")
    check_catalog_status(catalog_variant_summary(restocked_card, "Available option"),
                         "Available", "is-available", "Restocked variant restores its own badge")
    flags = sql(f"echo json_encode([$p->query('SELECT available FROM products WHERE id={variant_id}')->fetchColumn(),"
                f"$p->query('SELECT available FROM products WHERE id={hidden_id}')->fetchColumn(),"
                f"$p->query(\"SELECT is_available FROM product_variants WHERE product_id={variant_id} AND label='Empty cheap option'\")->fetchColumn()]);")
    check([int(value) for value in flags] == [1, 0, 1],
          "Badge rendering preserves saved product and variant visibility flags")
    for asset in ["/admin-catalog.css", "/admin-workspace.css"]:
        status, stylesheet, _ = admin.request(asset)
        check(status == 200 and ".catalog-status.is-out-of-stock" in stylesheet,
              "Out-of-stock red styling is available before JavaScript: " + asset)
    staff = Client()
    staff.login("staff@example.test", "fixture-password-123")
    _, restricted, _ = staff.request("/admin.php")
    check("dashboard-chart-data" not in restricted and "chart.js@" not in restricted, "Inventory-only staff receive no sales analytics data/library")
    check("inventory-watch-table" in restricted, "Inventory-only staff retain inventory access")
    check("Saved fixture item" not in home and "buyer@example.test" not in home, "Public home does not expose customer/order details")
    sql("$p->exec(\"UPDATE orders SET payment_status='pending'\");")
    _, empty_dashboard, _ = admin.request("/admin.php")
    empty_data = chart_json(empty_dashboard)
    check(sum(empty_data["sales"]["values"]) == 0, "No recognized sales produces an all-zero trend rather than sample values")
    check(empty_data["categories"]["values"] == [], "No recognized merchandise produces an empty category dataset")
    fallback = sql("require 'includes/home-merchandising.php';echo json_encode(home_recommendations($p,4));")
    check(len(fallback) == 4 and all(int(row["units_30d"]) == 0 for row in fallback),
          "Recommendation fallback uses real in-stock catalog entries without fabricated sales")
    print(f"{checks} home/dashboard HTTP, catalog, chart and permission checks passed in isolated {DATABASE}.")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    log_bytes = log.read()
    log.close()
    if prepared:
        fixture("drop")
    if b"PHP Fatal error" in log_bytes or b"PHP Warning" in log_bytes:
        raise AssertionError("Unexpected PHP warning/fatal error in fixture server log")
