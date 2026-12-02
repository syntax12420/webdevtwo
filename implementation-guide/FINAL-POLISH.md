> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

# Final authentication shop and checkout replacements

Open C:\xampp\htdocs\webdevtwo in VS Code. The six requested changes are applied to the project. This guide identifies each file and supplies complete source copies, without omitted sections, for reviewing or applying the same changes elsewhere.

The complete replacement archive is [final-polish-replacements.zip](final-polish-replacements.zip). Its files use project-relative paths. Configuration files, credentials, database content and test databases are excluded.

To replace a file manually, open the matching file under implementation-guide/replacements, select all, copy it, then open the destination below, select all and paste. Save each feature's files together so its JavaScript and PHP helpers exist before they are loaded.

## 1 Password visibility controls

| Complete source | Destination |
| --- | --- |
| [Password controls](replacements/password-ui.js) | password-ui.js |
| [Shared modal and asset loading](replacements/includes/site-ui.php) | includes/site-ui.php |
| [Shared UI behavior](replacements/site-ui.js) | site-ui.js |
| [Eye button and authentication styling](replacements/password-ui.css) | password-ui.css |
| [Login page](replacements/login.php) | login.php |
| [Registration page](replacements/signup.php) | signup.php |
| [Change Password page](replacements/change-password.php) | change-password.php |
| [Reset Password page](replacements/reset-password.php) | reset-password.php |

The shared password-ui.js enhances only account fields explicitly marked data-password-toggle. Each field gets its own type=button eye control, with aria-controls, a changing Show/Hide label and aria-pressed. The JavaScript preserves the input value and caret, and does not submit the form.

Both standalone and modal Login/Registration fields are covered. Change Password includes current, new and confirm fields. Fields are hidden again on modal close, form reset and page exit. Checkout card security fields are not included.

This is the markup pattern used by the complete replacements:

~~~html
<label for="password">Password</label>
<input id="password" name="password" type="password"
       autocomplete="current-password" data-password-toggle required>
~~~

Use a unique ID for each field. The shared helper adds the eye button; do not paste a second toggle handler or a duplicate password-ui.js script.

## 2 Forgot password link

Open includes/site-ui.php and login.php. The link is immediately above the Sign In submit button:

~~~html
<a class="auth-forgot-password" href="forgot-password.php">Forgot your password?</a>
<button class="auth-submit" type="submit">Sign In</button>
~~~

Copy [forgot-password.php](replacements/forgot-password.php) to the project root too. It is accessible while signed out and explains the existing staff-verified reset process using the store's published location. Staff issue the existing single-use, 30-minute reset link after verifying ownership. The page does not claim that an automatic reset email has been sent.

## 3 Twelve character registration policy

First copy [includes/password-policy.php](replacements/includes/password-policy.php) to includes/password-policy.php. Then replace signup.php, change-password.php, reset-password.php and includes/site-ui.php with their complete versions above.

The complete shared backend policy is:

~~~php
<?php
declare(strict_types=1);

/** New passwords only: existing passwords remain valid when signing in. */
function password_policy_error(mixed $password): ?string
{
    if (!is_string($password) || str_contains($password, "\0")
        || preg_match('//u', $password) !== 1) {
        return 'Enter a valid password.';
    }
    $characters = preg_match_all('/./us', $password);
    if ($characters === false || $characters < 12) {
        return 'Use at least 12 characters for your password.';
    }
    // PASSWORD_DEFAULT currently uses bcrypt, which accepts only 72 bytes.
    if (strlen($password) > 72) {
        return 'Password is too long. Try a shorter password.';
    }
    return null;
}
~~~

Signup checks this policy before inserting the customer. Change Password and token-based reset use the same policy. Both registration fields have minlength=12, and the shared JavaScript also checks the minimum and matching confirmation.

The minimum counts actual Unicode characters. The upper bound prevents silent bcrypt truncation; overly long values receive a validation error. Existing shorter passwords remain usable for Login, including explicitly created local test accounts. No existing password is changed automatically.

## 4 Shop search and category filters

| Complete source | Destination |
| --- | --- |
| [Shop markup and product metadata](replacements/shop.php) | shop.php |
| [Search and category logic](replacements/shop-filters.js) | shop-filters.js |
| [Catalog hydration and cart integration](replacements/script.js) | script.js |
| [Shop search and category styles](replacements/shopstyle.css) | shopstyle.css |

The labeled search bar and horizontal All, Mattresses and Pillows buttons appear above the product grid. Search updates on input and combines with the selected category. It searches names, descriptions and saved category text without a request for every keystroke.

The code filters existing product cards in place, preserving their cart and product-modal event handlers. It updates result counts, displays an empty state and offers Reset filters. Category buttons expose their selected state with aria-pressed.

The original seed marks every product Uncategorized, so the two named groups use the saved category first, then the existing name/slug as a fallback. Product records are not renamed or changed. Other categories remain visible under All.

The new shop-filters.js loads before script.js. The source replacements include versioned script and stylesheet URLs.

## 5 Checkout mobile number filter

Open and replace:

| Complete source | Destination |
| --- | --- |
| [Checkout mobile markup](replacements/checkout.php) | checkout.php |
| [All checkout character filters](replacements/checkout-validation.js) | checkout-validation.js |

The complete mobile input markup is:

~~~html
<label for="phone">Mobile Number</label>
<input id="phone" name="phone" type="tel" inputmode="numeric"
       autocomplete="tel" minlength="11" maxlength="11"
       pattern="09[0-9]{9}" placeholder="09XXXXXXXXX"
       title="Enter 11 digits starting with 09."
       aria-describedby="phone-hint phone-error" required>
<small id="phone-hint" class="field-hint">Enter 11 digits starting with 09.</small>
<small id="phone-error" class="checkout-field-error"
       aria-live="polite" hidden></small>
~~~

The phone rule added to the shared filter is:

~~~js
phone: {key: 'phone', allowed: /^[0-9]$/, maximum: 11, valid: value => /^09[0-9]{9}$/.test(value), message: 'Enter exactly 11 digits starting with 09.'},
~~~

Use the complete checkout-validation.js replacement, which includes typing, paste-before-maxlength, drag/drop and autofill filtering with caret preservation. Letters and symbols do not remain in the value, and no more than 11 digits are accepted. Validation and the existing PHP rule still require exactly 11 digits starting with 09.

## 6 Checkout success link spacing

Open checkout-app.js and replace it with its complete version. The exact success-rendering function is:

~~~js
  function showOrderConfirmation(message){
    $('checkout-success').innerHTML=`<p>${esc(message)} Order <strong>${esc(activeOrder.order_ref)}</strong>.</p><p>Order total: <strong>${esc(money(activeOrder.total))}</strong></p><p class="checkout-turnaround-policy">${esc(activeOrder.turnaround_text||'')}</p><nav class="checkout-confirmation-links" aria-label="Order actions"><a href="${esc(orderTrackUrl())}">Track your order</a><span class="checkout-link-separator" aria-hidden="true">|</span><a href="${esc(orderReceiptUrl())}" target="_blank" rel="noopener">View / Print Receipt</a></nav>`;
    $('checkout-success').style.display='block';$('checkout-form').style.display='none';$('online-payment-panel').style.display='none';$('place-order-btn').style.display='none';
  }
~~~

Open checkoutstyle.css and use the complete replacement, including these styles:

~~~css
#checkout-success {
  height:auto;
  min-width:0;
  padding:16px 18px;
  overflow:visible;
  white-space:normal;
  overflow-wrap:anywhere;
}
.checkout-confirmation-links {
  display:flex;
  flex-wrap:wrap;
  align-items:baseline;
  gap:4px 10px;
  max-width:100%;
  margin-top:10px;
}
.checkout-confirmation-links a {
  display:inline-flex;
  align-items:center;
  min-height:44px;
  max-width:100%;
  padding:8px 2px;
  font-weight:600;
  line-height:1.5;
  white-space:normal;
  overflow-wrap:anywhere;
  text-decoration:underline;
  text-underline-offset:3px;
}
.checkout-link-separator { align-self:center; padding:0 2px; }
.checkout-link-separator[hidden] { display:none; }
~~~

The success banner now displays Track your order | View / Print Receipt with an explicit separator, padded link targets and wrapping that does not clip text. checkout.php includes the same separator for the online-payment panel, and showPaymentPanel() unhides it with the two links.

## Load and verify

Save the files as UTF-8. Start Apache/MySQL in XAMPP and use http://localhost/webdevtwo/. MySQL configuration remains port 3307 and database wbdv_db. No database migration is required for these six changes.

Reload once with Ctrl+F5. The new assets and modified checkout/shop styles use file versions so subsequent source changes load the current file.

1. Open the login modal, then Registration. Toggle each eye independently. Check labels, keyboard access and that closing the modal hides visible passwords.
2. Open the standalone Login, Registration and Change Password pages and repeat the visibility check.
3. Confirm Forgot your password appears immediately above Sign In and opens recovery help.
4. Submit 11-character and 12-character registration passwords. Eleven must fail; twelve matching characters must succeed.
5. Search for a pillow/mattress, combine search with category selection, clear the search and reset filters. Confirm product details and the cart still work.
6. Type and paste letters, symbols and more than 11 digits into Mobile Number. Check that incomplete values or a number not starting with 09 still fail validation.
7. Place an order and inspect both success links at desktop and narrow mobile widths, then open tracking and the printable receipt.

Automated verification passed: 41 JavaScript behavior tests across password controls, shop filters, mobile filtering and success links; 18 PHP password-policy checks; 31 authentication/markup HTTP checks; and all 65 existing order/report HTTP checks. HTTP tests used a separate temporary database, with no changes to wbdv_db. PHP/JavaScript syntax and versioned asset delivery checks passed. A visual browser layout check remains a manual step.
