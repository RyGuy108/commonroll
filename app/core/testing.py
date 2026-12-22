"""Helpers shared by the test suites."""
from django.contrib.auth.models import Group, User


def make_user(username="vol", role="Viewer", password="a-long-test-password"):
    """A staff account. Without a role named it is a read-only Viewer; pass role=None for an account with no role at all."""
    user = User.objects.create_user(username=username, password=password, email=f"{username}@example.com")
    if role:
        user.groups.add(Group.objects.get_or_create(name=role)[0])
    return user


def sign_in(client, user):
    """Sign in and mark two-factor as done, like a real session after the code step."""
    client.force_login(user)
    session = client.session
    session["two_factor_ok"] = True
    session["password_ok"] = not user.staff.must_change_password if hasattr(user, "staff") else True
    session.save()
    return client


def settings_form_data(org, **changes):
    """What the Settings form would post for `org` as it stands, with `changes` applied."""
    from . import sections
    from .forms import OrgSettingsForm

    data = {}
    for name in OrgSettingsForm.Meta.fields:
        value = getattr(org, name)
        if isinstance(value, bool):
            if value:
                data[name] = "on"
        else:
            data[name] = "" if value is None else value
    data["sections_on"] = sections.ticked(org)
    for name, value in changes.items():
        if value is False:
            data.pop(name, None)
        else:
            data[name] = "on" if value is True else value
    return data


SETUP = {
    "name": "Eastside Food Pantry", "org_type": "social", "country": "US", "currency": "USD", "time_zone": "America/Chicago",
    "fiscal_year_start_month": "7", "sections_on": ["checkin", "giving", "pledges", "online", "email"], "funds": "",
    "first_name": "Dana", "last_name": "Lee", "email": "dana@example.org", "username": "dana",
    "password": "pantry-shelves-2027", "password2": "pantry-shelves-2027",
}


def run_setup(client, **changes):
    """Finish first-run setup through the page, with the code a new server writes to its log."""
    from django.urls import reverse

    from .setup import setup_code

    return client.post(reverse("core:setup"), {**SETUP, "setup_code": setup_code(), **changes})


def page_objects():
    """An object for every page that needs one in its URL: {url name: kwargs}. Pages with nothing on file are left out."""
    from django.contrib.auth.models import User

    from core import modules
    from events.models import Event, EventType
    from finance.models import Deposit, Fund, GiftAidClaim, Payment, Pledge
    from groups.models import Group
    from people.models import Family, Person

    def first(qs, *names):
        obj = qs.first()
        return {name: {"pk": obj.pk} for name in names} if obj else {}

    return {
        "core:list_edit": {"list_name": "status"},
        **first(User.objects.all(), "accounts:staff_edit"),
        **first(Person.objects.all(), "people:person", "people:edit_person", "finance:person_giving"),
        **first(Family.objects.all(), "people:family", "people:edit_family", "finance:family_giving"),
        **first(Group.objects.all(), "groups:detail", "groups:edit", "groups:roster_csv"),
        **first(EventType.objects.all(), "events:type_edit"),
        **first(Event.objects.all(), "events:detail", "events:edit", "events:attendance_csv", "events:checkin",
                "events:checkin_board"),
        **first(Fund.objects.all(), "finance:fund_edit"),
        **first(Deposit.objects.filter(closed=False), "finance:deposit", "finance:payment_add", "finance:deposit_slip",
                "finance:deposit_csv"),
        **first(Payment.objects.filter(deposit__closed=False), "finance:payment_edit"),
        **first(Pledge.objects.all(), "finance:pledge_edit"),
        **first(GiftAidClaim.objects.all(), "finance:gift_aid_claim", "finance:gift_aid_schedule"),
        **first(Person.objects.all(), "finance:gift_aid_declare"),
        **modules.page_objects(),
    }


def all_pages():
    """(url name, url) for every page of the CRM that can be opened with what is on file."""
    from django.urls import NoReverseMatch, get_resolver, reverse

    objects = page_objects()
    seen, out = set(), []

    def walk(patterns, prefix=""):
        for p in patterns:
            if hasattr(p, "url_patterns"):
                if p.app_name != "admin":
                    walk(p.url_patterns, f"{p.app_name}:" if p.app_name else prefix)
                continue
            name = f"{prefix}{p.name}"
            # The public giving pages need Stripe keys and the API needs a token: finance/test_online.py, api/tests.py.
            if not p.name or name in {"accounts:logout", "core:setup", "core:logo"} or prefix in {"give:", "api:"}:
                continue
            kwargs = objects.get(name, {}) if "<" in str(p.pattern) else {}
            try:
                url = reverse(name, kwargs=kwargs)
            except NoReverseMatch:
                continue
            if url not in seen:
                seen.add(url)
                out.append((name, url))

    walk(get_resolver().url_patterns)
    return out
