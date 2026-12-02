"""Verify a visual-only workspace redesign against the private pre-change snapshots.

Run: python tests/admin-workspace-http.py
Owns two temporary PHP servers and one marked fixture DB; no live writes.
"""
from collections import Counter
from datetime import datetime
from contextlib import contextmanager
from html.parser import HTMLParser
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import subprocess
import tempfile
import time
import socket
import secrets
import shutil
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parent.parent
BASELINE = ROOT / "storage/private/deployment/admin-visual-baseline"
PHP = r"C:\xampp\php\php.exe"
DATABASE = "wbdv_verify_" + datetime.now().strftime("%Y%m%d%H%M%S")
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE,
       "WBDV_PAYMONGO_SECRET_KEY": "", "WBDV_PAYMONGO_PUBLIC_KEY": "",
       "WBDV_PAYMONGO_WEBHOOK_SECRET": "", "WBDV_APP_BASE_URL": "http://localhost/webdevtwo"}
SOURCE_FILES = ("admin.php", "sales-report.php", "audit-report.php")
checks = 0
servers = []
logs = []
prepared = False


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


def business_state():
    return sql("""
    $out=[];foreach(['orders','order_items','products','product_variants','categories','refund_requests',
      'refund_review_events','payment_records','tickets','ticket_messages','user_permissions'] as $table)
      $out[$table]=$p->query('SELECT * FROM '.$table)->fetchAll();
    echo json_encode($out);
    """)


class Page(HTMLParser):
    """Compare original controls, submit actions and visible copy independent of wrappers."""
    fields = ("name", "id", "type", "required", "disabled", "readonly", "pattern",
              "min", "max", "step", "minlength", "maxlength", "multiple", "accept",
              "autocomplete", "inputmode", "placeholder", "checked")

    def __init__(self, source):
        super().__init__(convert_charrefs=True)
        self.controls = []
        self.forms = []
        self.buttons = []
        self.text = []
        self.stack = []
        self.body = False
        self.captures = []
        self.feed(source)

    def signature(self, tag, attrs):
        values = [(key, attrs[key]) for key in self.fields if key in attrs]
        if attrs.get("name") != "_csrf" and "value" in attrs:
            values.append(("value", attrs["value"]))
        return tag, tuple(sorted(values))

    def handle_starttag(self, tag, pairs):
        attrs = dict(pairs)
        if tag == "body":
            self.body = True
        skip = tag in ("script", "style", "svg") or attrs.get("aria-hidden") == "true"
        if tag not in ("input", "br", "hr", "img", "meta", "link", "source", "wbr"):
            self.stack.append((tag, skip))
        if tag == "form":
            self.forms.append(tuple((k, attrs.get(k, default)) for k, default in
                                    (("action", ""), ("method", "get"), ("enctype", ""))))
        if tag == "input":
            self.controls.append(self.signature(tag, attrs))
        if tag in ("select", "textarea", "button"):
            self.captures.append({"tag": tag, "attrs": attrs, "text": [], "options": []})
        if tag == "option" and self.captures and self.captures[-1]["tag"] == "select":
            self.captures[-1]["options"].append([tuple(sorted(attrs.items())), ""])

    def handle_data(self, data):
        ignored = any(skip for _, skip in self.stack)
        if self.body and not ignored:
            self.text.append(data)
        if self.captures and not ignored:
            cap = self.captures[-1]
            cap["text"].append(data)
            if cap["tag"] == "select" and cap["options"] and any(t == "option" for t, _ in self.stack):
                cap["options"][-1][1] += data

    def handle_endtag(self, tag):
        if self.captures and self.captures[-1]["tag"] == tag:
            cap = self.captures.pop()
            content = "".join(cap["text"]).strip()
            if tag == "button":
                self.buttons.append((self.signature(tag, cap["attrs"]), cap["attrs"].get("type", "submit"),
                                     cap["attrs"].get("name", ""), cap["attrs"].get("value", ""),
                                     re.sub(r"\s+", " ", content)))
            else:
                detail = tuple((attrs, re.sub(r"\s+", " ", text.strip())) for attrs, text in cap["options"]) \
                    if tag == "select" else content
                self.controls.append((self.signature(tag, cap["attrs"]), detail))
        for i in range(len(self.stack) - 1, -1, -1):
            if self.stack[i][0] == tag:
                del self.stack[i:]
                break
        if tag == "body":
            self.body = False

    def words(self):
        return Counter(re.findall(r"\w+|[₱%]", " ".join(self.text), re.UNICODE))


class Client:
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path, form=None):
        body = urllib.parse.urlencode(form, doseq=True).encode() if form is not None else None
        try:
            result = self.opener.open(urllib.request.Request(self.base + path, data=body), timeout=20)
        except urllib.error.HTTPError as error:
            result = error
        return result.code, result.read().decode("utf-8"), result.geturl()

    def login(self, email="admin@example.com", password="admin123"):
        status, page, _ = self.request("/login.php")
        check(status == 200, "Fixture login page loads")
        match = re.search(r'name="_csrf" value="([^"]+)"', page)
        check(bool(match), "Fixture login has CSRF")
        status, _, url = self.request("/login.php", {
            "_csrf": html.unescape(match[1]), "email": email, "password": password, "next": "admin.php"})
        check(status == 200 and "/login.php" not in url, "Fixture login succeeds")


def start_server(router=None):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    log = tempfile.TemporaryFile()
    args = [PHP, "-d", "session.save_path=" + tempfile.gettempdir(),
            "-S", f"127.0.0.1:{port}", "-t", str(ROOT)]
    if router:
        args.append(str(router))
    server = subprocess.Popen(args, cwd=ROOT, env=ENV, stdout=log, stderr=log)
    servers.append(server)
    logs.append(log)
    base = f"http://127.0.0.1:{port}"
    for _ in range(60):
        try:
            if urllib.request.urlopen(base + "/health.php", timeout=1).status == 200:
                return base
        except (OSError, urllib.error.URLError):
            time.sleep(0.1)
    raise AssertionError("Fixture server did not become ready")


def php_quote(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


@contextmanager
def project_temp():
    parent = (ROOT / "storage/private/deployment").resolve()
    path = parent / ("admin-theme-fixture-" + secrets.token_hex(8))
    path.mkdir(mode=0o755)
    try:
        yield path
    finally:
        if not path.resolve().is_relative_to(parent):
            raise RuntimeError("Fixture cleanup escaped its private workspace directory")
        shutil.rmtree(path)


try:
    for filename in SOURCE_FILES:
        old = (BASELINE / filename).read_bytes()
        new = (ROOT / filename).read_bytes()
        old_mark = re.search(rb"<!doctype", old, re.I).start()
        new_mark = re.search(rb"<!doctype", new, re.I).start()
        check(old[:old_mark] == new[:new_mark], filename + " original PHP controller is byte-identical")
    fixture("prepare")
    prepared = True
    fixture("users")
    ticket = sql("""
    $customer=(int)$p->query("SELECT id FROM users WHERE email='customer-one@example.test'")->fetchColumn();
    $p->exec("INSERT INTO product_variants(product_id,sku,label,price,stock_qty,is_available)
      VALUES (1,'VISUAL-FIXTURE-SMALL','Size=Small','120.00',2,1),(1,'VISUAL-FIXTURE-LARGE','Size=Large','150.00',0,0)");
    $orderIds=[];
    foreach([['Delivered','cod','cod_collected'],['Shipped','gcash','approved'],
      ['Order Received','gcash','awaiting_verification'],['Cancelled','cod','cod_pending']] as $i=>$row){
      [$status,$method,$payment]=$row;$ref='BBPT-'.strtoupper(bin2hex(random_bytes(9)));
      $p->prepare("INSERT INTO orders(order_ref,user_id,customer_name,customer_email,phone,address,barangay,city,zip_code,
        subtotal,shipping_fee,total,payment_method,payment_status,fulfillment_status)
        VALUES (?,?,'Fixture Customer','customer-one@example.test','09123456789','12 Visual Test St','Barangay 1',
        'Manila','1000',2400,70,2470,?,?,?)")->execute([$ref,$customer,$method,$payment,$status]);
      $id=(int)$p->lastInsertId();$orderIds[]=$id;
      $p->prepare("INSERT INTO order_items(order_id,product_id,product_slug,product_name,image_path,unit_price,quantity,line_total)
        VALUES (?,1,'baby-pillow-blue','Fixture Baby Pillow','images/boy-product1.png',120,20,2400)")->execute([$id]);
      $p->prepare("INSERT INTO payment_records(order_id,transaction_ref,payment_method,status,amount,safe_details_json)
        VALUES (?,?,?,?,2470,'{}')")->execute([$id,'VISUAL-PAY-'.bin2hex(random_bytes(7)),$method,$payment]);
      $p->prepare("INSERT INTO order_status_history(order_id,status,note) VALUES (?,?,'Visual fixture history')")->execute([$id,$status]);
      if($status==='Shipped')$p->prepare("INSERT INTO shipment_records(order_id,shipment_ref,courier_name,courier_tracking_number)
        VALUES (?,?,'Fixture Courier','VISUAL-TRACK-1001')")->execute([$id,'BPT-'.bin2hex(random_bytes(7))]);
    }
    $p->prepare("INSERT INTO tickets(ticket_ref,order_id,customer_user_id,customer_name,customer_email,subject,category,
       status,customer_replied,queue_label) VALUES (?,?,?,'Fixture Customer','customer-one@example.test',
       'Fixture support conversation','General Support','New',1,'General Support')")
       ->execute(['BPT-TK-'.bin2hex(random_bytes(7)),$orderIds[0],$customer]);
    $ticket=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO ticket_messages(ticket_id,sender_type,sender_user_id,author_name,author_email,message_text)
       VALUES (?,'customer',?,'Fixture Customer','customer-one@example.test','Keep every field and message visible.')")
       ->execute([$ticket,$customer]);
    $p->prepare("INSERT INTO refund_requests(refund_ref,order_id,ticket_id,customer_user_id,request_type,review_status)
      VALUES (?,?,?,?,'refund','pending')")->execute(['BPT-RF-'.bin2hex(random_bytes(7)),$orderIds[0],$ticket,$customer]);
    $p->prepare("INSERT INTO audit_logs(actor_user_id,event_key,details_json) VALUES (1,'fixture.visual_check',?)")
      ->execute(['{"fixture":"preserve controls and copy"}']);
    echo json_encode($ticket);
    """)
    with project_temp() as temp:
        temp = Path(temp)
        for filename in SOURCE_FILES:
            source = (BASELINE / filename).read_text("utf-8").replace("__DIR__", php_quote(ROOT.as_posix()))
            (temp / filename).write_text(source, encoding="utf-8", newline="\n")
        mappings = ",".join(php_quote("/" + f) + "=>" + php_quote((temp / f).as_posix()) for f in SOURCE_FILES)
        router = temp / "router.php"
        router.write_text("<?php $routes=[" + mappings + "];$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);"
                          "if(isset($routes[$path])){require $routes[$path];return true;}return false;",
                          encoding="utf-8")
        old_base = start_server(router)
        new_base = start_server()
        old_admin, new_admin = Client(old_base), Client(new_base)
        old_admin.login()
        new_admin.login()
        before = business_state()
        routes = ["/admin.php?tab=" + tab for tab in
                  ("dashboard", "orders", "products", "categories", "staff", "crm", "refunds",
                   "logistics", "settings", "recovery", "audit")]
        routes.append("/admin.php?tab=crm&ticket=" + str(ticket))
        routes.extend(("/sales-report.php", "/audit-report.php"))
        for route in routes:
            old_status, old_html, _ = old_admin.request(route)
            new_status, new_html, _ = new_admin.request(route)
            check(new_status == old_status == 200, "Baseline/current route loads: " + route)
            old_page, new_page = Page(old_html), Page(new_html)
            for label, original, upgraded in (("fields/options", old_page.controls, new_page.controls),
                                               ("form actions", old_page.forms, new_page.forms),
                                               ("button labels/actions", old_page.buttons, new_page.buttons)):
                missing = Counter(original) - Counter(upgraded)
                check(not missing, route + " preserves " + label + ": " + repr(list(missing)[:2]))
            # Inventory-aware badges intentionally replace Available with Out of Stock.
            # Ignore only their plain display text; the original controls/actions above
            # and all other page copy must still match the protected visual baseline.
            badge_copy = r'<span\b[^>]*class="catalog-status(?:\s[^"]*)?"[^>]*>[^<]*</span>'
            old_copy = Page(re.sub(badge_copy, "", old_html)).words()
            new_copy = Page(re.sub(badge_copy, "", new_html)).words()
            missing_words = old_copy - new_copy
            check(not missing_words, route + " preserves original visible copy: " + repr(missing_words))
            check("admin-workspace.css" in new_html and "admin-workspace.js" in new_html,
                  route + " loads the shared premium presentation assets")
        check(business_state() == before, "Workspace GET views leave business rows and permissions unchanged")
        limited = Client(new_base)
        limited.login("staff@example.test", "fixture-password-123")
        for route in ("/admin.php?tab=products", "/admin.php?tab=staff", "/admin.php?tab=refunds", "/audit-report.php"):
            status, body, _ = limited.request(route)
            check(status == 403 or ("permission" in body.lower() and "VISUAL-FIXTURE-SMALL" not in body),
                  "Limited staff retains permission boundary: " + route)
        customer = Client(new_base)
        customer.login("customer-one@example.test", "fixture-password-123")
        status, _, _ = customer.request("/admin.php")
        check(status == 403, "Customer still cannot access admin workspace")
        for route in ("/sales-report.php", "/audit-report.php"):
            status, _, _ = customer.request(route)
            check(status == 403, "Customer still cannot access report: " + route)
        print(f"{checks} admin visual controller/form/copy/permission HTTP checks passed in isolated {DATABASE}.")
        browser_script = os.environ.get("WBDV_ADMIN_BROWSER_CHECK", "")
        if browser_script:
            script = Path(browser_script).resolve(strict=True)
            allowed = (ROOT / "storage/private/deployment").resolve()
            if not script.is_relative_to(allowed) or not script.is_file() or script.suffix != ".mjs":
                raise RuntimeError("Optional browser checker must be a private workspace .mjs file")
            # The fixture servers stay alive until this controlled read-only checker exits.
            subprocess.run(["node", str(script), new_base], cwd=ROOT, env=ENV, check=True)
finally:
    for server in servers:
        server.terminate()
        server.wait(timeout=10)
    errors = []
    for log in logs:
        log.seek(0)
        content = log.read()
        log.close()
        if b"PHP Fatal error" in content or b"PHP Warning" in content:
            errors.append("PHP warning/fatal error in a temporary workspace server")
    if prepared:
        fixture("drop")
    if errors:
        raise AssertionError("; ".join(errors))
