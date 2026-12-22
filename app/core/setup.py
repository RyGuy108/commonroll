"""First-run setup: the organization's details, its words and lists, starter
funds and the first admin account. Open only while no staff account exists.

The page asks for a setup code so the first person to find a new server
can't claim it. The code is CRM_SETUP_CODE if the server sets one; otherwise
one is made up and written to the server log. A laptop running with
CRM_DEBUG=1 needs no code.
"""
import json
import logging
import os
import secrets

from django import forms
from django.conf import settings
from django.contrib.auth import login
from django.contrib.auth.models import Group, User
from django.contrib.auth.password_validation import validate_password
from django.db import transaction
from django.http import Http404
from django.shortcuts import redirect, render
from django.utils.crypto import constant_time_compare

from accounts.roles import ADMIN

from . import audit, choices, sections
from .countries import profile
from .models import OrgSettings, default_time_zone, time_zone_choices
from .presets import COUNTRIES, COUNTRY_CURRENCY, CURRENCIES, FUNDS, ORG_TYPES

log = logging.getLogger("crm.setup")

MONTHS = [(i, m) for i, m in enumerate(
    ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October",
     "November", "December"], start=1)]


def setup_open():
    return not User.objects.exists()


def setup_code():
    """The code the setup page asks for, or "" when none is needed."""
    code = os.environ.get("CRM_SETUP_CODE", "")
    if code:
        return code
    if settings.DEBUG:
        return ""
    org = OrgSettings.load()
    if not org.setup_code:
        made = f"{secrets.token_hex(2)}-{secrets.token_hex(2)}-{secrets.token_hex(2)}"
        # Only the first worker to get here keeps its code, so the log shows one that works.
        OrgSettings.objects.filter(pk=org.pk, setup_code="").update(setup_code=made)
        org.setup_code = OrgSettings.objects.values_list("setup_code", flat=True).get(pk=org.pk)
        choices.request_cache_forget("_org")
    return org.setup_code


def announce_code():
    """Write the made-up code to the server log, where only the person running the server can read it."""
    if os.environ.get("CRM_SETUP_CODE") or settings.DEBUG:
        return
    log.warning("Setup code: %s  (type it on the setup page to create the first admin account)", setup_code())


class SetupForm(forms.Form):
    setup_code = forms.CharField(
        label="Setup code", widget=forms.TextInput(attrs={"autocomplete": "off", "spellcheck": "false"}),
        help_text="Printed in the server log when this page opens (for Docker: docker compose logs web), "
                  "or the CRM_SETUP_CODE set on the server.",
    )
    name = forms.CharField(label="Name of your organization", max_length=120)
    org_type = forms.ChoiceField(label="Type of organization", choices=ORG_TYPES, initial="other",
                                 help_text="Sets the starting words and lists. You can change any of them later.")
    country = forms.ChoiceField(choices=COUNTRIES, initial="US",
                                help_text="Sets the wording of giving statements and how dates are written.")
    currency = forms.ChoiceField(choices=[(c, f"{c} {s}".strip()) for c, s in CURRENCIES], initial="USD")
    time_zone = forms.ChoiceField(label="Time zone", choices=time_zone_choices, initial=default_time_zone,
                                  help_text="Filled in from this computer. Today's date and event times follow it.")
    fiscal_year_start_month = forms.TypedChoiceField(
        label="Fiscal year starts in", choices=MONTHS, coerce=int, initial=1,
        help_text="Finance reports group gifts by this year. Year-end statements always use calendar years.",
    )
    sections_on = forms.MultipleChoiceField(
        label="What you'll use", required=False, widget=forms.CheckboxSelectMultiple,
        help_text="Untick what you don't need. It leaves the menus and can be turned on later in Settings.",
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
        self.code = setup_code()
        if not self.code:
            del self.fields["setup_code"]
        self.fields["sections_on"].choices = [(s.key, s.label) for s in sections.all_sections()]
        self.fields["sections_on"].initial = [s.key for s in sections.all_sections() if s.default_on]

    def clean_setup_code(self):
        value = (self.cleaned_data.get("setup_code") or "").strip()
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
    """Configure a new install from the setup form's cleaned data and return its first admin."""
    from finance.models import Fund

    org = OrgSettings.load()
    org.name = cd["name"].strip()
    org.org_type = cd["org_type"]
    org.country = cd.get("country") or "US"
    org.currency = cd["currency"]
    org.time_zone = cd.get("time_zone") or default_time_zone()
    org.fiscal_year_start_month = cd["fiscal_year_start_month"]
    sections.store(org, cd.get("sections_on") or [])
    org.setup_code = ""
    org.statement_note = profile(org.country).statement_note
    org.apply_preset_terms()
    org.save()
    with audit.paused():  # swapping the starter lists isn't something anyone did to a record
        choices.install_preset(org.org_type, replace=True)
    if sections.is_on("giving", org):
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
    if request.method == "GET":
        announce_code()
    return render(request, "core/setup.html", {
        "form": form, "funds_by_type": json.dumps(FUNDS), "currency_by_country": json.dumps(COUNTRY_CURRENCY),
        "section_help": sections.all_sections(),
    })
