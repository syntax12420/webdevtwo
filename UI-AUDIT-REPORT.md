# Code and UI review — 21 October 2026

Reviewed the running local XAMPP site, the shared UI layers, storefront/cart/checkout JavaScript, and catalog editing templates. The changes retain the existing logo, product imagery, content, and server-side authorization.

## Issues corrected

| Issue | Result |
| --- | --- |
| Removed or disabled variants silently used the base product's price | Unavailable lines retain their identity, show a clear explanation, and block checkout until corrected. Unknown prices and totals are not invented. |
| Deleted account variants could have a null ID while retaining their cart key | A valid numeric variant key preserves the exact line for display and removal. |
| Rapid account-cart clicks reused an old quantity | Mutations run sequentially against the previous confirmed quantity. |
| Opening product details before catalog loading completed used obsolete options | Buying waits for catalog availability; an open panel updates when loading finishes. |
| Add-to-cart errors appeared behind product details | Errors appear inside the active product panel. |
| Late review requests overwrote another product's reviews | Only the current product/request may update the panel. |
| Failed admin catalog edits discarded entries and collapsed their editor | Permitted scalar values and checkbox states are restored to the matching editor. Drafts are user/target bound, consumed once, and cleared on a new valid catalog submission. Files and unrelated fields are excluded. |
| Nonstandard CSRF status 419 became HTTP 500 under Apache | Invalid/missing tokens now return standard HTTP 403 with clear refresh instructions. Unrelated permission errors retain their own handling. |
| Closed cart controls remained keyboard reachable | Closed drawers are hidden from focus and interaction. |
| Checkout keyboard outlines were suppressed; some prices used pale pink text | Visible focus rings and darker price/total colors improve clarity. |

## Visual refinements

- Shared system typography, more consistent heading weights, and improved line spacing.
- A quieter homepage hero with a semantic H1, softer surfaces, and preserved brand accents.
- Clearer primary/secondary actions, more consistent corners and borders, and softer shadows.
- Subtle card/image hover effects for precise pointers; short panel/menu entrance effects.
- Shared motion tokens and reduced-motion overrides, including transition delays.
- Consistent admin disclosure indicators, retry feedback, and keyboard focus treatment.
- Flexible checkout fields at intermediate widths and consistent inherited typography across public pages.

The theme and motion tokens remain in `homestyle.css`; shared component refinements are in `site-ui.css`. Catalog-specific layout stays in `admin-catalog.css`.

## Verification

- All 34 PHP files and all 5 standalone JavaScript files passed syntax checks.
- Seven changed CSS files passed a block/string/comment structural check; actual styles were also inspected in Chrome.
- 20 isolated storefront regressions passed, including stale IDs, malformed storage, pricing, stock corrections, rapid clicks, catalog failures, and delayed reviews.
- 13 rendered admin profiles passed: six permission profiles and seven failure/retry profiles. Session-only checks covered user/target isolation and draft cleanup.
- Seven HTTP checks covered CSRF rejection and unauthenticated requests without changing application records.
- Public pages were inspected at 390px and 1440px. Product/cart/checkout layouts were additionally checked at 320px, 768px, 864px, and 1024px, including keyboard focus and reduced motion.

The current local catalog has no variant records. Variant and admin failure scenarios used isolated fixtures built from the current source. Authenticated database saves, completed orders, and real receipt uploads were not submitted. No product/order records or database schema were changed during this review.

## Recommended next improvements

1. Optimize `images/baby-image.png` (approximately 4.1 MiB) and the About image (approximately 1.2 MiB). Responsive image sizes and modern formats would reduce downloads while preserving the originals.
2. Continue consolidating superseded navigation/reset declarations from legacy page styles into shared components. Keep future color, spacing, type, and motion changes tied to the shared tokens.
3. Complete a customer/staff workflow pass with configured variant records, covering saved account carts and failed/successful catalog saves. The current checks establish UI behavior and request handling without a live authenticated save cycle.
