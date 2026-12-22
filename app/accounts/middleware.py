from django.conf import settings
from django.shortcuts import redirect, render
from django.urls import reverse

from .roles import user_roles

OPEN_PREFIXES = ("/static/", "/setup/", "/accounts/login", "/accounts/password-reset", "/accounts/reset/", "/healthz", "/logo", "/give/", "/api/")
TWO_FACTOR_PREFIXES = ("/accounts/2fa/", "/accounts/logout")
PASSWORD_PREFIXES = ("/accounts/password/", "/accounts/logout", "/accounts/2fa/")


NO_ROLE_PREFIXES = ("/accounts/", "/static/")


class LoginRequiredMiddleware:
    """Every page needs a signed-in staff account, and two-factor sign-in when required.

    After both, an account given a temporary password goes to the password
    change page until they choose their own.
    """

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        path = request.path
        if path.startswith(OPEN_PREFIXES):
            return self.get_response(request)
        user = request.user
        if not user.is_authenticated:
            from core.setup import setup_open

            if setup_open():
                return redirect("core:setup")
            return redirect(f"{reverse('accounts:login')}?next={path}")
        if settings.REQUIRE_2FA and not request.session.get("two_factor_ok") and not path.startswith(TWO_FACTOR_PREFIXES):
            from .models import profile_for

            profile = profile_for(user)
            target = "accounts:2fa_verify" if profile.totp_confirmed else "accounts:2fa_setup"
            return redirect(f"{reverse(target)}?next={path}")
        if not path.startswith(PASSWORD_PREFIXES) and not request.session.get("password_ok"):
            # Checked once per session; signing in starts a new session.
            from .models import StaffProfile

            if StaffProfile.objects.filter(user_id=user.pk, must_change_password=True).exists():
                return redirect("accounts:password_change")
            request.session["password_ok"] = True
        if not path.startswith(NO_ROLE_PREFIXES) and not user_roles(user):
            # Signed in, but no admin has given this account a role yet.
            return render(request, "accounts/no_role.html", status=403)
        return self.get_response(request)
