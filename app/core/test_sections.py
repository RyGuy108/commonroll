from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, FINANCE, has
from events.models import Event
from finance.models import Deposit, Fund, Pledge
from people.models import Person

from . import sections
from .models import AuditLog, OrgSettings
from .testing import make_user, settings_form_data, sign_in

PNG = b"\x89PNG\r\n\x1a\n" + b"\x00" * 40
SVG = b'<?xml version="1.0"?>\n<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'


def turn_off(*keys):
    org = OrgSettings.load()
    org.sections_off = list(keys)
    org.save()


class SectionTests(TestCase):
    def setUp(self):
        self.admin = make_user("admin", ADMIN)
        sign_in(self.client, self.admin)
        from django.utils import timezone

        self.event = Event.objects.create(title="Open day", starts_at=timezone.now())
        self.person = Person.objects.create(first_name="Asha", last_name="Rao")

    def test_everything_is_on_by_default(self):
        r = self.client.get("/")
        for url in [reverse("events:checkin"), reverse("finance:home"), reverse("comms:compose")]:
            self.assertContains(r, f'href="{url}"')
            self.assertIn(self.client.get(url).status_code, (200, 302))
        self.assertContains(self.client.get(reverse("finance:home")), reverse("finance:pledges"))

    def test_giving_off_hides_menus_and_closes_pages(self):
        Fund.objects.create(name="General")
        turn_off("giving")
        r = self.client.get("/")
        self.assertNotContains(r, reverse("finance:home"))
        self.assertNotContains(r, "Open deposits")
        for name in ["home", "funds", "deposits", "pledges", "statements", "report_funds"]:
            self.assertEqual(self.client.get(reverse(f"finance:{name}")).status_code, 404, name)
        self.assertEqual(self.client.post(reverse("finance:start_deposit")).status_code, 404)
        self.assertFalse(Deposit.objects.exists())
        self.assertFalse(has(self.admin, "finance"))
        self.assertNotContains(self.client.get(self.person.get_absolute_url()), "Giving history")
        # Records are kept, and the pages come back when the section does.
        turn_off()
        self.assertEqual(self.client.get(reverse("finance:funds")).status_code, 200)
        self.assertTrue(Fund.objects.filter(name="General").exists())

    def test_pledges_off_keeps_the_rest_of_giving(self):
        fund = Fund.objects.create(name="General")
        Pledge.objects.create(person=self.person, fund=fund, fiscal_year=2027, amount=100)
        turn_off("pledges")
        r = self.client.get(reverse("finance:home"))
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, reverse("finance:pledges"))
        for url in [reverse("finance:pledges"), reverse("finance:pledge_add")]:
            self.assertEqual(self.client.get(url).status_code, 404)
        self.assertEqual(self.client.get(reverse("finance:funds")).status_code, 200)
        self.assertEqual(Pledge.objects.count(), 1)

    def test_checkin_off_keeps_events(self):
        turn_off("checkin")
        self.assertNotContains(self.client.get("/"), reverse("events:checkin"))
        self.assertEqual(self.client.get(reverse("events:checkin")).status_code, 404)
        self.assertEqual(self.client.get(reverse("events:checkin", args=[self.event.pk])).status_code, 404)
        self.assertEqual(self.client.post(reverse("events:checkin_add", args=[self.event.pk]), {"person": self.person.pk}).status_code, 404)
        r = self.client.get(self.event.get_absolute_url())
        self.assertEqual(r.status_code, 200)
        self.assertNotContains(r, "/check-in/")
        self.assertEqual(self.client.get(reverse("events:list")).status_code, 200)

    def test_email_off(self):
        turn_off("email")
        self.assertNotContains(self.client.get("/"), reverse("comms:compose"))
        for name in ["compose", "history"]:
            self.assertEqual(self.client.get(reverse(f"comms:{name}")).status_code, 404)

    def test_finance_coordinator_with_giving_off_sees_no_giving(self):
        turn_off("giving")
        sign_in(self.client, make_user("fin", FINANCE))
        self.assertNotContains(self.client.get("/"), reverse("finance:home"))
        self.assertEqual(self.client.get(reverse("finance:home")).status_code, 404)

    def test_admin_switches_sections_in_settings(self):
        org = OrgSettings.load()
        r = self.client.post(reverse("core:settings"), settings_form_data(org, sections_on=["checkin", "giving"]))
        self.assertRedirects(r, reverse("core:settings"))
        org = OrgSettings.load()
        self.assertEqual(org.sections_off, ["pledges", "online", "email"])
        self.assertTrue(AuditLog.objects.filter(summary="Settings changed", changes__has_key="sections_off").exists())
        r = self.client.get(reverse("core:settings"))
        self.assertContains(r, 'value="giving" id="id_sections_on_1" checked')
        self.assertNotContains(r, 'value="email" id="id_sections_on_4" checked')

    def test_unknown_keys_are_ignored(self):
        turn_off("no-such-section")
        self.assertFalse(sections.off_keys() & {s.key for s in sections.all_sections() if s.default_on})
        self.assertEqual(self.client.get(reverse("finance:home")).status_code, 200)


class LogoTests(TestCase):
    def setUp(self):
        self.admin = make_user("admin", ADMIN)
        sign_in(self.client, self.admin)

    def upload(self, name, data, **more):
        from django.core.files.uploadedfile import SimpleUploadedFile

        data_ = settings_form_data(OrgSettings.load(), **more)
        if data is not None:
            data_["logo"] = SimpleUploadedFile(name, data)
        return self.client.post(reverse("core:settings"), data_)

    def test_default_mark_until_one_is_uploaded(self):
        self.assertContains(self.client.get("/"), f'{reverse("core:logo")}?v=d7b1e2b')
        r = self.client.get(reverse("core:logo"))
        self.assertEqual((r.status_code, r["Content-Type"]), (200, "image/svg+xml"))
        self.assertIn(b"#7b1e2b", r.content)
        org = OrgSettings.load()
        org.accent_color = "#1d4ed8"
        org.save()
        self.assertIn(b"#1d4ed8", self.client.get(reverse("core:logo")).content)  # the mark follows the colour
        self.assertContains(self.client.get("/"), "?v=d1d4ed8")

    def test_upload_show_and_remove(self):
        self.assertRedirects(self.upload("logo.png", PNG), reverse("core:settings"))
        org = OrgSettings.load()
        self.assertEqual(org.logo_version, 1)
        self.assertContains(self.client.get("/"), f'{reverse("core:logo")}?v=1')
        self.client.logout()  # the sign-in page shows it too
        r = self.client.get(org.logo_url)
        self.assertEqual((r.status_code, r["Content-Type"], r.content), (200, "image/png", PNG))
        self.assertIn("immutable", r["Cache-Control"])
        sign_in(self.client, self.admin)
        self.upload(None, None, remove_logo=True)
        self.assertEqual(OrgSettings.load().logo_version, 0)
        self.assertEqual(self.client.get(reverse("core:logo"))["Content-Type"], "image/svg+xml")  # back to the plain mark

    def test_svg_is_served_sandboxed(self):
        self.upload("logo.svg", SVG)
        r = self.client.get(reverse("core:logo"))
        self.assertEqual(r["Content-Type"], "image/svg+xml")
        self.assertIn("sandbox", r["Content-Security-Policy"])
        self.assertEqual(r["X-Content-Type-Options"], "nosniff")

    def test_other_files_and_big_files_are_refused(self):
        r = self.upload("logo.png", b"<html><script>alert(1)</script></html>")
        self.assertContains(r, "Use a PNG, JPEG, WebP or SVG image.")
        r = self.upload("big.png", PNG + b"\x00" * (512 * 1024))
        self.assertContains(r, "larger than 512 KB")
        self.assertEqual(OrgSettings.load().logo_version, 0)
