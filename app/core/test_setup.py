import os
from decimal import Decimal
from unittest import mock

from django.contrib.auth.models import User
from django.test import TestCase, override_settings
from django.urls import reverse

from accounts.roles import ADMIN, CRM
from finance.models import Fund
from finance.templatetags.money import money
from people.models import Person

from . import choices
from .models import OrgSettings
from .setup import setup_code
from .testing import SETUP, make_user, run_setup

GOOD = {**SETUP, "funds": "General\nFood program\n\nfood PROGRAM\nHoliday baskets", "email": "Dana@Example.org"}


class SetupTests(TestCase):
    def test_fresh_install_goes_to_setup(self):
        self.assertRedirects(self.client.get("/"), reverse("core:setup"), fetch_redirect_response=False)
        self.assertRedirects(self.client.get("/people/"), reverse("core:setup"), fetch_redirect_response=False)
        r = self.client.get(reverse("core:setup"))
        self.assertContains(r, "Set up your CRM")
        self.assertContains(r, "Setup code")

    def test_setup_configures_everything_and_signs_in(self):
        r = run_setup(self.client, **GOOD)
        self.assertRedirects(r, reverse("core:today"), fetch_redirect_response=False)
        org = OrgSettings.load()
        self.assertEqual((org.name, org.org_type, org.currency, org.fiscal_year_start_month), ("Eastside Food Pantry", "social", "USD", 7))
        self.assertEqual((org.term_people, org.term_households, org.spiritual_name_enabled), ("Clients", "Households", False))
        self.assertEqual(list(Fund.objects.values_list("name", flat=True)), ["General", "Food program", "Holiday baskets"])
        self.assertEqual(choices.default_status(), "client")
        self.assertEqual([k for k, _ in choices.choices("status")], ["client", "volunteer", "supporter", "inactive"])
        self.assertEqual([c.key for c in choices.items("group_kind")], ["team", "program", "committee", "other"])
        self.assertEqual(Person.objects.create(first_name="New").status, "client")
        user = User.objects.get()
        self.assertEqual((user.username, user.email, user.is_superuser), ("dana", "dana@example.org", True))
        self.assertTrue(user.groups.filter(name=ADMIN).exists())
        self.assertTrue(user.check_password("pantry-shelves-2027"))
        # Signed in; the next stop is two-factor set-up like any new account.
        r = self.client.get("/")
        self.assertTrue(r["Location"].startswith(reverse("accounts:2fa_setup")))
        # Setup is closed from now on.
        self.assertEqual(self.client.get(reverse("core:setup")).status_code, 404)
        self.assertEqual(run_setup(self.client, username="eve").status_code, 404)
        self.assertEqual(User.objects.count(), 1)

    def test_empty_funds_use_the_usual_ones(self):
        run_setup(self.client, org_type="church")
        self.assertEqual(list(Fund.objects.values_list("name", flat=True)), ["General", "Building", "Missions", "Benevolence"])
        self.assertEqual(OrgSettings.load().term_gifts, "Contributions")

    def test_temple_setup_matches_the_temple(self):
        run_setup(self.client, name="ISKCON of Round Rock", org_type="temple")
        org = OrgSettings.load()
        self.assertEqual((org.term_households, org.term_gifts, org.spiritual_name_enabled), ("Families", "Donations", True))
        self.assertEqual(choices.default_status(), "guest")
        self.assertEqual(choices.default_group_kind(), "seva")

    def test_password_checks(self):
        r = run_setup(self.client, password2="something-else-entirely")
        self.assertContains(r, "don&#x27;t match")
        r = run_setup(self.client, password="password", password2="password")
        self.assertContains(r, "too short")
        self.assertFalse(User.objects.exists())
        self.assertFalse(Fund.objects.exists())

    def test_setup_code_when_the_server_sets_one(self):
        with mock.patch.dict(os.environ, {"CRM_SETUP_CODE": "open-sesame-42"}):
            self.assertContains(self.client.get(reverse("core:setup")), "Setup code")
            r = self.client.post(reverse("core:setup"), {**GOOD, "setup_code": "wrong"})
            self.assertContains(r, "isn&#x27;t the setup code")
            self.assertFalse(User.objects.exists())
            self.client.post(reverse("core:setup"), {**GOOD, "setup_code": "open-sesame-42"})
            self.assertTrue(User.objects.filter(username="dana").exists())

    def test_new_server_writes_a_code_to_its_log(self):
        with self.assertLogs("crm.setup", level="WARNING") as logs:
            self.client.get(reverse("core:setup"))
        code = setup_code()
        self.assertRegex(code, r"^[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}$")
        self.assertIn(code, logs.output[0])
        self.assertEqual(setup_code(), code)  # the same one every time until setup is done
        r = self.client.post(reverse("core:setup"), {**GOOD, "setup_code": "0000-0000-0000"})
        self.assertContains(r, "isn&#x27;t the setup code")
        r = self.client.post(reverse("core:setup"), GOOD)
        self.assertContains(r, "This field is required")
        self.assertFalse(User.objects.exists())
        self.client.post(reverse("core:setup"), {**GOOD, "setup_code": f" {code} "})
        self.assertTrue(User.objects.filter(username="dana").exists())
        self.assertEqual(OrgSettings.load().setup_code, "")

    @override_settings(DEBUG=True)
    def test_laptop_needs_no_code(self):
        self.assertNotContains(self.client.get(reverse("core:setup")), "Setup code")
        self.client.post(reverse("core:setup"), GOOD)
        self.assertTrue(User.objects.filter(username="dana").exists())

    def test_sections_and_country_chosen_at_setup(self):
        run_setup(self.client, country="CA", currency="CAD", sections_on=["checkin", "email"])
        org = OrgSettings.load()
        self.assertEqual((org.country, org.currency, org.sections_off), ("CA", "CAD", ["giving", "pledges", "online"]))
        self.assertFalse(Fund.objects.exists())

    def test_closed_once_any_account_exists(self):
        make_user("someone", CRM)
        self.assertEqual(self.client.get(reverse("core:setup")).status_code, 404)
        r = self.client.get("/people/")
        self.assertTrue(r["Location"].startswith(reverse("accounts:login")))

    def test_currency(self):
        org = OrgSettings.load()
        self.assertEqual(money(Decimal("1234.5")), "$1,234.50")
        org.currency = "EUR"
        org.save()
        self.assertEqual(money(Decimal("-12")), "-€12.00")
        org.currency = "CHF"
        org.save()
        self.assertEqual(money(Decimal("12")), "12.00 CHF")
