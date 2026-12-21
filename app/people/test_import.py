from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, CRM
from core.testing import make_user, sign_in

from . import importer
from .models import Family, ImportBatch, Person


def parse(text, source="google-sheets"):
    rows, _ = importer.parse(text.encode("utf-8"), source)
    return importer.match_existing(rows)


class ParseTests(TestCase):
    def test_header_variants(self):
        rows = parse("Full Name,E-mail Address,WhatsApp Number,Email Consent,Messaging Consent,City,Zip\n"
                     "Radha Devi Dasi,RADHA@Example.com,512.555.0100,Confirmed,yes,Round Rock,78681\n")
        r = rows[0]
        self.assertEqual((r["first_name"], r["last_name"]), ("Radha Devi", "Dasi"))
        self.assertEqual(r["email"], "radha@example.com")
        self.assertEqual(r["mobile"], "(512) 555-0100")
        self.assertEqual((r["email_consent"], r["text_consent"]), ("yes", "yes"))
        self.assertEqual((r["city"], r["zip_code"]), ("Round Rock", "78681"))
        rows = parse("First Name,Last Name,Email,Mobile Phone,Subscription Status\nGopal,Iyer,g@example.com,,unsubscribed\n", "email-list")
        self.assertEqual((rows[0]["first_name"], rows[0]["last_name"], rows[0]["email_consent"]), ("Gopal", "Iyer", "no"))

    def test_unusable_files(self):
        with self.assertRaises(importer.ImportError_):
            importer.parse(b"Email\nx@example.com\n", "other")
        with self.assertRaises(importer.ImportError_):
            importer.parse(b"Name,City\nX,Y\n", "other")
        with self.assertRaises(importer.ImportError_):
            importer.parse(b"", "other")

    def test_in_file_duplicates_merge(self):
        rows = parse("Name,Email,Phone,Email Consent\n"
                     "Meera Shah,meera@example.com,,yes\n"
                     "Meera Shah,,(512) 555-0199,\n"
                     "M Shah,MEERA@example.com,5125550199,\n"
                     "Arjun Rao,arjun@example.com,,\n")
        self.assertEqual(len(rows), 2)
        meera = rows[0]
        self.assertEqual(meera["lines"], [2, 3, 4])
        self.assertEqual(meera["mobile"], "(512) 555-0199")
        self.assertEqual(meera["email_consent"], "yes")
        self.assertIn("3 rows in the file merged", meera["flags"][0])

    def test_conflicting_consent_inside_file_sets_nothing(self):
        rows = parse("Name,Email,Email Consent\nA B,a@example.com,yes\nA B,a@example.com,no\n")
        self.assertEqual(rows[0]["email_consent"], "")
        self.assertTrue(any("disagree" in f for f in rows[0]["flags"]))

    def test_generic_consent_is_flagged_not_used(self):
        rows = parse("Name,Email,Phone,Consent\nSita Ram,sita@example.com,5125550111,Yes\n")
        r = rows[0]
        self.assertEqual((r["email_consent"], r["text_consent"]), ("", ""))
        self.assertTrue(any("general Consent column" in f for f in r["flags"]))

    def test_whatsapp_membership_is_not_consent(self):
        rows = parse("Name,WhatsApp Number\nHari Das,5125550123\n", "whatsapp")
        self.assertEqual(rows[0]["text_consent"], "")
        self.assertTrue(any("WhatsApp group" in f for f in rows[0]["flags"]))

    def test_match_existing_and_skip(self):
        by_email = Person.objects.create(first_name="Arjun", last_name="Sharma", email="arjun@example.com")
        by_phone = Person.objects.create(first_name="Priya", mobile="(512) 555-0122")
        rows = parse("Name,Email,Phone\n"
                     "Arjun S,ARJUN@example.com,\n"
                     "Priya Patel,,1-512-555-0122\n"
                     "New Person,new@example.com,\n"
                     ",nobody@example.com,\n"
                     "No Contact,,\n")
        self.assertEqual([r["suggested"] for r in rows], ["update", "update", "new", "skip", "skip"])
        self.assertEqual(rows[0]["match"]["id"], by_email.pk)
        self.assertEqual(rows[1]["match"], {"id": by_phone.pk, "name": "Priya", "by": "phone"})
        self.assertEqual(importer.allowed_actions(rows[3]), ["skip"])
        self.assertEqual(importer.allowed_actions(rows[0]), ["update", "new", "skip"])


class ImportScreenTests(TestCase):
    def setUp(self):
        sign_in(self.client, make_user("boss", ADMIN))

    def upload(self, text, source="google-sheets"):
        f = SimpleUploadedFile("contacts.csv", text.encode("utf-8"), content_type="text/csv")
        r = self.client.post(reverse("people:import"), {"file": f, "source": source})
        batch = ImportBatch.objects.latest("pk")
        self.assertRedirects(r, reverse("people:import_review", args=[batch.pk]))
        return batch

    def test_commit_fills_blanks_without_overwriting(self):
        fam = Family.objects.create(name="Sharma family", city="Austin")
        existing = Person.objects.create(first_name="Arjun", last_name="Sharma", email="arjun@example.com", family=fam,
                                         contact_source="hand", text_ok=True)
        batch = self.upload("First Name,Last Name,Email,Mobile Phone,Email Consent,WhatsApp Consent,Address,City\n"
                            "Arjun,Different,arjun@example.com,512-555-0100,Confirmed,no,1 Main St,Round Rock\n"
                            "Kavya,Nair,kavya@example.com,,yes,,22 Oak Ln,Round Rock\n"
                            "Lone,Row,,,,,,\n")
        self.assertEqual(Person.objects.count(), 1)  # nothing saved before review
        r = self.client.get(reverse("people:import_review", args=[batch.pk]))
        self.assertContains(r, "Update match")
        self.assertContains(r, "Arjun Sharma")
        r = self.client.post(reverse("people:import_review", args=[batch.pk]), {"action": "commit"})
        self.assertRedirects(r, reverse("people:import_review", args=[batch.pk]))

        existing.refresh_from_db()
        self.assertEqual(existing.last_name, "Sharma")  # not overwritten
        self.assertEqual(existing.mobile, "(512) 555-0100")  # blank filled
        self.assertTrue(existing.email_ok)  # file said yes
        self.assertTrue(existing.text_ok)  # file said no, but consent is never turned off
        self.assertEqual(existing.contact_source, "hand")
        fam.refresh_from_db()
        self.assertEqual((fam.city, fam.address1), ("Austin", "1 Main St"))

        kavya = Person.objects.get(first_name="Kavya")
        self.assertEqual((kavya.status, kavya.contact_source, kavya.email_ok, kavya.text_ok, kavya.photo_ok),
                         ("guest", "google-sheets", True, False, False))
        self.assertEqual(kavya.family.address1, "22 Oak Ln")
        self.assertFalse(Person.objects.filter(first_name="Lone").exists())

        batch.refresh_from_db()
        self.assertEqual(batch.state, "done")
        self.assertEqual({k: batch.result[k] for k in ("created", "updated", "skipped", "families")},
                         {"created": 1, "updated": 1, "skipped": 1, "families": 1})
        # Can't import twice.
        self.client.post(reverse("people:import_review", args=[batch.pk]), {"action": "commit"})
        self.assertEqual(Person.objects.filter(first_name="Kavya").count(), 1)

    def test_admin_choice_per_row(self):
        Person.objects.create(first_name="Arjun", email="arjun@example.com")
        batch = self.upload("Name,Email\nArjun Two,arjun@example.com\nKavya Nair,kavya@example.com\n")
        rows = {r["first_name"]: r["i"] for r in batch.rows}
        self.client.post(reverse("people:import_review", args=[batch.pk]),
                         {"action": "commit", f"row-{rows['Arjun']}": "new", f"row-{rows['Kavya']}": "skip"})
        self.assertEqual(Person.objects.filter(first_name="Arjun").count(), 2)
        self.assertFalse(Person.objects.filter(first_name="Kavya").exists())

    def test_discard(self):
        batch = self.upload("Name,Email\nKavya Nair,kavya@example.com\n")
        r = self.client.post(reverse("people:import_review", args=[batch.pk]), {"action": "discard"})
        self.assertRedirects(r, reverse("people:import"))
        batch.refresh_from_db()
        self.assertEqual(batch.state, "discarded")
        self.assertFalse(Person.objects.exists())

    def test_bad_file_shows_error(self):
        f = SimpleUploadedFile("contacts.csv", b"City\nAustin\n", content_type="text/csv")
        r = self.client.post(reverse("people:import"), {"file": f, "source": "other"})
        self.assertContains(r, "No name column found")
        self.assertFalse(ImportBatch.objects.exists())

    def test_only_admins(self):
        self.client.logout()
        sign_in(self.client, make_user("crm", CRM))
        self.assertEqual(self.client.get(reverse("people:import")).status_code, 403)
        batch = ImportBatch.objects.create(filename="x.csv", rows=[])
        self.assertEqual(self.client.post(reverse("people:import_review", args=[batch.pk]), {"action": "commit"}).status_code, 403)
