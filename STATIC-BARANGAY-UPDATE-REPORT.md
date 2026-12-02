# WBDV 1.5 — Static Barangay Options Update

## What changed

- Replaced the empty Metro Manila Barangay JSON with hardcoded local options for the 17 cities already enabled in `includes/shipping.php`.
- Embedded the same JSON payload in `barangay-data.js`; checkout makes no data-fetch request and requires no spreadsheet download or import.
- Corrected Caloocan's numbered entries: Barangay 176 is represented by Barangay 176-A through 176-F, yielding 193 Caloocan records in the local options.
- Added/retained “Other / Enter manually” for a valid address not present in the dropdown. Server-side checks still restrict the city to existing shipping coverage and validate a non-empty name within the existing length limit.
- Removed obsolete workbook downloader/builder scripts and updated README/troubleshooting/testing documentation accordingly.
- Preserved the existing schema repair for `order_items.variant_label`; no database schema is changed by the static list update.

## Bundled city options

- Valenzuela: 33
- Malabon: 21
- Navotas: 18
- Caloocan: 193
- Quezon City: 142
- Manila: 897
- San Juan: 21
- Mandaluyong: 27
- Marikina: 16
- Pasig: 30
- Makati: 23
- Taguig: 38
- Pasay: 201
- Parañaque: 16
- Las Piñas: 20
- Muntinlupa: 9
- Pateros: 10

Total predefined options: **1715**. These are static convenience options based on existing city/Barangay records, not a live synchronized directory. The manual-entry fallback covers cases where a locally listed name is missing or spelled differently.

## Tests performed

- JSON parses successfully.
- Every city in `includes/shipping.php` has a matching static list.
- Browser JavaScript payload matches `data/metro-manila-barangays.json`.
- `includes/barangay.php`, `api.php`, and `validate_checkout.php` pass PHP syntax checks (full project checks are recorded in the accompanying test report inside the ZIP).
- `barangay-data.js` and `checkout-app.js` pass `node --check`.

## Limitations

Live checkout and database-backed validation could not be run because this environment has no PDO database driver/MySQL service. Browser interaction should be tested in XAMPP. No external Barangay import is required for the updated package.
