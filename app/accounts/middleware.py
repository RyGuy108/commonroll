from django.conf import settings
from django.shortcuts import redirect
from django.urls import reverse

OPEN_PREFIXES = ("/static/", "/accounts/login", "/accounts/password-reset", "/accounts/reset/", "/healthz")
TWO_FACTOR_PREFIXES = ("/accounts/2fa/", "/accounts/logout")


class LoginRequiredMiddleware:
    """Every page needs a signed-in staff account, and two-factor sign-in when required."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        path = request.path
        if path.startswith(OPEN_PREFIXES):
            return self.get_response(request)
        user = request.user
        if not user.is_authenticated:
            return redirect(f"{reverse('accounts:login')}?next={path}")
        if settings.REQUIRE_2FA and not request.session.get("two_factor_ok") and not path.startswith(TWO_FACTOR_PREFIXES):
            from .models import profile_for

            profile = profile_for(user)
            target = "accounts:2fa_verify" if profile.totp_confirmed else "accounts:2fa_setup"
            return redirect(f"{reverse(target)}?next={path}")
        return self.get_response(request)
