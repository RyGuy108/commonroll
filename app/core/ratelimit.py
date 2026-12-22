"""Slows down guessing: sign-in, codes, the setup page, the public giving page and the API.

Counts are kept per address in the cache for a fixed window. The default
cache lives inside each server process, so with several workers the real
ceiling is the limit times the number of workers; that still stops a
script from trying thousands of passwords. Turn it off with
CRM_RATE_LIMITS=0 if a proxy in front already does this.
"""
import time

from django.conf import settings
from django.core.cache import cache
from django.http import HttpResponse, JsonResponse

# (method or "", path prefix, attempts, seconds). The first rule that matches is used.
RULES = [
    ("", "/give/stripe/", 0, 0),                       # Stripe's own calls are signed; never slowed
    ("POST", "/accounts/login/", 10, 300),
    ("POST", "/accounts/2fa/", 10, 300),
    ("POST", "/accounts/password-reset/", 5, 900),
    ("POST", "/setup/", 10, 300),
    ("POST", "/give/", 20, 300),
    ("", "/api/", 300, 60),
]


def client_ip(request):
    if getattr(settings, "BEHIND_PROXY", False):
        # The proxy in front adds the caller's address last; earlier entries are whatever the caller sent.
        forwarded = [p.strip() for p in request.META.get("HTTP_X_FORWARDED_FOR", "").split(",") if p.strip()]
        if forwarded:
            return forwarded[-1]
    return request.META.get("REMOTE_ADDR", "")


def over_limit(key, attempts, seconds):
    """Count one attempt. Returns the seconds to wait if this one is over the limit, else 0."""
    window = int(time.time() // seconds)
    name = f"rl:{key}:{window}"
    cache.add(name, 0, seconds)
    try:
        count = cache.incr(name)
    except ValueError:  # the entry expired between the two calls
        cache.set(name, 1, seconds)
        count = 1
    return 0 if count <= attempts else max(1, int((window + 1) * seconds - time.time()))


class RateLimitMiddleware:
    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        if getattr(settings, "RATE_LIMITS_ON", True):
            for method, prefix, attempts, seconds in RULES:
                if request.path.startswith(prefix) and method in ("", request.method):
                    wait = over_limit(f"{prefix}:{client_ip(request)}", attempts, seconds) if attempts else 0
                    if wait:
                        return self.too_many(request, wait)
                    break
        return self.get_response(request)

    @staticmethod
    def too_many(request, wait):
        minutes = max(1, round(wait / 60))
        text = f"Too many attempts. Try again in about {minutes} minute{'s' if minutes != 1 else ''}."
        response = (JsonResponse({"error": text}, status=429) if request.path.startswith("/api/")
                    else HttpResponse(text, status=429, content_type="text/plain; charset=utf-8"))
        response["Retry-After"] = str(wait)
        return response
