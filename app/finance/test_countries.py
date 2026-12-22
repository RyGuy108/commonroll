"""What changes with the organization's country: dates, labels, statements,
Canada's official receipts and the United Kingdom's Gift Aid."""
import csv
import io
from datetime import date
from decimal import Decimal as D
from unittest import mock

from django.test import TestCase
from django.urls import reverse

from core.countries import day, profile
from core.models import OrgSettings
from core.templatetags.localdates import localize
from people.models import Family, Person

from . import giftaid, receipts, statements
from .models import Deposit, GiftAidClaim, GiftAidDeclaration, Receipt
from .tests import FinanceTestCase, gift


def country(code, **more):
    org = OrgSettings.load()
    org.country = code
    for k, v in more.items():
        setattr(org, k, v)
    org.save()
    return org


def text_pdf(client, url):
    """The PDF at `url`, written without compression so its words can be read."""
    with mock.patch.object(statements, "COMPRESS", 0):
        r = client.get(url)
    assert r.status_code == 200 and r.content.startswith(b"%PDF"), (url, r.status_code)
    return r.content.decode("latin-1")


class DatesAndLabelsTests(FinanceTestCase):
    def test_date_order(self):
        d = date(2026, 12, 5)
        self.assertEqual(localize("M j, Y"), "j M Y")
        self.assertEqual(localize("l, F j, Y g:i A"), "l, j F Y g:i A")
        self.assertEqual(localize("Y-m-d"), "Y-m-d")
        self.assertEqual((day(d, country=profile("US")), day(d, country=profile("GB"))), ("Dec 5, 2026", "5 Dec 2026"))
        self.assertEqual(day(d, long=True, year=False, country=profile("ZZ")), "5 December")

    def test_screens_follow_the_country(self):
        url = reverse("finance:deposits")
        self.assertContains(self.client.get(url), "Jan 3, 2027")
        country("GB", currency="GBP")
        r = self.client.get(url)
        self.assertContains(r, "3 Jan 2027")
        self.assertNotContains(r, "Jan 3, 2027")
        self.assertEqual(str(self.dep), "Deposit 3 Jan 2027")

    def test_address_and_tax_labels(self):
        from accounts.roles import ADMIN
        from core.testing import make_user, sign_in

        sign_in(self.client, make_user("boss", ADMIN))
        r = self.client.get(reverse("people:edit_family", args=[self.fam.pk]))
        self.assertContains(r, ">ZIP")
        self.assertContains(self.client.get(reverse("core:settings")), ">EIN<")
        country("GB")
        r = self.client.get(reverse("people:edit_family", args=[self.fam.pk]))
        self.assertContains(r, ">Postcode")
        self.assertContains(r, ">County")
        self.assertContains(self.client.get(reverse("core:settings")), ">Charity number<")
        self.assertEqual(Family.objects.create(name="New").country, "GB")

    def test_setup_starts_with_the_countrys_statement_note(self):
        self.assertIn("No goods or services", profile("US").statement_note)
        self.assertEqual(profile("GB").statement_note, "")


class StatementWordingTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        self.dep26 = Deposit.objects.create(date=date(2026, 6, 7), created_by=self.user)
        gift(self.dep26, "100", self.general, person=self.arjun)
        gift(self.dep26, "40", self.meals, person=self.meera, nd="15")
        self.url = reverse("finance:statement_pdf", args=[2026, "family", self.fam.pk])

    def test_united_states(self):
        country("US", tax_id="12-3456789")
        pdf = text_pdf(self.client, self.url)
        for words in ["Giving statement for 2026", "Tax-deductible total", "Not deductible", "EIN 12-3456789",
                      "Jun 7, 2026", "$125.00"]:
            self.assertIn(words, pdf)
        self.assertIn("612", pdf.split("/MediaBox")[1][:30])  # US letter

    def test_united_kingdom(self):
        country("GB", currency="GBP", tax_id="1234567", statement_note="")
        GiftAidDeclaration.objects.create(person=self.arjun, made_on=date(2026, 1, 1))
        pdf = text_pdf(self.client, self.url)
        for words in ["Statement of donations for 2026", "Charity number 1234567", "7 Jun 2026", "Value received",
                      "Gift Aid: \\243100.00"]:
            self.assertIn(words, pdf)
        for words in ["Tax-deductible", "EIN", "tax-exempt"]:
            self.assertNotIn(words, pdf)
        self.assertIn("595", pdf.split("/MediaBox")[1][:30])  # A4

    def test_other_countries_get_plain_wording(self):
        country("ZZ", tax_id="NPO-77", statement_note="Thank you.")
        pdf = text_pdf(self.client, self.url)
        self.assertIn("Registration number NPO-77", pdf)
        self.assertIn("Thank you.", pdf)
        self.assertNotIn("Tax-deductible", pdf)
        self.assertNotIn("Gift Aid", pdf)


class CanadaReceiptTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        self.org = country("CA", currency="CAD", tax_id="12345 6789 RR0001", address="1 Main St", city="Ottawa",
                           state="ON", statement_signer="Dana Lee, Treasurer")
        self.dep26 = Deposit.objects.create(date=date(2026, 6, 7), created_by=self.user)
        gift(self.dep26, "100", self.general, person=self.arjun)
        gift(self.dep26, "50", self.building, person=self.meera, nd="20")
        gift(self.dep26, "30", self.meals, person=self.meera, nd="27")  # advantage over 80%: can't be receipted
        gift(self.dep26, "75", self.general, person=self.solo)          # no address on file
        self.list_url = reverse("finance:statements") + "?year=2026"

    def issue(self, **data):
        return self.client.post(reverse("finance:receipts_issue", args=[2026]), data, follow=True)

    def test_issue_print_and_keep_numbers(self):
        r = self.client.get(self.list_url)
        self.assertContains(r, "Official donation receipts for 2026")
        self.assertContains(r, "Issue 2 receipts")
        self.assertContains(r, "Not issued")
        r = self.issue()
        self.assertContains(r, "Issued 1 receipt, numbers 000001 to 000001.")
        self.assertContains(r, "No receipt for Gopal Iyer: add a home address first.")
        rec = Receipt.objects.get()
        self.assertEqual((rec.number, rec.year, rec.family, rec.donor_name), (1, 2026, self.fam, "Arjun Sharma and Meera Sharma"))
        self.assertEqual((rec.total, rec.advantage, rec.eligible), (D("150.00"), D("20.00"), D("130.00")))
        self.assertEqual((rec.issued_at, rec.donor_address), ("Ottawa", "12 Oak St\nRound Rock, TX 78664"))
        pdf = text_pdf(self.client, reverse("finance:statement_pdf", args=[2026, "family", self.fam.pk]))
        for words in ["Official donation receipt for income tax purposes", "Receipt number 000001",
                      "Charity registration number 12345 6789 RR0001", "1 Main St", "at Ottawa", "Gifts received in 2026",
                      "Arjun Sharma and Meera Sharma", "12 Oak St", "$150.00", "Advantage", "$20.00",
                      "Eligible amount of gift for tax purposes", "$130.00", "Dana Lee, Treasurer", "Authorized signature",
                      "Canada Revenue Agency: canada.ca/charities-giving"]:
            self.assertIn(words, pdf, words)
        self.assertNotIn("$30.00", pdf)
        # Issuing again changes nothing, and the number is stable.
        self.assertContains(self.issue(), "No receipt for Gopal Iyer")
        self.assertEqual(Receipt.objects.count(), 1)
        self.assertTrue(self.client.get(reverse("finance:statements_pdf", args=[2026])).content.startswith(b"%PDF"))

    def test_reissue_cancels_and_replaces(self):
        self.issue()
        gift(self.dep26, "25", self.general, person=self.arjun)
        r = self.client.get(self.list_url)
        self.assertContains(r, "gifts changed")
        self.assertContains(r, "Reissue")
        self.issue(donor=f"family-{self.fam.pk}")
        old, new = Receipt.objects.order_by("number")
        self.assertEqual((old.cancelled, new.cancelled, new.replaces, new.number, new.total), (True, False, old, 2, D("175.00")))
        self.assertIn("This receipt replaces receipt number 000001", text_pdf(self.client, reverse("finance:receipt_pdf", args=[2])))
        cancelled = text_pdf(self.client, reverse("finance:receipt_pdf", args=[1]))
        self.assertIn("CANCELLED: replaced by receipt number 000002", cancelled)
        self.assertIn("$150.00", cancelled)

    def test_details_needed_first(self):
        self.org.tax_id = ""
        self.org.save()
        self.assertContains(self.issue(), "charity registration number in Settings first")
        self.assertFalse(Receipt.objects.exists())
        r = self.client.get(reverse("finance:statement_pdf", args=[2026, "family", self.fam.pk]), follow=True)
        self.assertContains(r, "No receipt has been issued")

    def test_receipts_are_only_for_canada(self):
        self.issue()
        country("US")
        self.assertEqual(self.issue().status_code, 404)
        self.assertEqual(self.client.get(reverse("finance:receipt_pdf", args=[1])).status_code, 404)
        self.assertNotContains(self.client.get(self.list_url), "Official donation receipts")
        self.assertEqual(receipts.CRA, "Canada Revenue Agency: canada.ca/charities-giving")


class GiftAidTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        country("GB", currency="GBP", tax_id="1234567")
        self.fam.address1, self.fam.zip_code = "12a High Street", "sw1a1aa"
        self.fam.save()
        self.dep26 = Deposit.objects.create(date=date(2026, 6, 7), created_by=self.user)
        self.g1 = gift(self.dep26, "100", self.general, person=self.arjun)
        self.g2 = gift(self.dep26, "20", self.general, person=self.arjun, when=date(2026, 9, 1))
        gift(self.dep26, "40", self.general, person=self.meera)             # no declaration
        gift(self.dep26, "30", self.meals, person=self.arjun, nd="10")      # something received in return
        gift(self.dep26, "60", self.general, person=self.solo)              # declared, but no address
        gift(self.dep26, "15", self.general, family=self.fam)               # no named person

    def declare(self, person, **more):
        return GiftAidDeclaration.objects.create(person=person, made_on=date(2026, 6, 1), **more)

    def test_what_a_declaration_covers(self):
        d = self.declare(self.arjun)
        self.assertTrue(d.covers_date(date(2022, 6, 1)) and d.covers_date(date(2030, 1, 1)))
        self.assertFalse(d.covers_date(date(2022, 5, 31)))
        d.cancelled_on = date(2026, 8, 1)
        self.assertTrue(d.covers_date(date(2026, 7, 31)))
        self.assertFalse(d.covers_date(date(2026, 8, 1)))
        future = GiftAidDeclaration(made_on=date(2026, 6, 1), covers="future")
        self.assertEqual((future.covers_date(date(2026, 5, 31)), future.covers_date(date(2026, 6, 1))), (False, True))
        single = GiftAidDeclaration(made_on=date(2026, 6, 1), covers="single")
        self.assertEqual((single.covers_date(date(2026, 6, 1)), single.covers_date(date(2026, 6, 2))), (True, False))
        leap = GiftAidDeclaration(made_on=date(2104, 2, 29))  # 2100 is not a leap year
        self.assertEqual((leap.covers_date(date(2100, 2, 28)), leap.covers_date(date(2100, 2, 27))), (True, False))

    def test_helpers(self):
        self.assertEqual([giftaid.house(a) for a in ["12a High Street", "Flat 3 The Mews", "Rose Cottage, Mill Lane", ""]],
                         ["12a", "Flat 3", "Rose Cottage, Mill Lane", ""])
        self.assertEqual([giftaid.postcode(p) for p in ["sw1a1aa", "M1 1AE", " s19 2bd "]], ["SW1A 1AA", "M1 1AE", "S19 2BD"])

    def test_record_and_cancel_a_declaration(self):
        url = reverse("finance:gift_aid_declare", args=[self.arjun.pk])
        self.assertContains(self.client.get(url), "Gift Aid declaration")
        r = self.client.post(url, {"made_on": "2026-06-01", "covers": "all", "method": "written", "note": "Form in the red folder"})
        self.assertRedirects(r, reverse("finance:person_giving", args=[self.arjun.pk]))
        d = GiftAidDeclaration.objects.get()
        self.assertEqual((d.person, d.covers, d.note), (self.arjun, "all", "Form in the red folder"))
        r = self.client.get(reverse("finance:person_giving", args=[self.arjun.pk]))
        self.assertContains(r, "Form in the red folder")
        self.client.post(url, {"cancel": d.pk})
        d.refresh_from_db()
        self.assertIsNotNone(d.cancelled_on)

    def test_claim_and_schedule(self):
        self.declare(self.arjun)
        self.declare(self.solo)
        r = self.client.get(reverse("finance:gift_aid"), {"start": "2026-01-01", "end": "2026-12-31"})
        self.assertContains(r, "\u00a3120.00")
        self.assertContains(r, "2 gifts from 1 donor")
        self.assertContains(r, "\u00a330.00")  # the Gift Aid on 120
        self.assertContains(r, "No home address and postcode on file")
        self.assertContains(r, "Gopal Iyer")
        r = self.client.post(reverse("finance:gift_aid_start"), {"start": "2026-01-01", "end": "2026-12-31"})
        claim = GiftAidClaim.objects.get()
        self.assertRedirects(r, claim.get_absolute_url())
        self.assertEqual((claim.total, claim.lines.count()), (D("120.00"), 2))
        rows = list(csv.reader(io.StringIO(self.client.get(reverse("finance:gift_aid_schedule", args=[claim.pk])).content.decode())))
        self.assertEqual(rows[0], giftaid.SCHEDULE_HEADER)
        self.assertEqual(rows[1:], [["", "Arjun", "Sharma", "12a", "SW1A 1AA", "", "", "01/09/26", "120.00"]])
        self.assertContains(self.client.get(claim.get_absolute_url()), "SW1A 1AA")
        # Claimed gifts are never offered again.
        self.assertEqual(giftaid.review(date(2026, 1, 1), date(2026, 12, 31))[0], [])
        r = self.client.post(reverse("finance:gift_aid_start"), {"start": "2026-01-01", "end": "2026-12-31"}, follow=True)
        self.assertContains(r, "No gifts are ready to claim")
        # A note for the HMRC reference; deleting a claim frees its gifts.
        self.client.post(claim.get_absolute_url(), {"note": "Ref ABC123"})
        claim.refresh_from_db()
        self.assertEqual(claim.note, "Ref ABC123")
        self.client.post(claim.get_absolute_url(), {"delete": "1"})
        self.assertEqual(len(giftaid.review(date(2026, 1, 1), date(2026, 12, 31))[0]), 2)

    def test_claims_work_in_closed_deposits(self):
        self.declare(self.arjun)
        self.dep26.closed = True
        self.dep26.save()
        claim = giftaid.start_claim(date(2026, 1, 1), date(2026, 12, 31), self.user)
        self.assertEqual(claim.total, D("120.00"))
        self.g1.refresh_from_db()
        self.assertEqual(self.g1.total, D("100.00"))

    def test_gift_aid_is_only_for_the_united_kingdom(self):
        country("US")
        for name, args in [("gift_aid", []), ("gift_aid_declare", [self.arjun.pk])]:
            self.assertEqual(self.client.get(reverse(f"finance:{name}", args=args)).status_code, 404)
        self.assertNotContains(self.client.get(reverse("finance:home")), "Gift Aid")
        self.assertNotContains(self.client.get(reverse("finance:person_giving", args=[self.arjun.pk])), "Gift Aid")
