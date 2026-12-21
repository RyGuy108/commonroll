from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN
from comms.sending import audience_people
from groups.models import TempleGroup
from people.models import Person

from . import choices
from .models import Choice
from .testing import make_user, sign_in


def post_data(list_name, **changes):
    """The list form as it stands, with `changes` keyed by item key (or "new")."""
    items = list(Choice.objects.filter(list=list_name).order_by("order", "pk"))
    data = {"c-TOTAL_FORMS": str(len(items) + 2), "c-INITIAL_FORMS": str(len(items)), "c-MIN_NUM_FORMS": "0", "c-MAX_NUM_FORMS": "1000"}
    for i, c in enumerate(items):
        row = {"id": c.pk, "label": c.label, "order": c.order, "active": c.active, "is_default": c.is_default,
               "means_inactive": c.means_inactive}
        row.update(changes.get(c.key, {}))
        for k, v in row.items():
            if v is True:
                data[f"c-{i}-{k}"] = "on"
            elif v is not False:
                data[f"c-{i}-{k}"] = v
    new = changes.get("new")
    for j in range(2):
        data[f"c-{len(items) + j}-order"] = "0"
    if new:
        i = len(items)
        for k, v in new.items():
            if v is True:
                data[f"c-{i}-{k}"] = "on"
            elif v is not False:
                data[f"c-{i}-{k}"] = v
    return data


class ListsTests(TestCase):
    def setUp(self):
        sign_in(self.client, make_user("admin", ADMIN))

    def save(self, list_name, **changes):
        return self.client.post(reverse("core:list_edit", args=[list_name]), post_data(list_name, **changes))

    def test_existing_values_are_kept_as_list_items(self):
        statuses = [(c.key, c.label, c.is_default, c.means_inactive) for c in choices.items("status")]
        self.assertEqual(statuses, [("member", "Member", False, False), ("regular", "Regular visitor", False, False),
                                    ("guest", "Guest", True, False), ("inactive", "Inactive", False, True)])
        self.assertEqual([c.key for c in choices.items("group_kind")], ["seva", "class", "committee", "youth", "other"])
        self.assertEqual(choices.items("family_role")[0].label, "Head of household")
        self.assertEqual(Person.objects.create(first_name="New").status, "guest")
        self.assertEqual(TempleGroup.objects.create(name="Kitchen").kind, "seva")

    def test_rename_keeps_records(self):
        p = Person.objects.create(first_name="Radha", status="regular")
        r = self.save("status", regular={"label": "Regular devotee"})
        self.assertRedirects(r, reverse("core:list_edit", args=["status"]))
        p.refresh_from_db()
        self.assertEqual((p.status, p.get_status_display()), ("regular", "Regular devotee"))
        self.assertContains(self.client.get(p.get_absolute_url()), "Regular devotee")

    def test_add_item_and_use_it(self):
        self.save("status", new={"label": "Life member", "order": "1", "active": True})
        c = Choice.objects.get(list="status", label="Life member")
        self.assertEqual(c.key, "life-member")
        form = self.client.get(reverse("people:add_person")).content.decode()
        self.assertIn('value="life-member"', form)
        self.save("group_kind", new={"label": "Kirtan band", "order": "9", "active": True})
        self.assertIn('value="kirtan-band"', self.client.get(reverse("groups:add")).content.decode())

    def test_item_turned_off_stays_on_records_that_have_it(self):
        p = Person.objects.create(first_name="Old", status="regular")
        self.save("status", regular={"active": False})
        self.assertNotIn('value="regular"', self.client.get(reverse("people:add_person")).content.decode())
        self.assertIn('value="regular"', self.client.get(reverse("people:edit_person", args=[p.pk])).content.decode())
        self.assertEqual(Person.objects.get(pk=p.pk).get_status_display(), "Regular visitor")

    def test_new_status_that_means_inactive_is_left_out(self):
        self.save("status", new={"label": "Moved away", "order": "5", "active": True, "means_inactive": True})
        Person.objects.create(first_name="Here", status="member", email="here@example.com", email_ok=True)
        Person.objects.create(first_name="Gone", status="moved-away", email="gone@example.com", email_ok=True)
        qs, _ = audience_people("everyone")
        self.assertEqual([p.first_name for p in qs], ["Here"])
        r = self.client.get(reverse("people:list"))
        self.assertContains(r, "Here")
        self.assertNotContains(r, ">Gone<")

    def test_default_status_is_used_for_walk_ins_and_imports(self):
        self.save("status", guest={"is_default": False}, member={"is_default": True})
        self.assertEqual(choices.default_status(), "member")
        self.assertEqual(Person.objects.create(first_name="Walk").status, "member")

    def test_rules(self):
        r = self.save("status", member={"is_default": True})
        self.assertContains(r, "exactly one item")
        r = self.save("status", guest={"means_inactive": True})
        self.assertContains(r, "default status for new people")
        r = self.save("family_role", head={"label": ""})
        self.assertContains(r, "Give it a name")
        r = self.save("group_kind", **{k: {"active": False} for k in ["seva", "class", "committee", "youth", "other"]})
        self.assertContains(r, "at least one item")
        self.assertEqual(Choice.objects.filter(list="group_kind", active=True).count(), 5)

    def test_only_admins(self):
        sign_in(self.client, make_user("crm", "CRM coordinator"))
        self.assertEqual(self.client.get(reverse("core:lists")).status_code, 403)
        self.assertEqual(self.client.get(reverse("core:list_edit", args=["status"])).status_code, 403)
        self.assertEqual(self.client.get("/admin/lists/nope/").status_code, 403)
