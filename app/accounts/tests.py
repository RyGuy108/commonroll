from django.test import TestCase, override_settings
from django.urls import reverse

from core.models import AuditLog
from core.testing import make_user, sign_in

from . import totp
from .models import profile_for
from .roles import ADMIN, CRM, EVENTS, FINANCE, capabilities


class TotpTests(TestCase):
    def test_known_vector(self):
        # RFC 6238 test secret "12345678901234567890", time 59 -> 287082 (6 digits).
        import base64

        secret = base64.b32encode(b"12345678901234567890").decode()
        self.assertEqual(totp.now_code(secret, at=59), "287082")
        self.assertIsNotNone(totp.verify(secret, "287082", at=59))
        self.assertIsNone(totp.verify(secret, "000000", at=59))
        self.assertIsNone(totp.verify(secret, "abc", at=59))


class RoleTests(TestCase):
    def test_capabilities_by_role(self):
        crm = capabilities(make_user("c", CRM))
        self.assertTrue(crm.edit_people and crm.notes and crm.email)
        self.assertFalse(crm.finance or crm.delete or crm.admin)
        fin = capabilities(make_user("f", FINANCE))
        self.assertTrue(fin.finance)
        self.assertFalse(fin.edit_people or fin.notes)
        ev = capabilities(make_user("e", EVENTS))
        self.assertTrue(ev.checkin and ev.edit_people)
        self.assertFalse(ev.notes)
        adm = capabilities(make_user("a", ADMIN))
        self.assertTrue(adm.admin and adm.finance and adm.delete)

    def test_no_role_sees_little(self):
        self.assertEqual(list(capabilities(make_user("n"))), [])


@override_settings(REQUIRE_2FA=True)
class SignInTests(TestCase):
    def test_pages_need_sign_in(self):
        r = self.client.get("/people/")
        self.assertRedirects(r, "/accounts/login/?next=/people/", fetch_redirect_response=False)

    def test_login_then_enrol_then_verify(self):
        user = make_user("v", CRM)
        r = self.client.post(reverse("accounts:login"), {"username": "v", "password": "a-long-test-password"})
        self.assertEqual(r.status_code, 302)
        # Not enrolled yet: every page sends the user to set-up.
        r = self.client.get("/people/")
        self.assertTrue(r["Location"].startswith(reverse("accounts:2fa_setup")))
        self.client.get(reverse("accounts:2fa_setup"))
        profile = profile_for(user)
        profile.refresh_from_db()
        r = self.client.post(reverse("accounts:2fa_setup"), {"code": totp.now_code(profile.totp_secret)})
        self.assertContains(r, "Save your recovery codes")
        self.assertEqual(self.client.get("/people/").status_code, 200)
        self.assertTrue(AuditLog.objects.filter(summary__contains="two-factor").exists())

        # A new session must verify; a used code can't be replayed.
        self.client.logout()
        self.client.post(reverse("accounts:login"), {"username": "v", "password": "a-long-test-password"})
        self.assertTrue(self.client.get("/people/")["Location"].startswith(reverse("accounts:2fa_verify")))
        profile.refresh_from_db()
        r = self.client.post(reverse("accounts:2fa_verify"), {"code": totp.now_code(profile.totp_secret)})
        self.assertContains(r, "Check the time on your phone")  # same 30-second step as enrolment
        profile.totp_last_step -= 5
        profile.save()
        r = self.client.post(reverse("accounts:2fa_verify"), {"code": totp.now_code(profile.totp_secret)})
        self.assertEqual(r.status_code, 302)
        self.assertEqual(self.client.get("/people/").status_code, 200)

    def test_recovery_code_works_once(self):
        user = make_user("r", CRM)
        profile = profile_for(user)
        profile.totp_secret = totp.new_secret()
        profile.totp_confirmed = True
        profile.save()
        codes = profile.new_recovery_codes()
        self.client.post(reverse("accounts:login"), {"username": "r", "password": "a-long-test-password"})
        r = self.client.post(reverse("accounts:2fa_verify"), {"code": codes[0]})
        self.assertEqual(r.status_code, 302)
        self.client.logout()
        self.client.post(reverse("accounts:login"), {"username": "r", "password": "a-long-test-password"})
        r = self.client.post(reverse("accounts:2fa_verify"), {"code": codes[0]})
        self.assertEqual(r.status_code, 200)

    def test_next_cannot_leave_site(self):
        user = make_user("x", CRM)
        sign_in(self.client, user)
        profile = profile_for(user)
        profile.totp_secret = totp.new_secret()
        profile.totp_confirmed = True
        profile.save()
        session = self.client.session
        session["two_factor_ok"] = False
        session.save()
        r = self.client.post(
            reverse("accounts:2fa_verify") + "?next=https://evil.example/",
            {"code": totp.now_code(profile.totp_secret), "next": "https://evil.example/"},
        )
        self.assertEqual(r["Location"], "/")
