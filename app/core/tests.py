from django.test import TestCase
from django.urls import reverse

from accounts.roles import CRM, FINANCE
from people.models import Person

from .models import AuditLog
from .testing import make_user, settings_form_data, sign_in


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


class AdminAreaTests(TestCase):
    def setUp(self):
        from accounts.roles import ADMIN

        self.admin = make_user("boss", ADMIN)
        sign_in(self.client, self.admin)

    def test_admin_pages_render(self):
        for name in ["admin_home", "temple_settings", "custom_fields", "custom_field_add", "audit_log"]:
            self.assertEqual(self.client.get(reverse(f"core:{name}")).status_code, 200, name)

    def test_non_admins_get_403(self):
        from accounts.roles import EVENTS

        for name, role in [("c", CRM), ("e", EVENTS), ("f", FINANCE)]:
            self.client.logout()
            sign_in(self.client, make_user(name, role))
            for url in ["admin_home", "temple_settings", "custom_fields", "custom_field_add", "audit_log"]:
                self.assertEqual(self.client.get(reverse(f"core:{url}")).status_code, 403, url)
            self.assertEqual(self.client.post(reverse("core:temple_settings"), {"name": "X"}).status_code, 403)
            self.assertEqual(self.client.get(reverse("people:import")).status_code, 403)

    def test_temple_settings_saved_and_logged(self):
        from .models import TempleSettings

        data = settings_form_data(TempleSettings.load())
        data.update({"name": "ISKCON of Round Rock", "address": "4305 Sam Bass Road", "city": "Round Rock", "state": "TX",
                     "zip_code": "78681", "phone": "", "email": "office@example.org", "tax_id": "12-3456789",
                     "fiscal_year_start_month": 1, "statement_note": "Thank you.", "statement_signer": "Treasurer"})
        r = self.client.post(reverse("core:temple_settings"), data)
        self.assertRedirects(r, reverse("core:temple_settings"))
        t = TempleSettings.load()
        self.assertEqual((t.email, t.tax_id), ("office@example.org", "12-3456789"))
        log = AuditLog.objects.get(summary="Settings changed")
        self.assertEqual(log.changes["tax_id"], ["", "12-3456789"])

    def test_custom_fields_create_edit_deactivate(self):
        from people.models import CustomField

        r = self.client.post(reverse("core:custom_field_add"), {"applies_to": "person", "label": "Home temple", "key": "home_temple",
                                                                "kind": "text", "choices": "", "order": 1, "active": "on"})
        self.assertRedirects(r, reverse("core:custom_fields"))
        cf = CustomField.objects.get()
        r = self.client.post(reverse("core:custom_field_add"), {"applies_to": "person", "label": "Again", "key": "home_temple", "kind": "text", "order": 0})
        self.assertIn("key", r.context["form"].errors)
        r = self.client.post(reverse("core:custom_field_add"), {"applies_to": "person", "label": "Diet", "key": "diet", "kind": "choice", "choices": "", "order": 0})
        self.assertIn("choices", r.context["form"].errors)
        # The short name can't change once made.
        self.client.post(reverse("core:custom_field_edit", args=[cf.pk]), {"applies_to": "family", "label": "Home temple (city)",
                                                                            "key": "changed", "kind": "text", "order": 2, "active": "on"})
        cf.refresh_from_db()
        self.assertEqual((cf.label, cf.key, cf.applies_to), ("Home temple (city)", "home_temple", "person"))
        self.client.post(reverse("core:custom_field_edit", args=[cf.pk]), {"deactivate": "1"})
        cf.refresh_from_db()
        self.assertFalse(cf.active)

    def test_audit_log_filters_and_shows_old_and_new(self):
        p = Person.objects.create(first_name="Radha", last_name="Das")
        p.email = "radha@example.com"
        p.save()
        r = self.client.get(reverse("core:audit_log"), {"model": "people.person", "action": "update"})
        self.assertEqual(r.context["page"].paginator.count, 1)
        self.assertContains(r, "<ins>radha@example.com</ins>", html=True)
        r = self.client.get(reverse("core:audit_log"), {"action": "create"})
        self.assertContains(r, "Radha")
        r = self.client.get(reverse("core:audit_log"), {"start": "2000-01-01", "end": "2000-01-02"})
        self.assertEqual(r.context["page"].paginator.count, 0)
        r = self.client.get(reverse("core:audit_log"), {"user": self.admin.pk})
        self.assertEqual(r.status_code, 200)


class BackupTests(TestCase):
    def test_backup_then_restore_into_empty_database(self):
        import gzip
        import json
        import os
        import tempfile
        from datetime import date
        from decimal import Decimal

        from django.contrib.auth.models import User
        from django.core.management import CommandError, call_command
        from django.db import connection

        from accounts.roles import ADMIN
        from finance.models import Deposit, Fund, Payment, PaymentLine
        from groups.models import Membership, TempleGroup
        from people.models import Family

        admin = make_user("boss", ADMIN)
        fam = Family.objects.create(name="Sharma family", city="Round Rock")
        p = Person.objects.create(first_name="Arjun", last_name="Sharma", family=fam, email="arjun@example.com", email_ok=True)
        g = TempleGroup.objects.create(name="Kirtan team")
        Membership.objects.create(group=g, person=p, role="Lead")
        fund = Fund.objects.create(name="Building")
        dep = Deposit.objects.create(date=date(2026, 12, 1), created_by=admin)
        pay = Payment.objects.create(deposit=dep, person=p, date=date(2026, 12, 1))
        PaymentLine.objects.create(payment=pay, fund=fund, amount=Decimal("108.00"))

        with tempfile.TemporaryDirectory() as folder:
            call_command("backup", dir=folder, stdout=open(os.devnull, "w"))
            files = os.listdir(folder)
            self.assertEqual(len(files), 1)
            self.assertRegex(files[0], r"^crm-\d{8}-\d{4}\.json\.gz$")
            path = os.path.join(folder, files[0])
            with gzip.open(path, "rt") as fh:
                models = {row["model"] for row in json.load(fh)}
            self.assertIn("people.person", models)
            self.assertIn("auth.user", models)
            self.assertFalse(models & {"sessions.session", "contenttypes.contenttype", "auth.permission", "admin.logentry"})

            with self.assertRaises(CommandError):
                call_command("restore", path, stdout=open(os.devnull, "w"))

            # Empty the database the way a fresh server would be, then restore.
            for model in (PaymentLine, Payment, Deposit, Fund, Membership, TempleGroup, AuditLog):
                model.objects.all().delete()
            Person.objects.all().delete()
            Family.objects.all().delete()
            User.objects.all().delete()
            self.assertFalse(Person.objects.exists())
            call_command("restore", path, stdout=open(os.devnull, "w"))

        p2 = Person.objects.get()
        self.assertEqual((p2.first_name, p2.email, p2.email_ok, p2.family.name), ("Arjun", "arjun@example.com", True, "Sharma family"))
        self.assertEqual(Membership.objects.get().role, "Lead")
        self.assertEqual(PaymentLine.objects.get().amount, Decimal("108.00"))
        boss = User.objects.get(username="boss")
        self.assertTrue(boss.groups.filter(name=ADMIN).exists())
        self.assertTrue(boss.check_password("a-long-test-password"))
        self.assertTrue(connection.is_usable())
