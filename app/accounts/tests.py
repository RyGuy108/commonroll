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
        make_user("someone", CRM)  # with no accounts at all, pages go to first-run setup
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


class StaffAccountTests(TestCase):
    def setUp(self):
        self.admin = make_user("boss", ADMIN)
        sign_in(self.client, self.admin)

    def test_list_and_create(self):
        r = self.client.get(reverse("accounts:staff_list"))
        self.assertContains(r, "boss")
        r = self.client.post(reverse("accounts:staff_add"), {
            "username": "lalita", "first_name": "Lalita", "last_name": "Devi", "email": "Lalita@Example.com",
            "roles": [CRM, EVENTS], "password": "temple-temporary-77", "is_active": "on",
        })
        from django.contrib.auth.models import User

        user = User.objects.get(username="lalita")
        self.assertRedirects(r, reverse("accounts:staff_edit", args=[user.pk]))
        self.assertEqual(user.email, "lalita@example.com")
        self.assertEqual(set(user.groups.values_list("name", flat=True)), {CRM, EVENTS})
        self.assertTrue(profile_for(user).must_change_password)
        self.assertTrue(user.check_password("temple-temporary-77"))
        self.assertTrue(AuditLog.objects.filter(summary__contains="lalita").exists())

    def test_weak_temporary_password_refused(self):
        r = self.client.post(reverse("accounts:staff_add"), {"username": "x", "email": "x@example.com", "roles": [CRM], "password": "123", "is_active": "on"})
        self.assertEqual(r.status_code, 200)
        self.assertTrue(r.context["form"].errors["password"])

    def test_edit_roles_and_active(self):
        vol = make_user("vol", CRM)
        r = self.client.post(reverse("accounts:staff_edit", args=[vol.pk]), {
            "first_name": "V", "last_name": "", "email": "vol@example.com", "roles": [FINANCE],
        })
        self.assertRedirects(r, reverse("accounts:staff_list"))
        vol.refresh_from_db()
        self.assertFalse(vol.is_active)
        self.assertEqual(list(vol.groups.values_list("name", flat=True)), [FINANCE])
        log = AuditLog.objects.filter(summary__contains="vol changed").get()
        self.assertEqual(log.changes["roles"], [CRM, FINANCE])

    def test_admin_cannot_lock_self_out(self):
        url = reverse("accounts:staff_edit", args=[self.admin.pk])
        r = self.client.post(url, {"email": "boss@example.com", "roles": [CRM], "is_active": "on"})
        self.assertEqual(r.status_code, 200)
        self.assertIn("roles", r.context["form"].errors)
        r = self.client.post(url, {"email": "boss@example.com", "roles": [ADMIN]})
        self.assertIn("is_active", r.context["form"].errors)
        self.admin.refresh_from_db()
        self.assertTrue(self.admin.is_active)
        self.assertTrue(self.admin.groups.filter(name=ADMIN).exists())

    def test_reset_two_factor(self):
        vol = make_user("vol", CRM)
        profile = profile_for(vol)
        profile.totp_secret = totp.new_secret()
        profile.totp_confirmed = True
        profile.save()
        profile.new_recovery_codes()
        self.client.post(reverse("accounts:staff_reset_2fa", args=[vol.pk]))
        profile.refresh_from_db()
        self.assertEqual((profile.totp_secret, profile.totp_confirmed, profile.recovery_hashes), ("", False, []))
        self.assertTrue(AuditLog.objects.filter(summary__contains="Two-factor sign-in reset").exists())

    def test_set_temporary_password(self):
        vol = make_user("vol", CRM)
        self.client.post(reverse("accounts:staff_set_password", args=[vol.pk]), {"password": "another-temp-pass-9"})
        vol.refresh_from_db()
        self.assertTrue(vol.check_password("another-temp-pass-9"))
        self.assertTrue(profile_for(vol).must_change_password)
        # Not for your own account.
        r = self.client.post(reverse("accounts:staff_set_password", args=[self.admin.pk]), {"password": "another-temp-pass-9"})
        self.assertRedirects(r, reverse("accounts:password_change"))
        self.admin.refresh_from_db()
        self.assertTrue(self.admin.check_password("a-long-test-password"))

    def test_non_admins_get_403(self):
        vol = make_user("vol", CRM)
        for name, role in [("c", CRM), ("e", EVENTS), ("f", FINANCE)]:
            self.client.logout()
            sign_in(self.client, make_user(name, role))
            for url in [reverse("accounts:staff_list"), reverse("accounts:staff_add"), reverse("accounts:staff_edit", args=[vol.pk])]:
                self.assertEqual(self.client.get(url).status_code, 403, url)
            self.assertEqual(self.client.post(reverse("accounts:staff_reset_2fa", args=[vol.pk])).status_code, 403)
            self.assertEqual(self.client.post(reverse("accounts:staff_set_password", args=[vol.pk]), {"password": "x-long-password-1"}).status_code, 403)


@override_settings(REQUIRE_2FA=True)
class MustChangePasswordTests(TestCase):
    def test_temporary_password_forces_a_change_after_two_factor(self):
        user = make_user("new", CRM, password="temple-temporary-77")
        profile = profile_for(user)
        profile.must_change_password = True
        profile.totp_secret = totp.new_secret()
        profile.totp_confirmed = True
        profile.save()
        self.client.post(reverse("accounts:login"), {"username": "new", "password": "temple-temporary-77"})
        # Two-factor comes first.
        self.assertTrue(self.client.get("/people/")["Location"].startswith(reverse("accounts:2fa_verify")))
        self.client.post(reverse("accounts:2fa_verify"), {"code": totp.now_code(profile.totp_secret)})
        r = self.client.get("/people/")
        self.assertRedirects(r, reverse("accounts:password_change"), fetch_redirect_response=False)
        r = self.client.get(reverse("accounts:password_change"))
        self.assertContains(r, "temporary password")
        r = self.client.post(reverse("accounts:password_change"), {
            "old_password": "temple-temporary-77", "new_password1": "my-own-lotus-password", "new_password2": "my-own-lotus-password",
        })
        self.assertEqual(r.status_code, 302)
        self.assertFalse(profile_for(user).must_change_password)
        self.assertEqual(self.client.get("/people/").status_code, 200)
