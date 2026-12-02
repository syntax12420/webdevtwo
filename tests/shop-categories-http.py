"""Dynamic product-category HTTP regression on an owned disposable DB/server.

Run: python tests/shop-categories-http.py
No writes reach the live store and no payment-provider requests are made.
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
import unicodedata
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
    ini_set('session.save_path',sys_get_temp_dir()); require 'includes/bootstrap.php'; $p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
       ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    """
    result = subprocess.run([PHP, "-r", guard + code], cwd=ROOT, env=ENV,
                            capture_output=True, text=True, check=True)
    return json.loads(result.stdout) if result.stdout.strip() else None


def normalize(value):
    return " ".join("".join(c for c in unicodedata.normalize("NFD", value)
                           if unicodedata.category(c) != "Mn").lower().split())


class ShopPage(HTMLParser):
    def __init__(self, source):
        super().__init__()
        self.depth = 0
        self.buttons = []
        self.current = None
        self.unexpected_category_images = []
        self.products = {}
        self.feed(source)

    def handle_starttag(self, tag, attributes):
        attrs = dict(attributes)
        if tag == "div":
            if attrs.get("id") == "shop-category-filters":
                self.depth = 1
            elif self.depth:
                self.depth += 1
        if self.depth and tag == "button" and "data-shop-category" in attrs:
            self.current = {"key": attrs["data-shop-category"], "label": "",
                            "pressed": attrs.get("aria-pressed"),
                            "controls": attrs.get("aria-controls")}
        if self.depth and tag in ("img", "script"):
            self.unexpected_category_images.append(tag)
        if tag == "div" and "data-product-id" in attrs:
            self.products[attrs["data-product-id"]] = attrs.get("data-category")

    def handle_data(self, data):
        if self.current is not None:
            self.current["label"] += data

    def handle_endtag(self, tag):
        if tag == "button" and self.current is not None:
            self.current["label"] = self.current["label"].strip()
            self.buttons.append(self.current)
            self.current = None
        if tag == "div" and self.depth:
            self.depth -= 1

    def category_labels(self):
        return [button["label"] for button in self.buttons if button["key"] != "all"]


try:
    fixture("prepare")
    prepared = True
    sql("""
    $insert=$p->prepare("INSERT INTO products(slug,name,description,price,category,image_path,available,stock_qty)
        VALUES (?,?, 'Dynamic category fixture',125,?,'images/boy-product1.png',?,?)");
    foreach([
        ['fixture-mattress','Fixture Mattress','Mattresses',1,3],
        ['fixture-pillow','Fixture Pillow','Pillows',1,3],
        ['fixture-lotion','Gentle Baby Lotion','Baby Lotion',1,3],
        ['fixture-lotion-repeat','Travel Lotion',' baby lotion ',1,3],
        ['fixture-special','Care Kit','Care <img src=x onerror=alert(1)> & More',1,3],
        ['fixture-blank','No Category','',1,3],
        ['fixture-all','All Category Item','All',1,3],
        ['fixture-hidden','Hidden Item','Hidden Only',0,3],
        ['fixture-zero','Diapers','Diapering',1,0],
        ['fixture-accent','Accent Item','Bébé Care',1,3]
    ] as [$slug,$name,$category,$available,$stock]) $insert->execute([$slug,$name,$category,$available,$stock]);
    """)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    base = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(
        [PHP, "-d", "session.save_path=" + tempfile.gettempdir(), "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
        cwd=ROOT, env=ENV, stdout=log, stderr=log)

    def request(path):
        try:
            response = urllib.request.urlopen(base + path, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8")

    for _ in range(60):
        try:
            if request("/health.php")[0] == 200:
                break
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.1)
    else:
        raise AssertionError("Fixture server did not become ready")

    status, source = request("/shop.php")
    page = ShopPage(source)
    check(status == 200, "Shop loads with product-backed categories")
    check(bool(page.buttons) and page.buttons[0]["key"] == "all"
          and page.buttons[0]["label"] == "All", "All remains the first global filter")
    check(page.buttons[0]["pressed"] == "true"
          and all(button["controls"] == "product-grid" for button in page.buttons),
          "Server-rendered filters retain accessible selection and grid references")
    labels = page.category_labels()
    normalized = [normalize(label) for label in labels]
    for category in ("Mattresses", "Pillows", "Baby Lotion", "Uncategorized", "All", "Diapering", "Bébé Care"):
        check(normalize(category) in normalized, "Products supply category: " + category)
    check(normalized.count("baby lotion") == 1, "Trimmed case-insensitive duplicates create one filter")
    check(len(normalized) == len(set(normalized)), "Server category buttons are unique")
    check("hidden only" not in normalized, "Unavailable-only categories are excluded")
    check("diapering" in normalized, "Available out-of-stock catalog items retain their category")
    special = "Care <img src=x onerror=alert(1)> & More"
    check(special in labels, "Special category characters preserve their literal label")
    check(not page.unexpected_category_images, "Category text cannot inject image/script elements")
    check("Care &lt;img" in source and "&amp; More" in source,
          "Server escapes special category text and attributes")
    check(any(button["key"] == "category:All" for button in page.buttons),
          "A saved category named All does not collide with the global filter")
    check(page.products["fixture-lotion"] == "Baby Lotion"
          and page.products["fixture-special"] == special,
          "Catalog cards retain exact saved category data")

    status, response = request("/api.php?action=catalog")
    catalog = json.loads(response)
    check(status == 200 and catalog["ok"] is True, "Catalog API loads")
    check(isinstance(catalog.get("categories"), list), "Catalog API includes its distinct categories")
    api_categories = [normalize(value) for value in catalog["categories"]]
    check(set(api_categories) == set(normalized), "API and initial shop use the same category source")
    check(len(api_categories) == len(set(api_categories)), "API category list is unique")
    check("hidden only" not in api_categories, "API hides unavailable-only category labels")
    check(next(p for p in catalog["products"] if p["slug"] == "fixture-lotion")["category"] == "Baby Lotion",
          "API products retain saved categories for exact matching")
    check("fixture-hidden" not in {p["slug"] for p in catalog["products"]},
          "Unavailable products are absent from the customer catalog")

    sql("""
    $p->prepare("INSERT INTO products(slug,name,description,price,category,image_path,available,stock_qty)
      VALUES ('fixture-new','New Baby Product','New category fixture',175,?,'images/boy-product1.png',1,2)")
      ->execute(['Newborn Skincare']);
    """)
    status, refreshed_source = request("/shop.php")
    refreshed = ShopPage(refreshed_source)
    check(status == 200 and "Newborn Skincare" in refreshed.category_labels(),
          "A newly added category appears on the next shop load without source edits")
    status, response = request("/api.php?action=catalog")
    check("Newborn Skincare" in json.loads(response)["categories"],
          "Catalog hydration also receives the new database category")
    sql("$p->exec(\"UPDATE products SET category='Travel Care' WHERE slug='fixture-new'\");")
    status, response = request("/api.php?action=catalog")
    renamed = json.loads(response)["categories"]
    check("Travel Care" in renamed and "Newborn Skincare" not in renamed,
          "Renaming a product category replaces the old category in API data")
    _, renamed_source = request("/shop.php")
    renamed_page = ShopPage(renamed_source)
    check("Travel Care" in renamed_page.category_labels()
          and "Newborn Skincare" not in renamed_page.category_labels(),
          "Server-rendered filters track renamed categories")
    sql("$p->exec(\"UPDATE products SET available=0 WHERE slug='fixture-new'\");")
    _, response = request("/api.php?action=catalog")
    check("Travel Care" not in json.loads(response)["categories"],
          "Removing the last available category product removes its API filter")
    _, hidden_source = request("/shop.php")
    check("Travel Care" not in ShopPage(hidden_source).category_labels(),
          "Removing the last available category product removes its server filter")
    sql("$p->exec(\"UPDATE products SET available=0\");")
    _, response = request("/api.php?action=catalog")
    empty = json.loads(response)
    check(empty["categories"] == [] and empty["products"] == [],
          "Empty catalogs return empty product/category collections")
    _, empty_source = request("/shop.php")
    empty_page = ShopPage(empty_source)
    check(len(empty_page.buttons) == 1 and empty_page.buttons[0]["key"] == "all",
          "An empty catalog keeps only the global All button")

    linked = sql("""
    $p->prepare("INSERT INTO categories(name,slug,description) VALUES ('Original Care','fixture-linked-care','Rename fixture')")->execute();
    $categoryId=(int)$p->lastInsertId();
    $insert=$p->prepare("INSERT INTO products(slug,name,description,price,category,category_id,image_path,available,stock_qty)
      VALUES (?,?,'Linked category fixture',?,'Original Care',?,'images/boy-product1.png',1,?)");
    $insert->execute(['fixture-linked-cream','Linked Baby Cream','175.50',$categoryId,3]);
    $insert->execute(['fixture-linked-oil','Linked Baby Oil','220.00',$categoryId,7]);
    echo json_encode(['category_id'=>$categoryId,'immutable'=>$p->query("SELECT id,slug,price,stock_qty,available,category_id FROM products WHERE slug LIKE 'fixture-linked-%' ORDER BY id")->fetchAll()]);
    """)
    category_id = int(linked["category_id"])
    admin = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def admin_request(path, form=None):
        body = urllib.parse.urlencode(form).encode() if form is not None else None
        try:
            response = admin.open(urllib.request.Request(base + path, data=body), timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8")

    status, login_page = admin_request("/login.php")
    token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', login_page)[1])
    status, _ = admin_request("/login.php", {
        "_csrf": token, "email": "admin@example.com", "password": "admin123", "next": "admin.php"
    })
    check(status == 200, "Fixture administrator signs in for the actual category editor")
    status, category_page = admin_request("/admin.php?tab=categories")
    token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', category_page)[1])
    status, result_page = admin_request("/admin.php?tab=categories", {
        "_csrf": token, "action": "category_save", "category_id": category_id,
        "name": "Renamed Care", "description": "Renamed through admin"
    })
    check(status == 200 and "Category saved." in result_page, "Actual admin category rename succeeds")
    labels = sql("echo json_encode($p->query('SELECT category FROM products WHERE category_id="
                 + str(category_id) + " ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));")
    check(labels == ["Renamed Care", "Renamed Care"], "Admin rename synchronizes all linked product category labels")
    unchanged = sql("""echo json_encode($p->query("SELECT id,slug,price,stock_qty,available,category_id
        FROM products WHERE slug LIKE 'fixture-linked-%' ORDER BY id")->fetchAll());""")
    check(unchanged == linked["immutable"], "Category rename preserves linked prices, stock, availability and IDs")
    _, response = request("/api.php?action=catalog")
    renamed_api = json.loads(response)
    check("Renamed Care" in renamed_api["categories"] and "Original Care" not in renamed_api["categories"],
          "Catalog API uses the new admin category name")
    check(all(p["category"] == "Renamed Care" for p in renamed_api["products"]
              if p["slug"].startswith("fixture-linked-")),
          "Catalog product metadata uses synchronized category names")
    _, response = request("/shop.php")
    check("Renamed Care" in ShopPage(response).category_labels()
          and "Original Care" not in ShopPage(response).category_labels(),
          "Server-rendered filters follow the actual admin rename")
    audit = sql("""echo json_encode($p->query("SELECT details_json FROM audit_logs
        WHERE event_key='category.updated' ORDER BY id DESC LIMIT 1")->fetchColumn());""")
    check(json.loads(audit)["updated_product_labels"] == 2,
          "Category audit records the number of synchronized product labels")

    fixture("fail-audit-on")
    try:
        admin_request("/admin.php?tab=categories", {
            "_csrf": token, "action": "category_save", "category_id": category_id,
            "name": "Rollback Care", "description": "This change must roll back"
        })
    finally:
        fixture("fail-audit-off")
    category_name = sql("echo json_encode($p->query('SELECT name FROM categories WHERE id="
                        + str(category_id) + "')->fetchColumn());")
    labels = sql("echo json_encode($p->query('SELECT category FROM products WHERE category_id="
                 + str(category_id) + " ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));")
    check(category_name == "Renamed Care", "Audit failure rolls back the category name")
    check(labels == ["Renamed Care", "Renamed Care"], "Audit failure rolls back every linked product label")
    _, response = request("/api.php?action=catalog")
    categories = json.loads(response)["categories"]
    check("Renamed Care" in categories and "Rollback Care" not in categories,
          "Failed rename never leaks into customer filter data")
    print(f"{checks} dynamic category HTTP/API/database checks passed in isolated {DATABASE}.")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    output = log.read()
    log.close()
    if prepared:
        fixture("drop")
    if b"PHP Fatal error" in output or b"PHP Warning" in output:
        raise AssertionError("Unexpected PHP warning/fatal error in fixture server")
