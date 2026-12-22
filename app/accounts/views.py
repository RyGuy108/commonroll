from django import forms
from django.conf import settings
from django.contrib import messages
from django.contrib.auth import views as auth_views
from django.shortcuts import redirect, render
from django.urls import reverse_lazy
from django.utils.http import url_has_allowed_host_and_scheme
from django.views.decorators.http import require_POST

from core.audit import record
from core.models import OrgSettings

from . import totp
from .models import profile_for


def _next(request, default="core:today"):
    target = request.POST.get("next") or request.GET.get("next")
    if target and url_has_allowed_host_and_scheme(target, {request.get_host()}, request.is_secure()):
        return target
    return reverse_lazy(default)


class LoginView(auth_views.LoginView):
    template_name = "accounts/login.html"
    redirect_authenticated_user = True

    def form_valid(self, form):
        response = super().form_valid(form)
        self.request.session["two_factor_ok"] = False
        self.request.session["password_ok"] = not profile_for(form.get_user()).must_change_password
        record("event", form.get_user(), summary=f"{form.get_user()} signed in", actor=form.get_user())
        return response


class CodeForm(forms.Form):
    code = forms.CharField(
        label="Code from your authenticator app, or a recovery code",
        max_length=20,
        widget=forms.TextInput(attrs={"autocomplete": "one-time-code", "inputmode": "numeric", "autofocus": True}),
    )


def two_factor_verify(request):
    profile = profile_for(request.user)
    if not profile.totp_confirmed:
        return redirect("accounts:2fa_setup")
    form = CodeForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        code = form.cleaned_data["code"]
        step = totp.verify(profile.totp_secret, code)
        ok = step is not None and step > profile.totp_last_step
        if ok:
            profile.totp_last_step = step
            profile.save(update_fields=["totp_last_step"])
        elif "-" in code and profile.use_recovery_code(code):
            ok = True
            messages.warning(request, f"Recovery code used. {len(profile.recovery_hashes)} left.")
        if ok:
            request.session["two_factor_ok"] = True
            request.session.cycle_key()
            return redirect(_next(request))
        form.add_error("code", "That code didn't match. Check the time on your phone and try again.")
    return render(request, "accounts/2fa_verify.html", {"form": form, "next": request.GET.get("next", "")})


def two_factor_setup(request):
    profile = profile_for(request.user)
    if profile.totp_confirmed and request.session.get("two_factor_ok") is not True:
        return redirect("accounts:2fa_verify")
    if not profile.totp_secret:
        profile.totp_secret = totp.new_secret()
        profile.save(update_fields=["totp_secret"])
    form = CodeForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        step = totp.verify(profile.totp_secret, form.cleaned_data["code"])
        if step is not None:
            profile.totp_confirmed = True
            profile.totp_last_step = step
            profile.save(update_fields=["totp_confirmed", "totp_last_step"])
            codes = profile.new_recovery_codes()
            request.session["two_factor_ok"] = True
            record("event", request.user, summary=f"{request.user} turned on two-factor sign-in")
            return render(request, "accounts/recovery_codes.html", {"codes": codes, "next": _next(request)})
        form.add_error("code", "That code didn't match. Try the newest code in the app.")
    secret = profile.totp_secret
    return render(
        request,
        "accounts/2fa_setup.html",
        {
            "form": form,
            "secret_groups": " ".join(secret[i : i + 4] for i in range(0, len(secret), 4)),
            "uri": totp.provisioning_uri(secret, request.user.get_username(), issuer=OrgSettings.load().name or "CRM"),
            "next": request.GET.get("next", ""),
            "required": settings.REQUIRE_2FA,
        },
    )


@require_POST
def new_recovery_codes(request):
    profile = profile_for(request.user)
    codes = profile.new_recovery_codes()
    record("event", request.user, summary=f"{request.user} made new recovery codes")
    return render(request, "accounts/recovery_codes.html", {"codes": codes, "next": reverse_lazy("accounts:me")})


def me(request):
    return render(request, "accounts/me.html", {"profile": profile_for(request.user)})


class PasswordChangeView(auth_views.PasswordChangeView):
    template_name = "accounts/password_change.html"
    success_url = reverse_lazy("accounts:me")

    def get_context_data(self, **kwargs):
        context = super().get_context_data(**kwargs)
        context["must_change"] = profile_for(self.request.user).must_change_password
        return context

    def form_valid(self, form):
        messages.success(self.request, "Password changed.")
        profile = profile_for(self.request.user)
        profile.must_change_password = False
        profile.save(update_fields=["must_change_password"])
        response = super().form_valid(form)
        self.request.session["password_ok"] = True
        return response
