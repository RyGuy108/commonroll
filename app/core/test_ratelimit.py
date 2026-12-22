from django.core.cache import cache
from django.test import TestCase, override_settings
from django.urls import reverse

from api.models import ApiToken

from .ratelimit import client_ip
from .testing import make_user


@override_settings(RATE_LIMITS_ON=True)
class RateLimitTests(TestCase):
    def setUp(self):
        cache.clear()
        self.addCleanup(cache.clear)
        make_user("dana")

    def test_sign_in_guessing_is_slowed(self):
        url = reverse("accounts:login")
        for _ in range(10):
            self.assertEqual(self.client.post(url, {"username": "dana", "password": "wrong"}).status_code, 200)
        r = self.client.post(url, {"username": "dana", "password": "wrong"})
        self.assertEqual(r.status_code, 429)
        self.assertGreater(int(r["Retry-After"]), 0)
        self.assertContains(r, "Too many attempts", status_code=429)
        # The right password doesn't get through either until the wait is over, and looking at the page is never limited.
        self.assertEqual(self.client.post(url, {"username": "dana", "password": "a-long-test-password"}).status_code, 429)
        self.assertEqual(self.client.get(url).status_code, 200)
        # Someone at another address is not held up.
        r = self.client.post(url, {"username": "dana", "password": "a-long-test-password"}, REMOTE_ADDR="203.0.113.9")
        self.assertEqual(r.status_code, 302)

    def test_api_answers_in_json(self):
        _, key = ApiToken.issue("Site", [])
        with self.settings(RATE_LIMITS_ON=True):
            from . import ratelimit

            rules = [("", "/api/", 3, 60)]
            original, ratelimit.RULES = ratelimit.RULES, rules
            self.addCleanup(setattr, ratelimit, "RULES", original)
            for _ in range(3):
                self.assertEqual(self.client.get("/api/v1/people/", headers={"Authorization": f"Bearer {key}"}).status_code, 200)
            r = self.client.get("/api/v1/people/", headers={"Authorization": f"Bearer {key}"})
            self.assertEqual((r.status_code, r["Content-Type"]), (429, "application/json"))
            self.assertIn("Too many attempts", r.json()["error"])

    def test_stripe_webhook_and_ordinary_pages_are_never_limited(self):
        for _ in range(40):
            self.assertIn(self.client.post("/give/stripe/", data="{}", content_type="application/json").status_code, (400, 404))
            self.assertEqual(self.client.get("/healthz").status_code, 200)

    def test_address_behind_a_proxy(self):
        from django.test import RequestFactory

        request = RequestFactory().get("/", REMOTE_ADDR="10.0.0.1", HTTP_X_FORWARDED_FOR="6.6.6.6, 198.51.100.7")
        self.assertEqual(client_ip(request), "10.0.0.1")
        with self.settings(BEHIND_PROXY=True):
            self.assertEqual(client_ip(request), "198.51.100.7")  # the entry the proxy added, not the one the caller typed


class RateLimitOffTests(TestCase):
    def test_off_in_tests_and_by_setting(self):
        make_user("dana")
        for _ in range(15):
            self.assertEqual(self.client.post(reverse("accounts:login"), {"username": "dana", "password": "wrong"}).status_code, 200)
