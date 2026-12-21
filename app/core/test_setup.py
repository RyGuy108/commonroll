import os
from decimal import Decimal
from unittest import mock

from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, CRM
from finance.models import Fund
from finance.templatetags.money import money
from people.models import Person

from . import choices
from .models import TempleSettings
from .testing import make_user

GOOD = {
    "name": "Eastside Food Pantry", "org_type": "social", "currency": "USD", "fiscal_year_start_month": "7",
    "funds": "General\nFood program\n\nfood PROGRAM\nHoliday baskets",
    "first_name": "Dana", "last_name": "Lee", "email": "Dana@Example.org", "username": "dana",
    "password": "pantry-shelves-2027", "password2": "pantry-shelves-2027",
}


class SetupTests(TestCase):
    def test_fresh_install_goes_to_setup(self):
        self.assertRedirects(self.client.get("/"), reverse("core:setup"), fetch_redirect_response=False)
        self.assertRedirects(self.client.get("/people/"), reverse("core:setup"), fetch_redirect_response=False)
        r = self.client.get(reverse("core:setup"))
        self.assertContains(r, "Set up your CRM")
        self.assertNotContains(r, "Setup code")

    def test_setup_configures_everything_and_signs_in(self):
        r = self.client.post(reverse("core:setup"), GOOD)
        self.assertRedirects(r, reverse("core:today"), fetch_redirect_response=False)
        org = TempleSettings.load()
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
        self.assertEqual(self.client.post(reverse("core:setup"), {**GOOD, "username": "eve"}).status_code, 404)
        self.assertEqual(User.objects.count(), 1)

    def test_empty_funds_use_the_usual_ones(self):
        self.client.post(reverse("core:setup"), {**GOOD, "org_type": "church", "funds": ""})
        self.assertEqual(list(Fund.objects.values_list("name", flat=True)), ["General", "Building", "Missions", "Benevolence"])
        self.assertEqual(TempleSettings.load().term_gifts, "Contributions")

    def test_temple_setup_matches_the_temple(self):
        self.client.post(reverse("core:setup"), {**GOOD, "name": "ISKCON of Round Rock", "org_type": "temple", "funds": ""})
        org = TempleSettings.load()
        self.assertEqual((org.term_households, org.term_gifts, org.spiritual_name_enabled), ("Families", "Donations", True))
        self.assertEqual(choices.default_status(), "guest")
        self.assertEqual(choices.default_group_kind(), "seva")

    def test_password_checks(self):
        r = self.client.post(reverse("core:setup"), {**GOOD, "password2": "something-else-entirely"})
        self.assertContains(r, "don&#x27;t match")
        r = self.client.post(reverse("core:setup"), {**GOOD, "password": "password", "password2": "password"})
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

    def test_closed_once_any_account_exists(self):
        make_user("someone", CRM)
        self.assertEqual(self.client.get(reverse("core:setup")).status_code, 404)
        r = self.client.get("/people/")
        self.assertTrue(r["Location"].startswith(reverse("accounts:login")))

    def test_currency(self):
        org = TempleSettings.load()
        self.assertEqual(money(Decimal("1234.5")), "$1,234.50")
        org.currency = "EUR"
        org.save()
        self.assertEqual(money(Decimal("-12")), "-€12.00")
        org.currency = "CHF"
        org.save()
        self.assertEqual(money(Decimal("12")), "12.00 CHF")
