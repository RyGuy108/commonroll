import csv
import io
from datetime import date, timedelta
from decimal import Decimal as D

from django.test import TestCase
from django.urls import reverse

from accounts.roles import CRM, EVENTS
from api.models import ApiToken
from core import modules, sections
from core.models import OrgSettings
from core.testing import make_user, sign_in
from people.models import Person

from .models import Level, Term, add_months


def switch_on():
    org = OrgSettings.load()
    org.sections_on = ["memberships"]
    org.save()


class MembershipTests(TestCase):
    def setUp(self):
        switch_on()
        sign_in(self.client, make_user("vol", CRM))
        self.level = Level.objects.create(name="Individual", dues=D("40"), months=12)
        self.asha = Person.objects.create(first_name="Asha", last_name="Rao")
        self.ben = Person.objects.create(first_name="Ben", last_name="Okafor")
        self.today = date.today()

    def term(self, person, start, end, paid=True, **more):
        return Term.objects.create(person=person, level=self.level, starts_on=start, ends_on=end, dues=D("40"),
                                   paid_on=start if paid else None, **more)

    def test_add_months(self):
        self.assertEqual(add_months(date(2026, 1, 31), 1), date(2026, 2, 28))
        self.assertEqual(add_months(date(2026, 11, 15), 3), date(2027, 2, 15))
        self.assertEqual(add_months(date(2024, 2, 29), 12), date(2025, 2, 28))

    def test_start_a_membership_from_the_person_page(self):
        r = self.client.get(self.asha.get_absolute_url())
        self.assertContains(r, "Start a membership")
        url = reverse("memberships:term_add", args=[self.asha.pk])
        self.assertNotContains(self.client.get(url), 'name="dues" value')  # empty, so the level's dues apply
        r = self.client.post(url, {"level": self.level.pk, "starts_on": "2026-03-01", "ends_on": "", "dues": "", "paid_on": "",
                                   "method": "", "note": ""})
        self.assertRedirects(r, self.asha.get_absolute_url())
        t = Term.objects.get()
        self.assertEqual((t.ends_on, t.dues, t.paid_on), (date(2027, 2, 28), D("40.00"), None))
        self.assertContains(self.client.get(self.asha.get_absolute_url()), "Individual")

    def test_states(self):
        t = self.term(self.asha, self.today - timedelta(days=10), self.today + timedelta(days=300), paid=False)
        self.assertEqual(t.state(), "due")
        t.paid_on = self.today
        self.assertEqual(t.state(), "current")
        self.assertEqual(t.state(self.today + timedelta(days=301)), "ended")
        self.assertEqual(t.state(self.today - timedelta(days=11)), "upcoming")
        free = Term(person=self.ben, level=self.level, starts_on=self.today, ends_on=self.today, dues=0)
        self.assertEqual(free.state(), "current")

    def test_lists(self):
        self.term(self.asha, self.today - timedelta(days=400), self.today - timedelta(days=36))             # old term
        self.term(self.asha, self.today - timedelta(days=35), self.today + timedelta(days=10), paid=False)  # renewed, owes
        self.term(self.ben, self.today - timedelta(days=500), self.today - timedelta(days=135))             # lapsed

        def names(view):
            return [t.person.first_name for t in self.client.get(reverse("memberships:list"), {"view": view}).context["page"]]

        self.assertEqual((names("current"), names("due"), names("soon"), names("lapsed")), (["Asha"], ["Asha"], ["Asha"], ["Ben"]))
        self.assertEqual(len(names("all")), 3)
        r = self.client.get(reverse("memberships:list"), {"view": "lapsed", "format": "csv"})
        rows = list(csv.reader(io.StringIO(r.content.decode())))
        self.assertEqual((rows[1][1], rows[1][4], rows[1][-1]), ("Ben", "Individual", "ended"))

    def test_mark_paid_and_renew(self):
        t = self.term(self.asha, self.today - timedelta(days=350), self.today + timedelta(days=14), paid=False)
        r = self.client.post(reverse("memberships:term_paid", args=[t.pk]), {"method": "check", "next": "https://evil.example/"})
        self.assertRedirects(r, reverse("memberships:list"))
        t.refresh_from_db()
        self.assertEqual((t.paid_on, t.method), (self.today, "check"))
        r = self.client.get(reverse("memberships:term_add", args=[self.asha.pk]))
        self.assertEqual(r.context["form"].initial["starts_on"], t.ends_on + timedelta(days=1))  # carries on from the last term

    def test_levels(self):
        self.client.post(reverse("memberships:level_add"), {"name": "Family", "dues": "75", "months": "12", "order": "1", "active": "on"})
        self.assertEqual(Level.objects.get(name="Family").dues, D("75"))
        r = self.client.post(reverse("memberships:level_add"), {"name": "Forever", "dues": "1", "months": "0", "order": "1"})
        self.assertContains(r, "Between 1 and 120 months.")

    def test_api_resource(self):
        self.term(self.asha, self.today - timedelta(days=10), self.today + timedelta(days=300))
        _, key = ApiToken.issue("Site", [CRM])
        data = self.client.get("/api/v1/memberships/", headers={"Authorization": f"Bearer {key}"}).json()
        self.assertEqual((data["count"], data["results"][0]["level"], data["results"][0]["state"]), (1, "Individual", "current"))
        _, plain = ApiToken.issue("Reader", [])
        self.assertEqual(self.client.get("/api/v1/memberships/", headers={"Authorization": f"Bearer {plain}"}).status_code, 403)


class ModuleSwitchTests(TestCase):
    def test_off_until_ticked(self):
        user = make_user("vol", CRM)
        sign_in(self.client, user)
        asha = Person.objects.create(first_name="Asha")
        self.assertIn("memberships", sections.off_keys())
        self.assertNotContains(self.client.get("/"), "Memberships")
        self.assertEqual(self.client.get(reverse("memberships:list")).status_code, 404)
        self.assertNotContains(self.client.get(asha.get_absolute_url()), "Membership")
        _, key = ApiToken.issue("Site", [CRM])
        self.assertEqual(self.client.get("/api/v1/memberships/", headers={"Authorization": f"Bearer {key}"}).status_code, 404)
        switch_on()
        self.assertContains(self.client.get("/"), reverse("memberships:list"))
        self.assertEqual(self.client.get(reverse("memberships:list")).status_code, 200)

    def test_capability_follows_roles(self):
        switch_on()
        sign_in(self.client, make_user("ev", EVENTS))
        self.assertEqual(self.client.get(reverse("memberships:list")).status_code, 403)
        self.assertNotContains(self.client.get("/"), reverse("memberships:list"))

    def test_registered_like_any_module(self):
        m = modules.MODULES["memberships"]
        self.assertEqual((m.prefix, m.urls), ("memberships/", "memberships.urls"))
        self.assertFalse(sections.SECTIONS["memberships"].default_on)
