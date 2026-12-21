from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN

from .models import TempleSettings
from .testing import make_user, settings_form_data, sign_in


class WordsTests(TestCase):
    def setUp(self):
        sign_in(self.client, make_user("admin", ADMIN))
        org = TempleSettings.load()
        org.org_type = "temple"
        org.apply_preset_terms()
        org.save()

    def save(self, **changes):
        r = self.client.post(reverse("core:temple_settings"), settings_form_data(TempleSettings.load(), **changes))
        self.assertRedirects(r, reverse("core:temple_settings"))
        return TempleSettings.load()

    def test_temple_preset_keeps_the_temple_wording(self):
        org = TempleSettings.load()
        self.assertEqual((org.org_type, org.term_households, org.term_gifts), ("temple", "Families", "Donations"))
        r = self.client.get(reverse("people:add_person"))
        self.assertContains(r, ">Families</a>")
        self.assertContains(r, ">Donations</a>")
        self.assertContains(r, "Spiritual name")
        self.assertContains(r, "Radha Devi Dasi")

    def test_preset_for_another_type_changes_screens_and_exports(self):
        org = self.save(org_type="social", use_preset=True)
        self.assertEqual((org.term_people, org.term_households, org.term_org), ("Clients", "Households", "organization"))
        self.assertFalse(org.spiritual_name_enabled)
        r = self.client.get(reverse("people:add_person"))
        self.assertContains(r, ">Clients</a>")
        self.assertContains(r, ">Households</a>")
        self.assertNotContains(r, "Spiritual name")
        self.assertNotContains(r, 'name="spiritual_name"')
        header = self.client.get(reverse("reports:people_csv")).content.decode().splitlines()[0]
        self.assertIn("ID,First name,Last name,Household,Household role,Status", header)

    def test_words_can_be_changed_one_by_one(self):
        org = self.save(term_gifts="Offerings", spiritual_name_label="Hebrew name", spiritual_name_help="")
        self.assertEqual(org.org_type, "temple")
        r = self.client.get(reverse("people:add_person"))
        self.assertContains(r, ">Offerings</a>")
        self.assertContains(r, "Hebrew name")
        self.assertContains(r, ">Families</a>")
        header = self.client.get(reverse("reports:people_csv")).content.decode().splitlines()[0]
        self.assertIn("Hebrew name", header)

    def test_type_change_alone_keeps_the_words(self):
        org = self.save(org_type="church")
        self.assertEqual((org.org_type, org.term_gifts, org.term_org), ("church", "Donations", "temple"))
