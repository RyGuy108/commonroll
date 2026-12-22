"""Every kind of organization can be set up and configured: its type, country, time zone, colour, roles and checklist."""
import io
import re
from datetime import datetime, timezone as dt_timezone

from django.contrib.auth.models import Group as Role, User
from django.core.management import call_command
from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, VIEWER
from events.models import Event
from finance.models import Fund

from . import checklist, choices, colors, sections
from .models import Choice, OrgSettings
from .presets import COUNTRIES, FUNDS, ORG_TYPES, lists_for, terms_for
from .testing import all_pages, make_user, run_setup, settings_form_data, sign_in

TEMPLE_ONLY = ["temple", "seva", "devotee", "iskcon", "spiritual name"]


class EveryTypeTests(TestCase):
    """Each type on the setup page gives a working CRM in that organization's own words."""

    def check(self, org_type, country):
        every = [s.key for s in sections.all_sections()]
        r = run_setup(self.client, name="Riverton Example", org_type=org_type, country=country, sections_on=every)
        self.assertRedirects(r, reverse("core:today"), fetch_redirect_response=False)
        org = OrgSettings.load()
        words = terms_for(org_type)
        self.assertEqual((org.org_type, org.country, org.terms.people, org.terms.gifts),
                         (org_type, country, words["term_people"], words["term_gifts"]))
        for list_name, rows in lists_for(org_type).items():
            have = set(Choice.objects.filter(list=list_name, active=True).values_list("key", flat=True))
            self.assertEqual(have, {row[0] for row in rows}, f"{org_type} {list_name}")
            if list_name != choices.FAMILY_ROLE:
                self.assertEqual(Choice.objects.filter(list=list_name, is_default=True).count(), 1, f"{org_type} {list_name} default")
        self.assertTrue(choices.default_status())
        self.assertEqual(list(Fund.objects.values_list("name", flat=True)), FUNDS.get(org_type, FUNDS["other"]))
        sign_in(self.client, User.objects.get())
        call_command("seed_demo", families=3, verbosity=0, stdout=io.StringIO())
        text = ""
        off = sections.off_keys()
        for name, url in all_pages():
            app, _, url_name = name.partition(":")
            r = self.client.get(url)
            with self.subTest(type=org_type, page=name):
                if any(k in off for k in sections.section_for(app, url_name)):
                    self.assertEqual(r.status_code, 404)
                    continue
                self.assertIn(r.status_code, (200, 302, 405))
                if r.status_code == 200 and r["Content-Type"].startswith("text/html"):
                    body = re.sub(r"<(option|textarea|script|code)\b.*?</\1>", " ", r.content.decode(), flags=re.S | re.I)
                    body = re.sub(r'\bvalue="[^"]*"', " ", body)
                    body = re.sub(r'<div class="help">e\.g\. .*?</div>', " ", body)
                    text += body
                    if org_type != "temple":
                        for word in TEMPLE_ONLY:
                            self.assertIsNone(re.search(rf"\b{word}s?\b", body, flags=re.I), f"{word!r} on {url}")
        for word in (words["term_people"], words["term_households"], words["term_gifts"], "Riverton Example"):
            self.assertIn(word, text)


for _i, (_type, _) in enumerate(ORG_TYPES):
    def _test(self, org_type=_type, country=COUNTRIES[_i % len(COUNTRIES)][0]):
        self.check(org_type, country)
    setattr(EveryTypeTests, f"test_{_type}", _test)


class TimeZoneTests(TestCase):
    def setUp(self):
        self.admin = make_user("admin", ADMIN)
        sign_in(self.client, self.admin)
        self.event = Event.objects.create(title="Open day", starts_at=datetime(2026, 6, 1, 12, 0, tzinfo=dt_timezone.utc))

    def zone(self, name):
        org = OrgSettings.load()
        org.time_zone = name
        org.save()

    def test_times_follow_the_organizations_zone(self):
        for zone, shown in [("America/Chicago", "7:00 AM"), ("Asia/Kolkata", "5:30 PM"), ("Europe/London", "1:00 PM"), ("UTC", "12:00 PM")]:
            self.zone(zone)
            with self.subTest(zone=zone):
                self.assertContains(self.client.get(self.event.get_absolute_url()), shown)

    def test_today_follows_the_zone(self):
        from unittest import mock

        from django.utils import timezone

        seen = {}

        def remember(request):
            seen["today"] = timezone.localdate()
            from django.http import HttpResponse

            return HttpResponse("ok")

        late = datetime(2026, 6, 1, 23, 30, tzinfo=dt_timezone.utc)
        with mock.patch("django.utils.timezone.now", return_value=late), mock.patch("core.views.today", remember):
            from core.middleware import CurrentUserMiddleware

            for zone, day in [("Pacific/Auckland", 2), ("America/Los_Angeles", 1)]:
                self.zone(zone)
                CurrentUserMiddleware(remember)(type("R", (), {"user": self.admin})())
                self.assertEqual(seen["today"].day, day, zone)

    def test_a_zone_that_does_not_exist_does_not_break_anything(self):
        self.zone("Mars/Olympus_Mons")
        self.assertEqual(self.client.get("/").status_code, 200)

    def test_settings_and_setup_take_a_zone(self):
        r = self.client.post(reverse("core:settings"), settings_form_data(OrgSettings.load(), time_zone="Asia/Kolkata"))
        self.assertRedirects(r, reverse("core:settings"))
        self.assertEqual(OrgSettings.load().time_zone, "Asia/Kolkata")
        r = self.client.post(reverse("core:settings"), settings_form_data(OrgSettings.load(), time_zone="Nowhere/Land"))
        self.assertEqual(r.status_code, 200)
        self.assertEqual(OrgSettings.load().time_zone, "Asia/Kolkata")


class SetupZoneTests(TestCase):
    def test_setup_stores_the_zone(self):
        run_setup(self.client, time_zone="Europe/London", country="GB", currency="GBP")
        self.assertEqual(OrgSettings.load().time_zone, "Europe/London")


class ColourTests(TestCase):
    def test_shades_and_contrast(self):
        self.assertEqual(colors.shades("#7b1e2b")[0], "#7b1e2b")
        self.assertEqual(colors.shades("not a colour"), colors.shades(colors.DEFAULT))
        self.assertGreater(colors.contrast_with_white(colors.parse("#1d4ed8")), 4.5)
        self.assertLess(colors.contrast_with_white(colors.parse("#ffd400")), 4.5)

    def test_admin_picks_a_colour_that_reads_well(self):
        sign_in(self.client, make_user("admin", ADMIN))
        org = OrgSettings.load()
        self.assertContains(self.client.get("/"), "--accent:#7b1e2b")
        r = self.client.post(reverse("core:settings"), settings_form_data(org, accent_color="#ffd400"))
        self.assertContains(r, "too light for white text")
        for bad in ["blue", "#12", "javascript:alert(1)", "#12345g", "red;}</style><script>"]:
            self.assertEqual(self.client.post(reverse("core:settings"), settings_form_data(org, accent_color=bad)).status_code, 200)
            self.assertEqual(OrgSettings.load().accent_color, "#7b1e2b")
        self.assertRedirects(self.client.post(reverse("core:settings"), settings_form_data(org, accent_color="#1D4ED8")), reverse("core:settings"))
        r = self.client.get("/")
        self.assertContains(r, "--accent:#1d4ed8")
        self.client.logout()
        self.assertContains(self.client.get(reverse("accounts:login")), "--accent:#1d4ed8")  # the sign-in page carries it too


class ChecklistTests(TestCase):
    def test_a_new_install_is_told_what_is_missing_and_the_list_empties(self):
        run_setup(self.client, sections_on=["checkin", "giving", "pledges", "online", "email", "memberships"])
        admin = User.objects.get()
        sign_in(self.client, admin)
        org = OrgSettings.load()
        texts = " ".join(t for t, _ in checklist.todo(org))
        for words in ["Add your address", "Add your EIN", "who signs", "Stripe keys", "Upload your logo", "second person",
                      "membership levels", "mail settings"]:
            self.assertIn(words, texts)
        r = self.client.get(reverse("core:admin_home"))
        self.assertContains(r, "Finish setting up")
        for _, url in checklist.todo(org):
            if url:
                self.assertEqual(self.client.get(url).status_code, 200, url)
        # Turning sections off removes their items; filling things in removes the rest.
        from memberships.models import Level

        Level.objects.create(name="Individual")
        make_user("second", ADMIN)
        org.address, org.city, org.tax_id, org.statement_signer, org.logo_version = "1 Main St", "Riverton", "12-3456789", "Dana Lee", 1
        sections.store(org, ["checkin", "giving", "pledges", "memberships"])
        org.save()
        with self.settings(REQUIRE_2FA=True):
            self.assertEqual(checklist.todo(OrgSettings.load()), [])
            self.assertNotContains(self.client.get(reverse("core:admin_home")), "Finish setting up")


class ViewerMigrationTests(TestCase):
    def test_accounts_without_a_role_become_viewers(self):
        import importlib

        from django.apps import apps

        migration = importlib.import_module("accounts.migrations.0003_viewer_role")
        loose = make_user("loose", role=None)
        boss = make_user("boss", ADMIN)
        gone = make_user("gone", role=None)
        gone.is_active = False
        gone.save()
        root = User.objects.create_superuser("root", "root@example.org", "a-long-test-password")
        Role.objects.filter(name=VIEWER).delete()
        migration.add_viewer(apps, None)
        names = lambda u: set(u.groups.values_list("name", flat=True))  # noqa: E731
        self.assertEqual((names(loose), names(boss), names(gone), names(root)), ({VIEWER}, {ADMIN}, set(), set()))
        sign_in(self.client, loose)
        self.assertEqual(self.client.get(reverse("people:list")).status_code, 200)
