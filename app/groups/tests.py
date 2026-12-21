from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, CRM, EVENTS, FINANCE
from core.testing import make_user, sign_in
from people.models import Person

from .models import Membership, TempleGroup


class GroupTestCase(TestCase):
    def setUp(self):
        self.crm = make_user("crm", CRM)
        sign_in(self.client, self.crm)
        self.g = TempleGroup.objects.create(name="Kitchen seva", kind="seva", roles="Member, Leader")
        self.a = Person.objects.create(first_name="Arjun", last_name="Sharma", email="arjun@example.com", email_ok=True, mobile="(512) 555-0101")
        self.b = Person.objects.create(first_name="Meera", last_name="Iyer", text_ok=True)
        self.c = Person.objects.create(first_name="Gopal", last_name="Das")


class GroupListTests(GroupTestCase):
    def test_list_counts_filter_and_inactive(self):
        Membership.objects.create(group=self.g, person=self.a)
        Membership.objects.create(group=self.g, person=self.b)
        TempleGroup.objects.create(name="Bhagavad Gita class", kind="class")
        TempleGroup.objects.create(name="Old committee", kind="committee", active=False)
        r = self.client.get(reverse("groups:list"))
        self.assertContains(r, "Kitchen seva")
        self.assertContains(r, '<td class="num">2</td>', html=True)
        self.assertNotContains(r, "Old committee")
        r = self.client.get(reverse("groups:list"), {"kind": "class"})
        self.assertContains(r, "Bhagavad Gita class")
        self.assertNotContains(r, "Kitchen seva")
        r = self.client.get(reverse("groups:list"), {"inactive": "1"})
        self.assertContains(r, "Old committee")

    def test_list_query_count(self):
        for i in range(20):
            TempleGroup.objects.create(name=f"Team {i}")
        with self.assertNumQueries(7):
            self.client.get(reverse("groups:list"))


class GroupCrudTests(GroupTestCase):
    def test_create_edit_and_roles_cleaned(self):
        r = self.client.post(reverse("groups:add"), {"name": "Youth kirtan", "kind": "youth", "description": "", "roles": " Member , Lead,, lead ", "active": "on"})
        g = TempleGroup.objects.get(name="Youth kirtan")
        self.assertRedirects(r, g.get_absolute_url())
        self.assertEqual(g.roles, "Member, Lead")
        r = self.client.post(reverse("groups:edit", args=[g.pk]), {"name": "Youth kirtan band", "kind": "youth", "roles": "Member"})
        g.refresh_from_db()
        self.assertEqual(g.name, "Youth kirtan band")
        self.assertFalse(g.active)

    def test_only_admin_deletes(self):
        r = self.client.post(reverse("groups:delete", args=[self.g.pk]))
        self.assertEqual(r.status_code, 403)
        sign_in(self.client, make_user("boss", ADMIN))
        r = self.client.post(reverse("groups:delete", args=[self.g.pk]))
        self.assertRedirects(r, reverse("groups:list"))
        self.assertFalse(TempleGroup.objects.exists())


class RosterTests(GroupTestCase):
    def test_add_several_people_in_one_step_with_default_role(self):
        Membership.objects.create(group=self.g, person=self.c, role="Leader")
        r = self.client.post(reverse("groups:add_members", args=[self.g.pk]), {"person": [self.a.pk, self.b.pk, self.c.pk]})
        self.assertRedirects(r, self.g.get_absolute_url())
        roles = dict(self.g.memberships.values_list("person__first_name", "role"))
        self.assertEqual(roles, {"Arjun": "Member", "Meera": "Member", "Gopal": "Leader"})

    def test_add_from_typed_suggestion_label(self):
        self.client.post(reverse("groups:add_members", args=[self.g.pk]), {"person_text": f"Arjun Sharma · arjun@example.com · #{self.a.pk}"})
        self.assertTrue(self.g.memberships.filter(person=self.a).exists())

    def test_roster_sorted_by_role_then_name_with_consent(self):
        Membership.objects.create(group=self.g, person=self.a)
        Membership.objects.create(group=self.g, person=self.b)
        Membership.objects.create(group=self.g, person=self.c, role="Leader")
        r = self.client.get(self.g.get_absolute_url())
        names = [m.person.first_name for m in r.context["roster"]]
        self.assertEqual(names, ["Gopal", "Meera", "Arjun"])
        self.assertContains(r, "Email OK")
        self.assertContains(r, "Text OK")
        self.assertContains(r, f"/email/?group={self.g.pk}")

    def test_change_role_inline_and_remove(self):
        m = Membership.objects.create(group=self.g, person=self.a)
        url = reverse("groups:member_role", args=[self.g.pk, m.pk])
        r = self.client.post(url, {"role": "leader"}, headers={"X-Inline": "1"})
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, "<html")
        self.assertContains(r, "Saved")
        m.refresh_from_db()
        self.assertEqual(m.role, "Leader")
        r = self.client.post(url, {"role": "Boss"}, headers={"X-Inline": "1"})
        self.assertEqual(r.status_code, 400)
        r = self.client.post(reverse("groups:member_remove", args=[self.g.pk, m.pk]))
        self.assertRedirects(r, self.g.get_absolute_url())
        self.assertFalse(Membership.objects.exists())

    def test_roster_csv(self):
        Membership.objects.create(group=self.g, person=self.a)
        Membership.objects.create(group=self.g, person=Person.objects.create(first_name="=cmd", last_name="X"))
        r = self.client.get(reverse("groups:roster_csv", args=[self.g.pk]))
        self.assertEqual(r["Content-Type"], "text/csv; charset=utf-8")
        body = r.content.decode()
        self.assertIn("First name,Last name,Role", body)
        self.assertIn("Arjun,Sharma,Member,(512) 555-0101,arjun@example.com,yes,no", body)
        self.assertIn("'=cmd", body)

    def test_join_from_person_page(self):
        r = self.client.get(self.a.get_absolute_url())
        self.assertContains(r, "Add to group")
        r = self.client.post(reverse("groups:join"), {"person": self.a.pk, "group": self.g.pk})
        self.assertRedirects(r, self.a.get_absolute_url())
        self.assertEqual(self.g.memberships.get(person=self.a).role, "Member")
        r = self.client.get(self.a.get_absolute_url())
        self.assertNotContains(r, "Add to group")  # no other group left to join


class GroupPermissionTests(GroupTestCase):
    def test_finance_can_view_but_not_change(self):
        m = Membership.objects.create(group=self.g, person=self.a)
        sign_in(self.client, make_user("fin", FINANCE))
        self.assertEqual(self.client.get(reverse("groups:list")).status_code, 200)
        r = self.client.get(self.g.get_absolute_url())
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, "Add people")
        self.assertNotContains(r, "/email/?group=")
        self.assertNotContains(self.client.get(self.a.get_absolute_url()), "Add to group")
        for url, data in [
            (reverse("groups:add"), {"name": "X", "kind": "seva", "roles": "Member"}),
            (reverse("groups:edit", args=[self.g.pk]), {"name": "X", "kind": "seva", "roles": "Member"}),
            (reverse("groups:add_members", args=[self.g.pk]), {"person": self.b.pk}),
            (reverse("groups:member_role", args=[self.g.pk, m.pk]), {"role": "Leader"}),
            (reverse("groups:member_remove", args=[self.g.pk, m.pk]), {}),
            (reverse("groups:join"), {"person": self.b.pk, "group": self.g.pk}),
        ]:
            self.assertEqual(self.client.post(url, data).status_code, 403, url)
        self.assertEqual(Membership.objects.count(), 1)

    def test_event_coordinator_manages_groups(self):
        sign_in(self.client, make_user("ev", EVENTS))
        self.client.post(reverse("groups:add_members", args=[self.g.pk]), {"person": self.b.pk})
        self.assertTrue(self.g.memberships.filter(person=self.b).exists())
