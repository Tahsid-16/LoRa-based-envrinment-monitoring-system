"""Tiny browser-like HTTP client for the tests: keeps cookies, does not follow redirects, can log in."""
import http.cookiejar
import json
import re
import urllib.error
import urllib.parse
import urllib.request


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Session:
    def __init__(self, base):
        self.base = base.rstrip("/")
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), _NoRedirect)

    def request(self, method, path, data=None, headers=None):
        url = path if path.startswith("http") else f"{self.base}/{path.lstrip('/')}"
        body = data if isinstance(data, (bytes, type(None))) else data.encode()
        req = urllib.request.Request(url, data=body, method=method, headers=headers or {})
        try:
            with self.opener.open(req, timeout=15) as r:
                return r.status, r.read().decode(errors="replace"), dict(r.headers)
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode(errors="replace"), dict(e.headers)

    def get(self, path):
        return self.request("GET", path)

    def post_form(self, path, fields):
        return self.request("POST", path, urllib.parse.urlencode(fields),
                            {"Content-Type": "application/x-www-form-urlencoded"})

    def post_json(self, path, obj, csrf=None):
        h = {"Content-Type": "application/json"}
        if csrf:
            h["X-CSRF-Token"] = csrf
        return self.request("POST", path, json.dumps(obj), h)

    def csrf(self, page="login.php"):
        """CSRF token from a page (hidden form field or <meta name=csrf-token>)."""
        _, html, _ = self.get(page)
        m = re.search(r'name="csrf" value="([0-9a-f]+)"', html) or re.search(r'name="csrf-token" content="([0-9a-f]+)"', html)
        return m.group(1) if m else ""

    def login(self, username, password, next_page=None):
        """Returns (status, location header, body)."""
        fields = {"csrf": self.csrf("login.php"), "username": username, "password": password}
        if next_page:
            fields["next"] = next_page
        s, body, h = self.post_form("login.php", fields)
        return s, h.get("Location", ""), body

    def logout(self):
        return self.post_form("logout.php", {"csrf": self.csrf("account.php")})
