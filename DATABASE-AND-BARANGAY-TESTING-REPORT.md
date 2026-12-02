# WBDV v1.5 — Database and Static Barangay Testing Report

## Checks performed against the current package

- PHP syntax: **34/34 PHP files passed** `php -l`.
- JavaScript syntax: **5/5 JavaScript files passed** `node --check`.
- CSS parsing: **9 stylesheets, 0 parse errors** with `tinycss2`.
- Barangay JSON: parses successfully, contains 17 city lists, and reports static data as bundled. The city keys match the existing shipping configuration.
- Embedded payload: `barangay-data.js` contains the same JSON payload as `data/metro-manila-barangays.json`.
- Coverage: **1,715 predefined options** across the 17 supported cities. Caloocan contains 193 records; Barangay 176 is represented by 176-A through 176-F. The PSA PSGC table lists 193 Caloocan barangays as of 31 July 2025. See https://psa.gov.ph/classification/psgc/barangays/1380100000.
- PHP helper tests: a sample listed Barangay in each city validates, manual text is accepted for a supported city, and a city outside shipping coverage is rejected.
- Network/import dependency: static source inspection confirms the checkout Barangay feature uses local files only; no workbook downloader, import step, `fetch`, or XHR remains.
- SQL repair source: the `order_items` variant-column repair remains present; it was not run against a live database here.

## Checks not performed

- The database repair SQL was not executed because this environment has no PDO driver or MySQL service.
- Live checkout, dashboard, payment, migration, concurrency, and other database-backed workflows were not tested end-to-end.
- Browser interaction/visual testing was not completed because headless Chromium failed to start reliably here.

## XAMPP verification steps

1. Back up `wbdv_db` before applying any database repair or migration.
2. Confirm `SHOW COLUMNS FROM order_items;` includes `variant_label`, `variant_id`, and `variant_attributes_json`. Follow the matching safe path in `README-XAMPP.md` if anything is missing.
3. Test checkout for each configured city with a listed Barangay and with “Other / Enter manually”. Confirm changing the city clears the previous selection and server validation rejects a city not covered by current shipping rates.
4. Run the regular database-backed checkout/dashboard regressions. No Barangay workbook download or import is required.
