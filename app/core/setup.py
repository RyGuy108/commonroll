"""First-run setup: the organization's details, its words and lists, starter
funds and the first admin account. Open only while no staff account exists."""
import json
import os

from django import forms
from django.contrib.auth import login
from django.contrib.auth.models import Group, User
from django.contrib.auth.password_validation import validate_password
from django.db import transaction
from django.http import Http404
from django.shortcuts import redirect, render
from django.utils.crypto import constant_time_compare

from accounts.roles import ADMIN

from . import choices
from .models import TempleSettings
from .presets import CURRENCIES, FUNDS, ORG_TYPES

MONTHS = [(i, m) for i, m in enumerate(
    ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October",
     "November", "December"], start=1)]


def setup_open():
    return not User.objects.exists()


class SetupForm(forms.Form):
    setup_code = forms.CharField(
        label="Setup code", required=False, widget=forms.PasswordInput(attrs={"autocomplete": "off"}),
        help_text="The CRM_SETUP_CODE set on the server.",
    )
    name = forms.CharField(label="Name of your organization", max_length=120)
    org_type = forms.ChoiceField(label="Type of organization", choices=ORG_TYPES, initial="other",
                                 help_text="Sets the starting words and lists. You can change any of them later.")
    currency = forms.ChoiceField(choices=[(c, f"{c} {s}".strip()) for c, s in CURRENCIES], initial="USD")
    fiscal_year_start_month = forms.TypedChoiceField(
        label="Fiscal year starts in", choices=MONTHS, coerce=int, initial=1,
        help_text="Finance reports group gifts by this year. Year-end statements always use calendar years.",
    )
    funds = forms.CharField(
        label="Funds", required=False, widget=forms.Textarea(attrs={"rows": 5}),
        help_text="One per line. Gifts are split across these. Leave empty for the usual ones for your type.",
    )
    first_name = forms.CharField(max_length=150)
    last_name = forms.CharField(max_length=150, required=False)
    email = forms.EmailField()
    username = forms.RegexField(
        regex=r"^[\w.@+-]+$", max_length=150, help_text="Letters, digits and @ . + - _ only.",
        error_messages={"invalid": "Use only letters, digits and @ . + - _."},
    )
    password = forms.CharField(widget=forms.PasswordInput(attrs={"autocomplete": "new-password"}))
    password2 = forms.CharField(label="Password again", widget=forms.PasswordInput(attrs={"autocomplete": "new-password"}))

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.code = os.environ.get("CRM_SETUP_CODE", "")
        if self.code:
            self.fields["setup_code"].required = True
        else:
            del self.fields["setup_code"]

    def clean_setup_code(self):
        value = self.cleaned_data.get("setup_code") or ""
        if not constant_time_compare(value, self.code):
            raise forms.ValidationError("That isn't the setup code.")
        return value

    def clean_email(self):
        return self.cleaned_data["email"].strip().lower()

    def clean_funds(self):
        names, seen = [], set()
        for line in (self.cleaned_data.get("funds") or "").splitlines():
            name = line.strip()[:80]
            if name and name.lower() not in seen:
                seen.add(name.lower())
                names.append(name)
        return names

    def clean(self):
        cd = super().clean()
        if cd.get("password") and cd.get("password2") and cd["password"] != cd["password2"]:
            self.add_error("password2", "The two passwords don't match.")
        elif cd.get("password"):
            probe = User(username=cd.get("username") or "", email=cd.get("email") or "",
                         first_name=cd.get("first_name") or "", last_name=cd.get("last_name") or "")
            try:
                validate_password(cd["password"], probe)
            except forms.ValidationError as e:
                self.add_error("password", e)
        return cd


@transaction.atomic
def apply_setup(cd):
    from finance.models import Fund

    org = TempleSettings.load()
    org.name = cd["name"].strip()
    org.org_type = cd["org_type"]
    org.currency = cd["currency"]
    org.fiscal_year_start_month = cd["fiscal_year_start_month"]
    org.apply_preset_terms()
    org.save()
    choices.install_preset(org.org_type, replace=True)
    for order, name in enumerate(cd["funds"] or FUNDS.get(org.org_type, FUNDS["other"])):
        Fund.objects.get_or_create(name=name, defaults={"order": order})
    user = User.objects.create_user(
        username=cd["username"], email=cd["email"], password=cd["password"],
        first_name=cd["first_name"], last_name=cd.get("last_name") or "", is_staff=True, is_superuser=True,
    )
    user.groups.add(Group.objects.get_or_create(name=ADMIN)[0])
    return user


def setup(request):
    if not setup_open():
        raise Http404
    form = SetupForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        with transaction.atomic():
            if not setup_open():  # someone finished setup a moment ago
                raise Http404
            user = apply_setup(form.cleaned_data)
        login(request, user, backend="django.contrib.auth.backends.ModelBackend")
        return redirect("core:today")
    return render(request, "core/setup.html", {"form": form, "funds_by_type": json.dumps(FUNDS)})
