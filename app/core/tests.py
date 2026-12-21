from django.test import TestCase

from accounts.roles import CRM, FINANCE
from people.models import Person

from .models import AuditLog
from .testing import make_user, sign_in


class AuditTests(TestCase):
    def test_changes_are_logged_with_actor(self):
        user = make_user("c", CRM)
        sign_in(self.client, user)
        p = Person.objects.create(first_name="Radha", last_name="Das")
        self.client.post(f"/people/{p.pk}/contact/", {"email": "radha@example.com", "mobile": "512 555 0100", "email_ok": "on"})
        log = AuditLog.objects.filter(model="people.person", object_id=str(p.pk), action="update").get()
        self.assertEqual(log.actor, user)
        self.assertEqual(log.changes["email"], ["", "radha@example.com"])
        self.assertEqual(log.changes["mobile"], ["", "(512) 555-0100"])


class TodayTests(TestCase):
    def test_today_page_for_each_role(self):
        for name, role in [("c", CRM), ("f", FINANCE)]:
            sign_in(self.client, make_user(name, role))
            r = self.client.get("/")
            self.assertEqual(r.status_code, 200)
            if role == FINANCE:
                self.assertContains(r, "Open deposits")
            else:
                self.assertNotContains(r, "Open deposits")
            self.client.logout()

    def test_health(self):
        self.assertEqual(self.client.get("/healthz").content, b"ok")
