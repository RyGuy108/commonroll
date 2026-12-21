import csv
import io
from datetime import date, timedelta

from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from accounts.roles import CRM, FINANCE
from core.testing import make_user, sign_in
from events.models import Attendance, Event, EventType
from groups.models import Membership, TempleGroup
from people.models import Family, Person


def rows(response):
    text = response.content.decode("utf-8-sig")
    return list(csv.reader(io.StringIO(text)))


class ReportTests(TestCase):
    def setUp(self):
        sign_in(self.client, make_user("crm", CRM))
        self.fam = Family.objects.create(name="Sharma family", address1="1 Main St", city="Round Rock", state="TX", zip_code="78681",
                                         home_phone="(512) 555-0100", anniversary=date(2001, 3, 9))
        self.a = Person.objects.create(first_name="Arjun", last_name="Sharma", family=self.fam, family_role="head", status="member",
                                       email="arjun@example.com", email_ok=True, birth_month=3, birth_day=4, birth_year=1980)
        self.b = Person.objects.create(first_name="Meera", last_name="Sharma", family=self.fam, family_role="spouse", status="member",
                                       email="meera@example.com", text_ok=True, mobile="(512) 555-0101")
        self.c = Person.objects.create(first_name="Gopal", last_name="Iyer", status="guest", photo_ok=True)
        self.gone = Person.objects.create(first_name="Old", last_name="Record", status="inactive")
        self.group = TempleGroup.objects.create(name="Kirtan team")
        Membership.objects.create(group=self.group, person=self.a, role="Lead")
        Membership.objects.create(group=self.group, person=self.c)

    def test_every_page_renders_for_any_role(self):
        for name, role in [("c2", CRM), ("f", FINANCE)]:
            self.client.logout()
            sign_in(self.client, make_user(name, role))
            for url in ["home", "directory", "birthdays", "anniversaries", "attendance", "consent"]:
                r = self.client.get(reverse(f"reports:{url}"))
                self.assertEqual(r.status_code, 200, url)
            for url in ["people_csv", "families_csv", "group_rosters_csv"]:
                r = self.client.get(reverse(f"reports:{url}"))
                self.assertEqual(r.status_code, 200, url)
                self.assertEqual(r["Content-Type"], "text/csv; charset=utf-8")

    def test_directory(self):
        r = self.client.get(reverse("reports:directory"))
        self.assertContains(r, "Sharma family")
        self.assertContains(r, "1 Main St")
        self.assertContains(r, "Meera")
        self.assertNotContains(r, "Gopal")  # no family

    def test_people_csv_filters(self):
        data = rows(self.client.get(reverse("reports:people_csv")))
        self.assertEqual(data[0][:3], ["ID", "First name", "Last name"])
        self.assertIn("Email OK", data[0])
        names = [r[1] for r in data[1:]]
        self.assertEqual(sorted(names), ["Arjun", "Gopal", "Meera"])  # inactive left out
        ok = data[0].index("Email OK")
        self.assertEqual({r[1]: r[ok] for r in data[1:]}["Arjun"], "yes")
        data = rows(self.client.get(reverse("reports:people_csv"), {"consent": "email_ok"}))
        self.assertEqual([r[1] for r in data[1:]], ["Arjun"])
        data = rows(self.client.get(reverse("reports:people_csv"), {"status": "inactive"}))
        self.assertEqual([r[1] for r in data[1:]], ["Old"])
        data = rows(self.client.get(reverse("reports:people_csv"), {"group": self.group.pk}))
        self.assertEqual(sorted(r[1] for r in data[1:]), ["Arjun", "Gopal"])

    def test_families_csv(self):
        Family.objects.create(name="Empty family")
        data = rows(self.client.get(reverse("reports:families_csv")))
        header = data[0]
        self.assertEqual(header[:2], ["ID", "Family"])
        row = [r for r in data[1:] if r[1] == "Sharma family"][0]
        self.assertEqual(row[header.index("People")], "2")
        self.assertEqual(row[header.index("Email OK people")], "1")
        self.assertEqual(row[header.index("Text OK people")], "1")
        data = rows(self.client.get(reverse("reports:families_csv"), {"consent": "text_ok"}))
        self.assertEqual([r[1] for r in data[1:]], ["Sharma family"])

    def test_birthdays_and_anniversaries(self):
        r = self.client.get(reverse("reports:birthdays"), {"month": 3})
        self.assertContains(r, "Arjun Sharma")
        r = self.client.get(reverse("reports:birthdays"), {"month": 4})
        self.assertNotContains(r, "Arjun Sharma")
        r = self.client.get(reverse("reports:anniversaries"), {"month": 3})
        self.assertContains(r, "Sharma family")

    def test_attendance(self):
        feast = EventType.objects.create(name="Feast")
        now = timezone.now()
        e1 = Event.objects.create(title="Feast one", event_type=feast, starts_at=now - timedelta(days=10))
        e2 = Event.objects.create(title="Feast two", event_type=feast, starts_at=now - timedelta(days=3))
        old = Event.objects.create(title="Long ago", event_type=feast, starts_at=now - timedelta(days=400))
        Attendance.objects.create(event=old, person=self.a)
        Attendance.objects.create(event=e1, person=self.a)
        Attendance.objects.create(event=e2, person=self.a)
        Attendance.objects.create(event=e2, person=self.c)
        r = self.client.get(reverse("reports:attendance"), {"type": feast.pk})
        self.assertContains(r, "Feast two")
        self.assertNotContains(r, "Long ago")
        self.assertEqual(r.context["ranked"][0], (self.a, 2))
        self.assertEqual([p for p, _ in r.context["first_timers"]], [self.c])
        self.assertEqual(r.context["total_checkins"], 3)

    def test_consent_summary(self):
        r = self.client.get(reverse("reports:consent"))
        c = r.context["c"]
        self.assertEqual((c["total"], c["n_email_ok"], c["n_text_ok"], c["n_photo_ok"], c["email_no_ok"]), (3, 1, 1, 1, 1))
        self.assertContains(r, "meera@example.com")

    def test_group_rosters_csv(self):
        other = TempleGroup.objects.create(name="Cooking")
        Membership.objects.create(group=other, person=self.b)
        data = rows(self.client.get(reverse("reports:group_rosters_csv")))
        self.assertEqual(data[0][:4], ["Group", "Kind", "Role", "First name"])
        self.assertEqual(len(data), 4)
        data = rows(self.client.get(reverse("reports:group_rosters_csv"), {"group": self.group.pk}))
        self.assertEqual([(r[0], r[2], r[3]) for r in data[1:]], [("Kirtan team", "Member", "Gopal"), ("Kirtan team", "Lead", "Arjun")])
