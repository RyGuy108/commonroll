"""Admin > API tokens: make a token (its key is shown once) and revoke it."""
from django import forms
from django.contrib import messages
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.http import require_POST

from accounts.roles import ROLES, require, role_help

from .models import ApiToken


class TokenForm(forms.Form):
    name = forms.CharField(max_length=80, help_text="What will use it, e.g. Website sign-up form.")
    roles = forms.MultipleChoiceField(widget=forms.CheckboxSelectMultiple,
                                      help_text="Give it the least it needs. With no role it can only read people, groups and events.",
                                      required=False)

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        text = role_help()
        self.fields["roles"].choices = [(r, f"{r}: {text[r]}") for r in ROLES]


@require("admin")
def tokens(request):
    form = TokenForm(request.POST or None)
    key = None
    if request.method == "POST" and form.is_valid():
        token, key = ApiToken.issue(form.cleaned_data["name"], form.cleaned_data["roles"], request.user)
        form = TokenForm()
        messages.success(request, f"Made the token {token.name}. Copy its key now: it isn't shown again.")
    return render(request, "api/tokens.html", {
        "title": "API tokens", "form": form, "key": key, "tokens": ApiToken.objects.select_related("created_by"),
        "api_url": request.build_absolute_uri("/api/v1/"),
    })


@require("admin")
@require_POST
def revoke(request, pk):
    token = get_object_or_404(ApiToken, pk=pk)
    if not token.revoked_at:
        token.revoked_at = timezone.now()
        token.save(update_fields=["revoked_at"])
        messages.success(request, f"Revoked {token.name}. It stops working now.")
    return redirect("api_admin:tokens")
