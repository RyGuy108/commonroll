from datetime import date, time, timedelta

from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from accounts.roles import ADMIN, CRM, EVENTS, FINANCE
from core.testing import make_user, sign_in
from groups.models import Membership, Group
from people.models import Family, Person

from .forms import local_dt
from .models import Attendance, Event, EventType
from .views import _results

INLINE = {"X-Inline": "1"}


class EventTestCase(TestCase):
    def setUp(self):
        self.vol = make_user("vol", EVENTS)
        sign_in(self.client, self.vol)
        self.today = timezone.localdate()
        self.feast = EventType.objects.create(name="Sunday Feast", default_start=time(17, 30), default_minutes=150)

    def event_today(self, **kw):
        kw.setdefault("title", "Sunday Feast")
        kw.setdefault("starts_at", local_dt(self.today, time(17, 30)))
        return Event.objects.create(**kw)


class EventCrudTests(EventTestCase):
    def test_type_and_date_fill_start_end_and_title(self):
        r = self.client.post(reverse("events:add"), {"event_type": self.feast.pk, "title": "", "date": "2027-01-10", "location": "Temple"})
        e = Event.objects.get()
        self.assertRedirects(r, e.get_absolute_url())
        self.assertEqual(e.title, "Sunday Feast")
        self.assertEqual(timezone.localtime(e.starts_at).replace(tzinfo=None).isoformat(), "2027-01-10T17:30:00")
        self.assertEqual(e.ends_at - e.starts_at, timedelta(minutes=150))

    def test_explicit_times_edit_and_cancel(self):
        self.client.post(reverse("events:add"), {"title": "Gaura Purnima", "date": "2027-03-22", "start_time": "18:00", "end_time": "21:30", "headcount": "", "location": "Temple"})
        e = Event.objects.get()
        self.assertEqual(timezone.localtime(e.ends_at).hour, 21)
        r = self.client.post(reverse("events:edit", args=[e.pk]), {"title": "Gaura Purnima festival", "date": "2027-03-22", "start_time": "18:00", "end_time": "21:30", "headcount": "340", "location": "Temple"})
        self.assertRedirects(r, e.get_absolute_url())
        e.refresh_from_db()
        self.assertEqual((e.title, e.headcount), ("Gaura Purnima festival", 340))
        self.client.post(reverse("events:cancel", args=[e.pk]))
        e.refresh_from_db()
        self.assertTrue(e.cancelled)
        self.client.post(reverse("events:cancel", args=[e.pk]), {"restore": "1"})
        e.refresh_from_db()
        self.assertFalse(e.cancelled)

    def test_title_needed_without_type(self):
        r = self.client.post(reverse("events:add"), {"title": "", "date": "2027-01-10", "location": "Temple"})
        self.assertEqual(r.status_code, 200)
        self.assertContains(r, "Enter a title or pick a type.")

    def test_edit_form_shows_local_times(self):
        e = self.event_today()
        r = self.client.get(reverse("events:edit", args=[e.pk]))
        self.assertContains(r, 'value="17:30"')

    def test_list_upcoming_and_past(self):
        self.event_today(title="Today feast")
        Event.objects.create(title="Last week", starts_at=local_dt(self.today - timedelta(days=7), time(10)))
        r = self.client.get(reverse("events:list"))
        self.assertContains(r, "Today feast")
        self.assertNotContains(r, "Last week")
        r = self.client.get(reverse("events:list"), {"when": "past"})
        self.assertContains(r, "Last week")
        self.assertNotContains(r, "Today feast")

    def test_event_types_page(self):
        r = self.client.post(reverse("events:types"), {"name": "Festival", "default_start": "18:00", "default_minutes": "240"})
        self.assertRedirects(r, reverse("events:types"))
        fest = EventType.objects.get(name="Festival")
        self.client.post(reverse("events:type_edit", args=[fest.pk]), {"name": "Festival", "default_start": "17:00", "default_minutes": "240"})
        fest.refresh_from_db()
        self.assertEqual(fest.default_start, time(17))
        self.event_today(event_type=self.feast)
        self.client.post(reverse("events:type_delete", args=[self.feast.pk]))
        self.assertTrue(EventType.objects.filter(pk=self.feast.pk).exists())  # used
        self.client.post(reverse("events:type_delete", args=[fest.pk]))
        self.assertFalse(EventType.objects.filter(pk=fest.pk).exists())

    def test_detail_csv_and_remove_checkin(self):
        e = self.event_today(headcount=120)
        p = Person.objects.create(first_name="Arjun", last_name="Sharma", first_visit=self.today)
        a = Attendance.objects.create(event=e, person=p, checked_in_by=self.vol)
        r = self.client.get(e.get_absolute_url())
        self.assertContains(r, "Arjun Sharma")
        self.assertContains(r, "First visit")
        self.assertContains(r, "120")
        r = self.client.get(reverse("events:attendance_csv", args=[e.pk]))
        self.assertIn("Arjun,Sharma", r.content.decode())
        self.assertIn("vol", r.content.decode())
        self.client.post(reverse("events:attendance_remove", args=[e.pk, a.pk]))
        self.assertFalse(Attendance.objects.exists())


class CalendarTests(EventTestCase):
    def test_month_boundaries_in_local_time(self):
        Event.objects.create(title="Late January kirtan", starts_at=local_dt(date(2027, 1, 31), time(23, 30)))
        Event.objects.create(title="Early February kirtan", starts_at=local_dt(date(2027, 2, 1), time(0, 30)))
        Event.objects.create(title="New Year program", starts_at=local_dt(date(2027, 1, 1), time(0, 0)))
        r = self.client.get(reverse("events:calendar"), {"month": "2027-01"})
        self.assertContains(r, "January 2027")
        self.assertContains(r, "Late January kirtan")
        self.assertContains(r, "New Year program")
        self.assertNotContains(r, "Early February kirtan")
        self.assertEqual(r.context["prev"], "2026-12")
        self.assertEqual(r.context["next"], "2027-02")
        r = self.client.get(reverse("events:calendar"), {"month": "2027-02"})
        self.assertContains(r, "Early February kirtan")
        self.assertNotContains(r, "Late January kirtan")
        r = self.client.get(reverse("events:calendar"), {"month": "2027-12"})
        self.assertEqual(r.context["next"], "2028-01")

    def test_bad_month_shows_this_month(self):
        r = self.client.get(reverse("events:calendar"), {"month": "nonsense"})
        self.assertEqual(r.status_code, 200)
        self.assertEqual(r.context["month"], self.today.replace(day=1))


class CheckinTodayTests(EventTestCase):
    def test_one_event_opens_directly(self):
        e = self.event_today()
        self.assertRedirects(self.client.get(reverse("events:checkin")), reverse("events:checkin", args=[e.pk]))

    def test_several_events_let_the_volunteer_pick(self):
        a = self.event_today(title="Morning program", starts_at=local_dt(self.today, time(7)))
        b = self.event_today(title="Evening arati")
        r = self.client.get(reverse("events:checkin"))
        self.assertContains(r, reverse("events:checkin", args=[a.pk]))
        self.assertContains(r, reverse("events:checkin", args=[b.pk]))

    def test_none_offers_one_tap_start(self):
        r = self.client.get(reverse("events:checkin"))
        self.assertContains(r, "Start Sunday Feast")
        r = self.client.post(reverse("events:checkin_start"), {"type": self.feast.pk})
        e = Event.objects.get()
        self.assertRedirects(r, reverse("events:checkin", args=[e.pk]))
        self.assertEqual(timezone.localtime(e.starts_at).date(), self.today)
        self.assertEqual(e.event_type, self.feast)


class CheckinTests(EventTestCase):
    def setUp(self):
        super().setUp()
        self.e = self.event_today()
        self.fam = Family.objects.create(name="Sharma family")
        self.arjun = Person.objects.create(first_name="Arjun", last_name="Sharma", family=self.fam, mobile="(512) 555-0101", email="arjun@example.com")
        self.meera = Person.objects.create(first_name="Meera", last_name="Sharma", family=self.fam)
        self.ishaan = Person.objects.create(first_name="Ishaan", last_name="Sharma", family=self.fam)
        self.gopal = Person.objects.create(first_name="Gopal", last_name="Iyer")

    def url(self, name):
        return reverse(f"events:{name}", args=[self.e.pk])

    def test_search_is_one_query_and_limited(self):
        for i in range(20):
            Person.objects.create(first_name=f"Radha{i}", last_name="Devi")
        Attendance.objects.create(event=self.e, person=self.arjun)
        with self.assertNumQueries(1):
            found = _results(self.e, "sharma")
        self.assertEqual({p.first_name for p in found}, {"Arjun", "Meera", "Ishaan"})
        self.assertTrue(all(p.family_size == 3 for p in found))
        self.assertEqual([bool(p.checked_at) for p in found if p.first_name == "Arjun"], [True])
        with self.assertNumQueries(1):
            self.assertEqual(len(_results(self.e, "radha")), 15)

    def test_search_fragment_by_name_and_phone(self):
        r = self.client.get(self.url("checkin_search"), {"q": "5550101"}, headers=INLINE)
        self.assertNotContains(r, "<html")
        self.assertContains(r, "Arjun Sharma")
        self.assertContains(r, "Check in household (3)")
        self.assertNotContains(r, "Gopal")

    def test_check_in_from_search_result(self):
        r = self.client.post(self.url("checkin_add"), {"person": self.gopal.pk}, headers=INLINE)
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, "<html")
        self.assertContains(r, "Checked in Gopal Iyer.")
        a = Attendance.objects.get()
        self.assertEqual((a.person, a.checked_in_by), (self.gopal, self.vol))
        r = self.client.get(self.url("checkin_search"), {"q": "gopal"})
        self.assertContains(r, "Checked in")
        self.assertContains(r, "Undo")

    def test_duplicate_check_in_is_a_no_op(self):
        self.client.post(self.url("checkin_add"), {"person": self.gopal.pk}, headers=INLINE)
        r = self.client.post(self.url("checkin_add"), {"person": self.gopal.pk}, headers=INLINE)
        self.assertContains(r, "already checked in")
        self.assertEqual(Attendance.objects.count(), 1)

    def test_undo(self):
        self.client.post(self.url("checkin_add"), {"person": self.gopal.pk}, headers=INLINE)
        r = self.client.post(self.url("checkin_undo"), {"person": self.gopal.pk}, headers=INLINE)
        self.assertNotContains(r, "<html")
        self.assertContains(r, "Undid Gopal Iyer")
        self.assertFalse(Attendance.objects.exists())

    def test_family_check_in(self):
        Attendance.objects.create(event=self.e, person=self.meera)
        r = self.client.post(self.url("checkin_add"), {"person": self.arjun.pk, "family": "1"}, headers=INLINE)
        self.assertContains(r, "Checked in Arjun Sharma and Ishaan Sharma.")
        self.assertEqual(set(self.e.attendance.values_list("person__first_name", flat=True)), {"Arjun", "Meera", "Ishaan"})

    def test_walk_in_creates_person_and_attendance(self):
        r = self.client.post(self.url("walkin"), {"first_name": "Lakshmi", "last_name": "Rao", "mobile": "512-555-0177", "email": "LAKSHMI@example.com", "email_ok": "on"}, headers=INLINE)
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, "<html")
        self.assertContains(r, "data-refresh-board")
        p = Person.objects.get(first_name="Lakshmi")
        self.assertEqual((p.status, p.contact_source, p.first_visit), ("guest", "check-in", self.today))
        self.assertEqual((p.mobile, p.email, p.email_ok, p.text_ok), ("(512) 555-0177", "lakshmi@example.com", True, False))
        self.assertTrue(Attendance.objects.filter(event=self.e, person=p).exists())
        r = self.client.get(self.url("checkin_board"), headers=INLINE)
        self.assertContains(r, "Lakshmi Rao")
        self.assertEqual(r.context["first_timers"], 1)

    def test_walk_in_warns_about_existing_email_or_phone(self):
        r = self.client.post(self.url("walkin"), {"first_name": "A", "mobile": "5125550101"}, headers=INLINE)
        self.assertEqual(r.status_code, 400)
        self.assertContains(r, "already on file", status_code=400)
        self.assertContains(r, "Check in Arjun", status_code=400)
        self.assertEqual(Person.objects.count(), 4)
        # Check in the match instead.
        r = self.client.post(self.url("checkin_add"), {"person": self.arjun.pk, "back": "walkin"}, headers=INLINE)
        self.assertContains(r, "data-refresh-board")
        self.assertContains(r, "Add and check in")
        self.assertTrue(Attendance.objects.filter(person=self.arjun).exists())
        # Or add them as new after all.
        self.client.post(self.url("walkin"), {"first_name": "A", "email": "arjun@example.com", "confirm_new": "1"}, headers=INLINE)
        self.assertEqual(Person.objects.count(), 5)

    def test_walk_in_needs_first_name(self):
        r = self.client.post(self.url("walkin"), {"first_name": " "}, headers=INLINE)
        self.assertEqual(r.status_code, 400)
        self.assertFalse(Attendance.objects.exists())

    def test_group_roster_on_check_in_page(self):
        g = Group.objects.create(name="Gita class", kind="class")
        Membership.objects.create(group=g, person=self.gopal)
        Membership.objects.create(group=g, person=self.meera)
        self.e.group = g
        self.e.save()
        Attendance.objects.create(event=self.e, person=self.meera)
        r = self.client.get(self.url("checkin"))
        self.assertContains(r, "Gita class")
        self.assertEqual(r.context["roster_count"], 1)
        self.assertEqual([(p.first_name, bool(at)) for p, at in r.context["roster"]], [("Gopal", False), ("Meera", True)])

    def test_check_in_page_query_count(self):
        for p in [self.arjun, self.meera, self.ishaan, self.gopal]:
            Attendance.objects.create(event=self.e, person=p, checked_in_by=self.vol)
        from core.models import OrgSettings

        OrgSettings.load()  # a new install makes its settings row on first use
        with self.assertNumQueries(10):
            r = self.client.get(self.url("checkin"), {"q": "sharma"})
        self.assertEqual(r.context["count"], 4)

    def test_without_js_check_in_redirects_back(self):
        r = self.client.post(self.url("checkin_add"), {"person": self.gopal.pk})
        self.assertRedirects(r, self.url("checkin"))


class CheckinPermissionTests(EventTestCase):
    def test_finance_gets_403_on_check_in_and_editing(self):
        e = self.event_today()
        p = Person.objects.create(first_name="Gopal")
        sign_in(self.client, make_user("fin", FINANCE))
        self.assertEqual(self.client.get(reverse("events:list")).status_code, 200)
        self.assertEqual(self.client.get(e.get_absolute_url()).status_code, 200)
        self.assertEqual(self.client.get(reverse("events:calendar")).status_code, 200)
        gets = [reverse("events:checkin"), reverse("events:checkin", args=[e.pk]), reverse("events:checkin_search", args=[e.pk]),
                reverse("events:add"), reverse("events:edit", args=[e.pk]), reverse("events:types")]
        for url in gets:
            self.assertEqual(self.client.get(url).status_code, 403, url)
        posts = [
            (reverse("events:checkin_add", args=[e.pk]), {"person": p.pk}),
            (reverse("events:checkin_undo", args=[e.pk]), {"person": p.pk}),
            (reverse("events:walkin", args=[e.pk]), {"first_name": "X"}),
            (reverse("events:checkin_start"), {"title": "X"}),
            (reverse("events:cancel", args=[e.pk]), {}),
            (reverse("events:edit", args=[e.pk]), {"title": "X", "date": "2027-01-01"}),
        ]
        for url, data in posts:
            self.assertEqual(self.client.post(url, data, headers=INLINE).status_code, 403, url)
        self.assertFalse(Attendance.objects.exists())
        self.assertEqual(Event.objects.count(), 1)
        self.assertFalse(Event.objects.get().cancelled)

    def test_crm_and_admin_can_check_in(self):
        e = self.event_today()
        p = Person.objects.create(first_name="Gopal")
        for i, role in enumerate([CRM, ADMIN]):
            sign_in(self.client, make_user(f"u{i}", role))
            self.assertEqual(self.client.get(reverse("events:checkin", args=[e.pk])).status_code, 200)
        self.client.post(reverse("events:checkin_add", args=[e.pk]), {"person": p.pk}, headers=INLINE)
        self.assertTrue(Attendance.objects.exists())


class BadInputTests(EventTestCase):
    def test_bad_person_id_is_404(self):
        e = self.event_today()
        r = self.client.post(reverse("events:checkin_add", args=[e.pk]), {"person": "abc"}, headers=INLINE)
        self.assertEqual(r.status_code, 404)
