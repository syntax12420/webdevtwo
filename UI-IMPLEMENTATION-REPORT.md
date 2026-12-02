# WBDV v1.5 — UI consistency update

For the latest code review, visual refinements, browser checks, and remaining recommendations, see [UI-AUDIT-REPORT.md](UI-AUDIT-REPORT.md). The verification notes below describe the earlier implementation environment.

## Scope
This update applies the website-wide blue-and-pink visual system and shared authentication/sign-out dialogs to the existing PHP/XAMPP source. It is a presentation-layer change. No database schema, migration, API handler, order/payment logic, inventory workflow, role permissions, CSRF/rate-limit implementation, or Barangay dataset behavior was intentionally changed.

## Implemented
- Added `homestyle.css` as the canonical brand token sheet and scoped homepage layout; `index.php` now loads it instead of `mainstyle.css`.
- Fixed homepage document scrolling by removing the global `overflow:hidden` behavior from the stylesheet loaded by the homepage. Homepage rules are scoped with `.home-page` so they do not leak into other templates.
- Kept `mainstyle.css` as a compatibility entry point importing `homestyle.css` for any existing external reference.
- Removed repeated per-file `:root` theme blocks from `common.css`, `shopstyle.css`, `pagesstyle.css`, `loginstyle.css`, `checkoutstyle.css`, and the slate-blue palette root from `app.css`. The canonical palette and app aliases now live in `homestyle.css`.
- Replaced the competing muted slate-blue admin-sidebar active treatment with the existing navy/pink brand language; the shared palette now maps legacy app button tokens to the original turquoise/nave palette.
- Added `site-ui.css` shared button, form, navigation, panel, table-adjacent, status, responsive, and modal styles.
- Added dedicated styling for `.account-order-item`, `.order-shipment-details`, `.analytics-grid`, `.admin-product-thumb`, `.category-row`, and `.variant-form`.
- Added reusable native `<dialog>` markup through `includes/site-ui.php`: guest pages receive Sign In/Register views; authenticated pages receive a Sign Out confirmation dialog.
- Added `site-ui.js` to switch views without discarding form state, intercept ordinary same-origin login/signup/logout links, manage dialog focus and close behavior, and progressively submit modal auth forms via `fetch` to the existing `login.php` / `signup.php` handlers. The original PHP validation, CSRF, rate limits, session regeneration, database checks, audit events, and redirect policy remain authoritative. Failed requests display safe text inside the modal. Passwords are not written to persistent browser storage.
- Sign Out confirmation posts to the existing CSRF-protected `logout.php`. GET confirmation fallback remains unchanged. Direct `login.php` and `signup.php` pages and standard HTML form submissions remain available when JavaScript is disabled.
- Applied shared stylesheets consistently to page templates that contain an HTML head while preserving the existing page-specific CSS and all existing markup hooks.

## Files modified
`index.php`, `common.css`, `shopstyle.css`, `pagesstyle.css`, `loginstyle.css`, `checkoutstyle.css`, `app.css`, `mainstyle.css`, `admin.php`, and `includes/site-footer.php`.

## New files
`homestyle.css`, `site-ui.css`, `site-ui.js`, and `includes/site-ui.php`.

## Notes / limits
- A later follow-up added hardcoded Metro Manila Barangay options to `data/metro-manila-barangays.json` and `barangay-data.js`. No import step or runtime download is required; see `DATABASE-AND-BARANGAY-REPAIR-REPORT.md`.
- Database-backed login/registration, session changes, permission checks, and all operational flows require local MySQL/XAMPP testing. Browser modal behavior and responsive screenshots require an actual browser run. Static checks do not substitute for those tests.


## Verification performed for this UI update

| Check | Result | Details |
|---|---|---|
| PHP syntax | **Passed** | All 34 PHP files passed `php -l`. |
| JavaScript syntax | **Passed** | All 5 JavaScript files passed `node --check`, including the shared modal script. |
| CSS parse | **Passed** | All 9 CSS files parsed successfully with PostCSS. This checks CSS syntax, not actual browser rendering. |
| Stylesheet reference audit | **Passed** | Every root PHP page template with a `<head>` now references both `homestyle.css` and `site-ui.css`. `index.php` loads `homestyle.css` instead of `mainstyle.css`. |
| Theme-token audit | **Passed** | `homestyle.css` is the only stylesheet with a root `:root` token definition; the legacy slate-blue primary palette values have been removed. |
| Missing-component styling audit | **Passed for reviewed classes** | Dedicated rules now exist for the six explicitly named account/admin components plus the additional missing order-detail, refund-detail, receipt, summary, variant-picker, and inline-routing classes discovered in source review. |
| Local HTTP smoke tests | **Passed for response/error checks** | 17 page endpoints tested. Public pages returned HTTP 200; account/admin/change-password/order-link/waybill protected routes returned HTTP 302 when unauthenticated. No PHP warning, notice, parse error, or fatal error text appeared in the responses. |
| Static asset HTTP checks | **Passed** | `homestyle.css`, `site-ui.css`, and `site-ui.js` each returned HTTP 200 from the local PHP built-in server. |
| Modal markup audit | **Passed at source/HTML level** | Guest-rendered pages contain the native authentication dialog, both forms and CSRF hidden fields; sampled responses had no duplicate IDs. This does not prove live keyboard/focus behavior. |
| Authentication POST fallback | **Limited** | A valid-CSRF POST returned the intended “Sign-in is temporarily unavailable” message with no PHP warning because this runtime has no PDO drivers. Successful login, registration and redirects cannot be database-tested here. |
| Visual browser tests | **Not verified** | Headless Chromium was available but repeatedly hung during startup and produced no screenshot within the timeout. Viewport layout, modal interaction and actual rendered styling must be checked in a working browser. |
| MySQL/role/permission regressions | **Not run end-to-end** | `PDO::getAvailableDrivers()` is empty, so database-backed flows could not be exercised. No database schema or application business-logic handlers were changed for this UI pass. |

## Remaining verification before acceptance

Install/enable `pdo_mysql`, run the project against a backed-up test database in XAMPP, and verify login/register success/failure, rate limiting, session regeneration, the role-specific redirect outcomes, and logout/cancel behavior. Then use a real browser at 360–390 px, 430 px, 768 px, 1024 px, and 1440 px to inspect scrolling, overflow, all headers, account menus, native dialog focus/keyboard behavior, form errors, and admin layouts. The later static Barangay update supersedes the earlier dataset limitation: the current package includes local options plus an “Other / Enter manually” fallback. Browser and database workflow tests still require a working XAMPP environment.
