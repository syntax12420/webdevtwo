"""Actual product-create/edit HTTP regression test; owns a disposable DB/server.

Run: python tests/admin-product-http.py
Requires local XAMPP PHP/MySQL. No live store rows or provider calls are used.
"""
from pathlib import Path
from datetime import datetime
import base64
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
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE}
marker = ("product-http-" + secrets.token_hex(20)).encode()
image = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jL1sAAAAASUVORK5CYII="
) + marker
checks = 0


def check(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def fixture(action):
    return subprocess.run([PHP, str(ROOT / "tests/fixture-database.php"), action, DATABASE],
                          cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)


def saved():
    code = """
    ini_set('session.save_path',sys_get_temp_dir());
    require 'includes/bootstrap.php'; $p=db();
    if(!preg_match('/^wbdv_verify_[0-9]{14}$/',$p->query('SELECT DATABASE()')->fetchColumn())
       ||(int)$p->query('SELECT id FROM __wbdv_test_fixture')->fetchColumn()!==918273)exit(2);
    echo json_encode(['products'=>$p->query('SELECT id,slug,name,image_path FROM products ORDER BY id')->fetchAll(),
      'audits'=>$p->query("SELECT COUNT(*) FROM audit_logs WHERE event_key IN ('product.created','product.updated')")->fetchColumn()]);
    """
    p = subprocess.run([PHP, "-r", code], cwd=ROOT, env=ENV, capture_output=True, text=True, check=True)
    return json.loads(p.stdout)


prepared = False
server = None
log = tempfile.TemporaryFile()
try:
    fixture("prepare")
    prepared = True
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    base = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(
        [PHP, "-d", "session.save_path=" + tempfile.gettempdir(), "-S", f"127.0.0.1:{port}", "-t", str(ROOT)],
        cwd=ROOT, env=ENV, stdout=log, stderr=log)
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(path, form=None, upload=None):
        headers = {}
        body = None
        if upload is not None:
            filename, content = upload
            boundary = "product-test-" + secrets.token_hex(12)
            body = b""
            for k, v in form.items():
                body += (f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n').encode()
            body += (f'--{boundary}\r\nContent-Disposition: form-data; name="product_image"; filename="{filename}"\r\n'
                     'Content-Type: image/png\r\n\r\n').encode() + content + f"\r\n--{boundary}--\r\n".encode()
            headers["Content-Type"] = "multipart/form-data; boundary=" + boundary
        elif form is not None:
            body = urllib.parse.urlencode(form).encode()
        try:
            response = opener.open(urllib.request.Request(base + path, data=body, headers=headers), timeout=15)
        except urllib.error.HTTPError as e:
            response = e
        return response.code, response.read().decode("utf-8")

    for attempt in range(60):
        try:
            status, _ = request("/health.php")
            if status == 200:
                break
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.1)
    else:
        raise AssertionError("Fixture server did not become ready")
    _, page = request("/login.php")
    token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', page)[1])
    status, page = request("/login.php", {"_csrf": token, "email": "admin@example.com", "password": "admin123"})
    check(status == 200 and "Invalid email or password" not in page, "Fixture admin login")
    _, page = request("/admin.php?tab=products")
    token = html.unescape(re.search(r'name="_csrf" value="([^"]+)"', page)[1])
    paths = re.findall(r'<input\b[^>]*name="image_path"[^>]*>', page)
    check(bool(paths) and all("required" not in field for field in paths), "Upload alternative does not require a path")
    check('enctype="multipart/form-data"' in page, "Create form supports uploads")
    baseline = saved()
    common = {"_csrf": token, "action": "product_save", "product_id": "0",
              "name": "Regression Product", "description": "Product creation HTTP fixture",
              "category": "Uncategorized", "price": "125.00", "stock_qty": "3", "available": "1"}

    def save(slug, path="", upload=None, extra=None):
        fields = {**common, "slug": slug, "image_path": path, **(extra or {})}
        status, page = request("/admin.php?tab=products", fields, upload)
        check(status == 200, "Create/edit route returns a page")
        check("Unknown modifier" not in page, "Image regex produces no PHP warning")
        return page

    page = save("fixture-existing", "images/boy-product1.png")
    check("Product saved." in page, "Existing local image creates product")
    rows = saved()
    local = next(p for p in rows["products"] if p["slug"] == "fixture-existing")
    check(local["image_path"] == "images/boy-product1.png", "Existing path saved correctly")
    check(len(rows["products"]) == len(baseline["products"]) + 1, "Database inserted one product")

    for slug, path in [("fixture-upload", ""), ("fixture-override", "images/not-present.png")]:
        page = save(slug, path, ("client filename.png", image))
        check("Product saved." in page, "Valid multipart upload creates product: " + slug)
        row = next(p for p in saved()["products"] if p["slug"] == slug)
        check(bool(re.fullmatch(r"uploads/products/[a-f0-9]{36}\.png", row["image_path"])), "Canonical uploaded path")
        check((ROOT / row["image_path"]).read_bytes() == image, "Uploaded file actually stored")

    page = save("fixture-existing", "images/boy-product2.png", extra={"product_id": local["id"]})
    check("Product saved." in page, "Edit with existing image succeeds")
    check(next(p for p in saved()["products"] if p["id"] == local["id"])["image_path"] == "images/boy-product2.png",
          "Edited path saved correctly")

    count = len(saved()["products"])
    for slug, path, upload, message in [
        ("fixture-missing", "images/no-such-file.png", None, "Select an existing local image"),
        ("fixture-traversal", "images/../images/boy-product1.png", None, "Select an existing local image"),
        ("fixture-empty", "", None, "Select an existing local image"),
        ("fixture-disguised", "", ("fake.png", b"This is not an image " + marker), "Choose a valid JPG"),
        ("bad slug!", "images/boy-product1.png", None, "Use a product slug"),
        ("fixture-existing", "images/boy-product1.png", None, "already in use"),
    ]:
        page = save(slug, path, upload)
        check(message in page, "Actionable validation: " + slug)
        check(len(saved()["products"]) == count, "Rejected submission creates no product: " + slug)
    audits = saved()["audits"]
    check(int(audits) == 4, "Three creates and one edit have transactional audit entries")
    print(f"{checks} admin product HTTP/database/upload checks passed in isolated {DATABASE}.")
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    log.seek(0)
    log_bytes = log.read()
    log.close()
    # Delete only test-owned image bytes with our unpredictable trailing marker.
    directory = (ROOT / "uploads/products").resolve()
    for path in directory.glob("*.png"):
        if path.parent.resolve() == directory and re.fullmatch(r"[a-f0-9]{36}\.png", path.name):
            if path.read_bytes() == image:
                path.unlink()
    if prepared:
        fixture("drop")
    if b"Unknown modifier" in log_bytes or b"PHP Fatal error" in log_bytes:
        raise AssertionError("Unexpected PHP regex/fatal error in fixture server log")
