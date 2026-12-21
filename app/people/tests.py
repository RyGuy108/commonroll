from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, CRM, EVENTS, FINANCE
from core.testing import make_user, sign_in

from .models import CustomField, Family, Note, Person


class PeopleTestCase(TestCase):
    def setUp(self):
        self.crm = make_user("crm", CRM)
        sign_in(self.client, self.crm)


class SearchTests(PeopleTestCase):
    def setUp(self):
        super().setUp()
        fam = Family.objects.create(name="Sharma family")
        self.a = Person.objects.create(first_name="Arjun", last_name="Sharma", family=fam, email="arjun@example.com", mobile="(512) 555-0101")
        self.b = Person.objects.create(first_name="Meera", last_name="Sharma", family=fam, mobile="(512) 555-0199")
        Person.objects.create(first_name="Gopal", last_name="Iyer", spiritual_name="Gopal Das")

    def test_search_by_name_email_phone_family(self):
        r = self.client.get("/people/", {"q": "sharma", "go": "list"})
        self.assertContains(r, "Arjun")
        self.assertContains(r, "Meera")
        self.assertNotContains(r, "Iyer")
        # Digits match however the phone was typed.
        r = self.client.get("/people/", {"q": "5550199"})
        self.assertRedirects(r, self.b.get_absolute_url())
        r = self.client.get("/people/", {"q": "arjun@exa"})
        self.assertRedirects(r, self.a.get_absolute_url())
        r = self.client.get("/people/", {"q": "gopal das"})
        self.assertEqual(r.status_code, 302)

    def test_suggest(self):
        data = self.client.get("/people/suggest/", {"q": "mee"}).json()
        self.assertEqual([x["id"] for x in data["results"]], [self.b.pk])
        data = self.client.get("/people/suggest/", {"q": "sharma", "kind": "family"}).json()
        self.assertEqual(len(data["results"]), 1)


class FamilyAddTests(PeopleTestCase):
    def test_family_of_three_in_one_save(self):
        r = self.client.post(reverse("people:add_family"), {
            "fam-name": "Patel family", "fam-city": "Round Rock", "fam-state": "TX", "fam-home_phone": "5125550111",
            "m-TOTAL_FORMS": "3", "m-INITIAL_FORMS": "0", "m-MIN_NUM_FORMS": "1", "m-MAX_NUM_FORMS": "12",
            "m-0-first_name": "Sanjay", "m-0-last_name": "Patel", "m-0-family_role": "head", "m-0-email": "SANJAY@example.com", "m-0-email_ok": "on",
            "m-1-first_name": "Priya", "m-1-last_name": "Patel", "m-1-family_role": "spouse", "m-1-mobile": "512-555-0122",
            "m-2-first_name": "Ishaan", "m-2-last_name": "Patel", "m-2-family_role": "child",
        })
        fam = Family.objects.get(name="Patel family")
        self.assertRedirects(r, fam.get_absolute_url())
        self.assertEqual(fam.home_phone, "(512) 555-0111")
        people = {p.first_name: p for p in fam.members.all()}
        self.assertEqual(set(people), {"Sanjay", "Priya", "Ishaan"})
        self.assertEqual(people["Sanjay"].email, "sanjay@example.com")
        self.assertTrue(people["Sanjay"].email_ok)
        self.assertFalse(people["Priya"].email_ok)
        self.assertEqual(people["Priya"].mobile, "(512) 555-0122")

    def test_needs_one_person(self):
        r = self.client.post(reverse("people:add_family"), {
            "fam-name": "Empty family", "m-TOTAL_FORMS": "1", "m-INITIAL_FORMS": "0", "m-MIN_NUM_FORMS": "1", "m-MAX_NUM_FORMS": "12",
        })
        self.assertContains(r, "Add at least one person")
        self.assertFalse(Family.objects.exists())


class PersonFormTests(PeopleTestCase):
    def test_add_with_new_family_and_custom_field(self):
        CustomField.objects.create(key="home_temple", label="Home temple")
        r = self.client.post(reverse("people:add_person"), {
            "first_name": "Tulasi", "last_name": "Rao", "status": "guest", "family_name_new": "Rao family",
            "birth_month": "3", "birth_day": "14", "custom__home_temple": "ISKCON Dallas",
        })
        p = Person.objects.get(first_name="Tulasi")
        self.assertRedirects(r, p.get_absolute_url())
        self.assertEqual(p.family.name, "Rao family")
        self.assertEqual(p.family_role, "head")
        self.assertEqual(p.custom, {"home_temple": "ISKCON Dallas"})
        self.assertContains(self.client.get(p.get_absolute_url()), "ISKCON Dallas")

    def test_bad_birthday(self):
        r = self.client.post(reverse("people:add_person"), {"first_name": "X", "status": "guest", "birth_month": "2", "birth_day": "31"})
        self.assertContains(r, "isn&#x27;t a real date")

    def test_warns_about_duplicates(self):
        Person.objects.create(first_name="Old", email="dup@example.com")
        r = self.client.post(reverse("people:add_person"), {"first_name": "", "email": "dup@example.com", "status": "guest"})
        self.assertContains(r, "already on file")

    def test_inline_contact_edit(self):
        p = Person.objects.create(first_name="Uma")
        r = self.client.post(reverse("people:person_contact", args=[p.pk]), {"email": "uma@example.com", "text_ok": "on"}, HTTP_X_INLINE="1")
        self.assertContains(r, "Saved")
        self.assertNotContains(r, "<html")
        p.refresh_from_db()
        self.assertTrue(p.text_ok)
        self.assertEqual(p.email, "uma@example.com")


class PermissionTests(TestCase):
    def setUp(self):
        self.p = Person.objects.create(first_name="Sita")

    def test_finance_volunteer_cannot_edit_people_or_see_notes(self):
        sign_in(self.client, make_user("fin", FINANCE))
        self.assertEqual(self.client.get(reverse("people:add_person")).status_code, 403)
        self.assertEqual(self.client.post(reverse("people:person_contact", args=[self.p.pk]), {}).status_code, 403)
        Note.objects.create(person=self.p, text="private pastoral note")
        r = self.client.get(self.p.get_absolute_url())
        self.assertNotContains(r, "private pastoral note")
        self.assertContains(r, "Giving in")

    def test_event_volunteer_has_no_notes_or_giving(self):
        sign_in(self.client, make_user("ev", EVENTS))
        Note.objects.create(person=self.p, text="private pastoral note")
        r = self.client.get(self.p.get_absolute_url())
        self.assertNotContains(r, "private pastoral note")
        self.assertNotContains(r, "Giving in")
        self.assertEqual(self.client.post(reverse("people:add_note", args=["person", self.p.pk]), {"text": "x"}).status_code, 403)

    def test_only_admin_deletes(self):
        sign_in(self.client, make_user("crm", CRM))
        self.assertEqual(self.client.post(reverse("people:delete_person", args=[self.p.pk])).status_code, 403)
        sign_in(self.client, make_user("adm", ADMIN))
        self.client.post(reverse("people:delete_person", args=[self.p.pk]))
        self.assertFalse(Person.objects.filter(pk=self.p.pk).exists())

    def test_no_role_user_cannot_edit(self):
        sign_in(self.client, make_user("none"))
        self.assertEqual(self.client.get(reverse("people:add_family")).status_code, 403)
