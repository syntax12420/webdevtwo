"""Run scoped backend and canonical payment checks in one disposable database.

No merchant requests are made: PHP cURL execution is disabled and transports
are controlled fixtures. The existing local database is never selected.
"""
from pathlib import Path
from datetime import datetime
import os
import subprocess

ROOT = Path(__file__).resolve().parent.parent
PHP = r"C:\xampp\php\php.exe"
DATABASE = "wbdv_verify_" + datetime.now().strftime("%Y%m%d%H%M%S")
ENV = {**os.environ, "WBDV_DB_NAME": DATABASE, "WBDV_LOCAL_CARD_TEST_MODE": "false"}
prepared = False
try:
    subprocess.run([PHP, "tests/fixture-database.php", "prepare", DATABASE], cwd=ROOT, env=ENV,
                   capture_output=True, text=True, check=True)
    prepared = True
    for target in ["tests/backend-operations.php", "tests/inline-card-integration.php"]:
        result = subprocess.run([PHP, "-d", "disable_functions=curl_exec", target, DATABASE],
                                cwd=ROOT, env=ENV, capture_output=True, text=True)
        if result.returncode:
            raise AssertionError(result.stdout + result.stderr)
        print(result.stdout.strip())
    preview = subprocess.run([PHP, "bin/order_maintenance.php"], cwd=ROOT, env=ENV,
                             capture_output=True, text=True, check=True)
    assert '"mode": "preview"' in preview.stdout
    print("CLI defaults to preview.")
finally:
    if prepared:
        subprocess.run([PHP, "tests/fixture-database.php", "drop", DATABASE], cwd=ROOT, env=ENV,
                       capture_output=True, text=True, check=True)
