from django.core import mail
from django.test import TestCase, override_settings
from django.urls import reverse

from accounts.roles import CRM, EVENTS, FINANCE
from core.models import OrgSettings
from core.testing import make_user, sign_in
from groups.models import Membership, Group
from people.models import Person

from .models import EmailMessage, EmailRecipient


@override_settings(EMAIL_BACKEND="django.core.mail.backends.locmem.EmailBackend", DEFAULT_FROM_EMAIL="Temple <crm@example.org>")
class EmailTests(TestCase):
    def setUp(self):
        sign_in(self.client, make_user("crm", CRM))
        t = OrgSettings.load()
        t.email = "office@example.org"
        t.save()
        self.group = Group.objects.create(name="Kirtan team")
        self.ok1 = Person.objects.create(first_name="Radha", email="radha@example.com", email_ok=True)
        self.ok2 = Person.objects.create(first_name="Gopal", email="Gopal@Example.com", email_ok=True)
        self.no_ok = Person.objects.create(first_name="Meera", email="meera@example.com", email_ok=False)
        self.no_addr = Person.objects.create(first_name="Arjun", email_ok=True)
        self.outsider = Person.objects.create(first_name="Sita", email="sita@example.com", email_ok=True)
        for p in (self.ok1, self.ok2, self.no_ok, self.no_addr):
            Membership.objects.create(group=self.group, person=p)

    def data(self, **extra):
        d = {"audience": "group", "group": self.group.pk, "status": "", "subject": "Kirtan Friday", "body": "Hare Krishna.\nSee you at 7."}
        d.update(extra)
        return d

    def test_preview_lists_skipped_and_sends_nothing(self):
        r = self.client.get(reverse("comms:compose"), {"group": self.group.pk})
        self.assertEqual(r.status_code, 200)
        r = self.client.post(reverse("comms:compose"), self.data(action="preview"))
        self.assertContains(r, "Send to 2 people")
        self.assertContains(r, "No email address")
        self.assertContains(r, "Not marked Email OK")
        self.assertContains(r, "Meera")
        self.assertEqual(len(mail.outbox), 0)
        self.assertFalse(EmailMessage.objects.exists())

    def test_send_one_message_per_email_ok_person(self):
        r = self.client.post(reverse("comms:compose"), self.data(action="send"))
        msg = EmailMessage.objects.get()
        self.assertRedirects(r, reverse("comms:detail", args=[msg.pk]))
        self.assertEqual(len(mail.outbox), 2)
        to = sorted(m.to[0] for m in mail.outbox)
        self.assertEqual(to, ["gopal@example.com", "radha@example.com"])
        for m in mail.outbox:
            self.assertEqual(len(m.to), 1)
            self.assertEqual(m.cc, [])
            self.assertEqual(m.bcc, [])
            self.assertEqual(m.from_email, "Temple <crm@example.org>")
            self.assertEqual(m.reply_to, ["office@example.org"])
            self.assertIn("agreed to receive email", m.body)
            self.assertIn("See you at 7.", m.body)
        self.assertEqual(msg.audience, "Kirtan team group")
        self.assertEqual(set(EmailRecipient.objects.values_list("person", flat=True)), {self.ok1.pk, self.ok2.pk})
        self.assertFalse(EmailRecipient.objects.filter(status="failed").exists())
        r = self.client.get(reverse("comms:history"))
        self.assertContains(r, "Kirtan Friday")
        r = self.client.get(reverse("comms:detail", args=[msg.pk]))
        self.assertContains(r, "radha@example.com")

    def test_the_form_marks_which_list_goes_with_which_audience(self):
        """app.css hides the list that doesn't match the chosen audience by these names."""
        body = self.client.get(reverse("comms:compose")).content.decode()
        self.assertIn('class="audience"', body)
        self.assertLess(body.index('class="pick-group"'), body.index('id="id_group"'))
        self.assertLess(body.index('class="pick-status"'), body.index('id="id_status"'))

    def test_everyone_and_status_audiences(self):
        self.client.post(reverse("comms:compose"), self.data(audience="everyone", group="", action="send"))
        self.assertEqual(len(mail.outbox), 3)  # ok1, ok2, outsider
        mail.outbox.clear()
        self.outsider.status = "member"
        self.outsider.save()
        self.client.post(reverse("comms:compose"), self.data(audience="status", group="", status="member", action="send"))
        self.assertEqual([m.to for m in mail.outbox], [["sita@example.com"]])

    def test_shared_address_gets_one_copy(self):
        Person.objects.create(first_name="Twin", email="radha@example.com", email_ok=True)
        self.client.post(reverse("comms:compose"), self.data(audience="everyone", group="", action="send"))
        self.assertEqual(sorted(m.to[0] for m in mail.outbox).count("radha@example.com"), 1)

    def test_failed_send_is_logged(self):
        from unittest import mock

        with mock.patch("django.core.mail.EmailMessage.send", side_effect=OSError("mailbox full")):
            self.client.post(reverse("comms:compose"), self.data(action="send"))
        self.assertEqual(EmailRecipient.objects.filter(status="failed").count(), 2)
        self.assertIn("mailbox full", EmailRecipient.objects.first().error)

    def test_nothing_sent_when_no_one_can_receive(self):
        r = self.client.post(reverse("comms:compose"), self.data(audience="status", group="", status="inactive", action="send"))
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(mail.outbox), 0)

    def test_permissions(self):
        self.client.logout()
        sign_in(self.client, make_user("ev", EVENTS))
        self.assertEqual(self.client.get(reverse("comms:compose")).status_code, 200)
        self.client.logout()
        sign_in(self.client, make_user("fin", FINANCE))
        self.assertEqual(self.client.get(reverse("comms:compose")).status_code, 403)
        self.assertEqual(self.client.post(reverse("comms:compose"), self.data(action="send")).status_code, 403)
        self.assertEqual(self.client.get(reverse("comms:history")).status_code, 403)
        self.assertEqual(len(mail.outbox), 0)
