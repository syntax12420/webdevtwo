"""Authentication/markup smoke tests for the isolated fixture server."""
import html
import http.cookiejar
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8089"
checks = 0


def check(value, label):
    global checks
    if not value:
        raise AssertionError(label)
    checks += 1


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def request(self, path, form=None):
        data = urllib.parse.urlencode(form).encode() if form is not None else None
        try:
            response = self.opener.open(BASE + path, data=data, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        return response.code, response.read().decode("utf-8"), response.geturl()

    def csrf(self, path):
        status, page, _ = self.request(path)
        check(status == 200, "CSRF source loads " + path)
        token = re.search(r'name="csrf-token" content="([^"]+)"', page)
        if not token:
            token = re.search(r'name="_csrf" value="([^"]+)"', page)
        check(bool(token), "CSRF token exists")
        return html.unescape(token.group(1)), page


visitor = Client()
status, page, _ = visitor.request("/login.php")
check(status == 200, "Login loads")
check('href="forgot-password.php"' in page, "Login recovery link works with a real route")
check("password-ui.js?v=" in page, "Shared password enhancer is versioned")
check(re.search(r'id="password"[^>]*data-password-toggle|data-password-toggle[^>]*id="password"', page),
      "Standalone login opts into visibility toggle")
check(re.search(r'forgot-password\.php[^<]*</a>[\s\S]*?<button[^>]+type="submit"[^>]*>Sign In', page),
      "Recovery link appears before Sign In")
status, help_page, _ = visitor.request("/forgot-password.php")
check(status == 200 and "834 Paliwas" in help_page, "Recovery help is accessible while signed out")

token, signup = visitor.csrf("/signup.php")
for field in ("password", "confirm_password"):
    tag = re.search(r'<input[^>]*id="' + field + r'"[^>]*>', signup)
    check(tag and 'minlength="12"' in tag.group(0), "Signup native minimum " + field)
    check(tag and "data-password-toggle" in tag.group(0), "Signup visibility toggle " + field)
base_form = {
    "_csrf": token, "full_name": "Polish Fixture", "email": "polish-fixture@example.test",
}
for short in ("Abcd1234!!!", "\U0001f512" * 6):
    status, page, url = visitor.request("/signup.php", {
        **base_form, "password": short, "confirm_password": short,
    })
    check(status in (200, 422) and "/signup.php" in url
          and re.search(r'class="form-alert"', page) and "12" in page,
          "Server rejects fewer than 12 actual password characters")

password = "Abcd1234!!!!"
status, page, url = visitor.request("/signup.php", {
    **base_form, "password": password, "confirm_password": password,
})
check(status == 200 and "/account.php" in url, "12-character signup succeeds and signs in")
token, page = visitor.csrf("/change-password.php")
for field in ("current_password", "new_password", "confirm_password"):
    tag = re.search(r'<input[^>]*id="' + field + r'"[^>]*>', page)
    check(tag and "data-password-toggle" in tag.group(0), "Change password visibility " + field)
status, page, _ = visitor.request("/change-password.php", {
    "_csrf": token, "current_password": password,
    "new_password": "Abcd1234!!!", "confirm_password": "Abcd1234!!!",
})
check(status in (200, 422) and "12" in page and 'class="form-alert"' in page,
      "Change password rejects 11-character replacement")
new_password = "Wxyz9876!!!!"
status, page, _ = visitor.request("/change-password.php", {
    "_csrf": token, "current_password": password,
    "new_password": new_password, "confirm_password": new_password,
})
check(status == 200 and "Your password has been updated" in page, "12-character password change succeeds")
another = Client()
token, _ = another.csrf("/login.php")
status, _, url = another.request("/login.php", {
    "_csrf": token, "email": base_form["email"], "password": new_password, "next": "account.php",
})
check(status == 200 and "/account.php" in url, "Changed password verifies through login")

status, checkout, _ = Client().request("/checkout.php")
phone = re.search(r'<input[^>]*id="phone"[^>]*>', checkout)
check(status == 200 and phone and 'maxlength="11"' in phone.group(0)
      and 'minlength="11"' in phone.group(0) and 'inputmode="numeric"' in phone.group(0),
      "Mobile has numeric keyboard and exact 11-digit native constraints")
check('id="phone-error"' in checkout and 'aria-describedby="phone-hint phone-error"' in checkout,
      "Mobile validation has accessible feedback")
check('id="payment-links-separator"' in checkout and "Track your order" in checkout,
      "Payment panel contains separated complete action labels")

status, shop, _ = Client().request("/shop.php")
check(status == 200 and 'type="search"' in shop, "Shop has search input")
check("Mattresses" in shop and "Pillows" in shop, "Shop category controls exist")
check("shop-filters.js?v=" in shop, "Shop filtering script is versioned")
print(f"{checks} final authentication and markup HTTP checks passed.")
