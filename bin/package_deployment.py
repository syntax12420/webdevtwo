#!/usr/bin/env python3
"""Build a sanitized PHP hosting ZIP; never connects to a host or database."""

from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_OUTPUT = ROOT / "implementation-guide" / "deployment-package.zip"
GUIDE = ROOT / "implementation-guide" / "DEPLOYMENT.md"

# Keep runtime entry points explicit: new scratch PHP files and configuration
# files must never enter a release just because they exist beside index.php.
RUNTIME_FILES = """
.htaccess account.php admin-catalog.css admin.php api.php app.css audit-report.php
admin-dashboard.css admin-dashboard.js home-experience.css home-experience.js
admin-workspace.css admin-workspace.js
customer-experience.css wishlist.js wishlist-api.php invoice.php reorder.php customer-orders.js
assets/fonts/NotoSans-Regular.ttf assets/fonts/NotoSans-OFL.txt
assets/images/male-avatar.png assets/images/female-avatar.png
inline-card.css inline-card.js paymongo-intent.php
barangay-data.js change-password.php checkout-app.js checkout-validation.js
checkout.js checkout.php checkoutstyle.css common.css config.example.php contact.php
forgot-password.php health.php homestyle.css hosted-card.js index.php login.php
loginstyle.css logout.php mainstyle.css notification-open.php order-link.php
pages.php pagesstyle.css password-ui.css password-ui.js payment-receipt.php
paymongo-start.php paymongo-webhook.php person-name-validation.js receipt-download.php
receipt.php reset-password.php sales-report.php script.js shop-filters.js shop.php
shopstyle.css signup.php site-ui.css site-ui.js terms.php ticket.php track.php
validate_checkout.php waybill.php
""".split()
CLI_FILES = ["bin/create_admin.php", "bin/migrate_audit_fixes.php", "bin/verify_deployment.php",
             "bin/order_maintenance.php", "bin/reconcile_legacy_gcash.php"]
SQL_FILES = [
    "database/schema.sql", "database/seed.sql", "database/migrate_from_legacy.sql",
    "database/repair_order_item_variants.sql",
    "database/reconcile_order8.sql",
]
PROTECTION_FILES = [
    "storage/.htaccess", "storage/private/.htaccess", "storage/private/receipts/.htaccess",
    "uploads/.htaccess", "uploads/products/.htaccess",
]
EMPTY_DIRECTORIES = ["app/storage/", "app/storage/private/", "app/storage/private/receipts/", "app/uploads/products/"]
IMAGE_SUFFIXES = {".png", ".jpg", ".jpeg", ".webp", ".gif", ".ico", ".svg"}
PRODUCT_IMAGE_SUFFIXES = {".png", ".jpg", ".jpeg", ".webp"}
PRIVATE_ALLOWED = {"app/" + path for path in PROTECTION_FILES if path.startswith("storage/")}
PRIVATE_ALLOWED.update(path for path in EMPTY_DIRECTORIES if path.startswith("app/storage/"))


def safe_name(name: str) -> None:
    parts = PurePosixPath(name).parts
    if not parts or name.startswith("/") or "\\" in name or ":" in name or any(p in {".", ".."} for p in parts):
        raise ValueError(f"Unsafe archive path: {name}")
    lowered = [part.casefold() for part in parts]
    blocked = {".git", ".agents", ".codex", ".aws", "tests", "backups", "implementation-guide", "replacements", "snippets"}
    if any(part in blocked for part in lowered):
        raise ValueError(f"Internal path cannot be packaged: {name}")
    basename = lowered[-1]
    if basename in {"config.local.php", "local_default_admin.sql", "cname", ".env"}:
        raise ValueError(f"Sensitive/development file cannot be packaged: {name}")
    if (basename.startswith("config.") and basename != "config.example.php") or re.search(r"\.(?:bak|log|tmp|env)$", basename):
        raise ValueError(f"Configuration/temporary file cannot be packaged: {name}")
    if name.startswith("app/storage/") and name not in PRIVATE_ALLOWED:
        raise ValueError(f"Private storage contents cannot be packaged: {name}")
    if name.startswith("app/uploads/") and not (
        name in {"app/uploads/.htaccess", "app/uploads/products/", "app/uploads/products/.htaccess"}
        or (name.startswith("app/uploads/products/") and PurePosixPath(name).suffix.casefold() in PRODUCT_IMAGE_SUFFIXES)
    ):
        raise ValueError(f"Customer/non-public upload cannot be packaged: {name}")


def source_file(relative: str) -> Path:
    path = ROOT / relative
    resolved = path.resolve(strict=True)
    if not resolved.is_relative_to(ROOT) or resolved != path.absolute() or not path.is_file():
        raise ValueError(f"Source must be a regular workspace file, without symlinks/junctions: {relative}")
    return path


def hosting_sql(raw: bytes) -> bytes:
    text = raw.decode("utf-8-sig").replace("\r\n", "\n")
    # The repository SQL uses top-level CREATE DATABASE/USE statements. Strip
    # complete statements, including a future multiline CREATE DATABASE clause.
    text = re.sub(r"(?im)^[ \t]*CREATE[ \t]+DATABASE\b[^;]*;[ \t]*(?:\n|$)", "", text)
    text = re.sub(r"(?im)^[ \t]*USE[ \t]+(?:`[^`]+`|[A-Za-z0-9_]+)[ \t]*;[ \t]*(?:\n|$)", "", text)
    if re.search(r"(?im)^[ \t]*(?:CREATE[ \t]+DATABASE\b|USE[ \t]+)", text):
        raise ValueError("SQL still contains a database creation/selection statement")
    return ("-- Hosting package: select your host-assigned database before importing.\n" + text).encode("utf-8")


def zip_time(path: Path | None) -> tuple[int, int, int, int, int, int]:
    if path is None:
        return (2000, 1, 1, 0, 0, 0)
    value = time.gmtime(path.stat().st_mtime)
    if not 1980 <= value.tm_year <= 2107:
        return (2000, 1, 1, 0, 0, 0)
    return (value.tm_year, value.tm_mon, value.tm_mday, value.tm_hour, value.tm_min, value.tm_sec // 2 * 2)


def entries() -> dict[str, tuple[bytes, tuple[int, int, int, int, int, int]]]:
    selected = set(RUNTIME_FILES + CLI_FILES + SQL_FILES + PROTECTION_FILES)
    selected.update(path.relative_to(ROOT).as_posix() for path in (ROOT / "includes").rglob("*.php"))
    selected.update(path.relative_to(ROOT).as_posix() for path in (ROOT / "database/migrations").glob("*.sql"))
    selected.update(path.relative_to(ROOT).as_posix() for path in (ROOT / "images").rglob("*") if path.is_file() and path.suffix.casefold() in IMAGE_SUFFIXES)
    selected.update(path.relative_to(ROOT).as_posix() for path in (ROOT / "uploads/products").rglob("*") if path.is_file() and path.suffix.casefold() in PRODUCT_IMAGE_SUFFIXES)
    selected.update(path.relative_to(ROOT).as_posix() for path in ROOT.glob("*.html"))
    # This is the bundled geographic dataset, never a customer/database export.
    selected.add("data/metro-manila-barangays.json")
    result = {}
    for relative in sorted(selected):
        name = "app/" + relative
        safe_name(name)
        path = source_file(relative)
        raw = path.read_bytes()
        result[name] = (hosting_sql(raw) if path.suffix.casefold() == ".sql" else raw, zip_time(path))
    guide = source_file(GUIDE.relative_to(ROOT).as_posix())
    result["DEPLOYMENT.md"] = (guide.read_bytes(), zip_time(guide))
    template = source_file("implementation-guide/INFINITYFREE-CONFIG.example.php")
    result["INFINITYFREE-CONFIG.example.php"] = (template.read_bytes(), zip_time(template))
    for directory in EMPTY_DIRECTORIES:
        safe_name(directory)
        result[directory] = (b"", zip_time(None))
    manifest = {
        "format": 1,
        "application_directory": "app",
        "database_sql": "Host-assigned database; CREATE DATABASE and USE statements removed from package copies.",
        "configuration": "Create config.local.php on the target; local credentials and development admin SQL are excluded.",
        "files": [
            {"path": name, "bytes": len(data), "sha256": hashlib.sha256(data).hexdigest()}
            for name, (data, _) in sorted(result.items()) if not name.endswith("/")
        ],
        "empty_directories": sorted(EMPTY_DIRECTORIES),
    }
    result["manifest.json"] = ((json.dumps(manifest, indent=2, ensure_ascii=True) + "\n").encode("utf-8"), zip_time(None))
    return result


def inspect_archive(path: Path) -> tuple[int, int]:
    with zipfile.ZipFile(path) as archive:
        names = archive.namelist()
        if len(names) != len(set(names)):
            raise ValueError("Archive contains duplicate paths")
        for name in names:
            safe_name(name)
        manifest = json.loads(archive.read("manifest.json"))
        expected = {item["path"] for item in manifest["files"]}
        actual = {name for name in names if not name.endswith("/") and name != "manifest.json"}
        if expected != actual:
            raise ValueError("Archive and manifest file lists differ")
        for item in manifest["files"]:
            data = archive.read(item["path"])
            if len(data) != item["bytes"] or hashlib.sha256(data).hexdigest() != item["sha256"]:
                raise ValueError("Manifest mismatch: " + item["path"])
            if item["path"].endswith(".sql") and re.search(rb"(?im)^[ \t]*(?:CREATE[ \t]+DATABASE\b|USE[ \t]+)", data):
                raise ValueError("Archive SQL selects/creates a database")
        required = {"app/.htaccess", "app/config.example.php", "INFINITYFREE-CONFIG.example.php", *PRIVATE_ALLOWED, "app/bin/create_admin.php", "app/bin/migrate_audit_fixes.php", "app/bin/verify_deployment.php"}
        if not required.issubset(names):
            raise ValueError("Archive is missing required runtime/protection files")
        bad = archive.testzip()
        if bad:
            raise ValueError("Archive CRC failure: " + bad)
        return len(actual), sum(item["bytes"] for item in manifest["files"])


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, default=DEFAULT_OUTPUT)
    parser.add_argument("--inspect", action="store_true", help="Inspect the existing archive without rebuilding")
    arguments = parser.parse_args()
    output = arguments.output.resolve()
    if not output.is_relative_to(ROOT) or output.suffix.casefold() != ".zip":
        raise ValueError("Output must be a .zip file inside the project workspace")
    if not arguments.inspect:
        contents = entries()
        output.parent.mkdir(parents=True, exist_ok=True)
        temporary = None
        try:
            with tempfile.NamedTemporaryFile(prefix="deployment-", suffix=".zip.tmp", dir=output.parent, delete=False) as handle:
                temporary = Path(handle.name)
            with zipfile.ZipFile(temporary, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
                for name, (data, timestamp) in sorted(contents.items()):
                    info = zipfile.ZipInfo(name, date_time=timestamp)
                    info.create_system = 3
                    info.external_attr = ((stat.S_IFDIR | 0o750) if name.endswith("/") else (stat.S_IFREG | 0o644)) << 16
                    if name.endswith("/"):
                        info.external_attr |= 0x10
                    archive.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
            inspect_archive(temporary)
            os.replace(temporary, output)
        finally:
            if temporary is not None and temporary.exists():
                temporary.unlink()
    count, byte_count = inspect_archive(output)
    digest = hashlib.sha256(output.read_bytes()).hexdigest()
    print(f"Verified package: {output.relative_to(ROOT).as_posix()}")
    print(f"{count} files, {byte_count:,} uncompressed bytes; sensitive paths excluded; SQL database selection removed.")
    print(f"SHA256: {digest}")


if __name__ == "__main__":
    main()
