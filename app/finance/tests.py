import re
from datetime import date
from decimal import Decimal

from django.core.exceptions import ValidationError
from django.db import connection
from django.test import TestCase
from django.test.utils import CaptureQueriesContext
from django.urls import URLPattern, reverse

from accounts.roles import ADMIN, CRM, EVENTS, FINANCE
from core.models import AuditLog, OrgSettings
from core.testing import make_user, sign_in
from people.models import Family, Person

from . import fiscal, giving, urls as finance_urls
from .models import Deposit, Fund, Payment, PaymentLine, Pledge
from .views import pledges_with_given

D = Decimal


class ClosedDepositTests(TestCase):
    def setUp(self):
        self.fund = Fund.objects.create(name="General")
        self.dep = Deposit.objects.create(date=date(2027, 1, 3))
        fam = Family.objects.create(name="Das family")
        self.person = Person.objects.create(first_name="Madhav", family=fam)
        self.pay = Payment.objects.create(deposit=self.dep, date=self.dep.date, person=self.person)
        self.line = PaymentLine.objects.create(payment=self.pay, fund=self.fund, amount=Decimal("51.00"))

    def test_family_filled_from_person(self):
        self.assertEqual(self.pay.family, self.person.family)

    def test_total(self):
        self.assertEqual(self.dep.total, Decimal("51.00"))

    def test_closed_deposit_is_locked(self):
        self.dep.closed = True
        self.dep.save()
        with self.assertRaises(ValidationError):
            Payment.objects.create(deposit=self.dep, date=self.dep.date)
        self.line.amount = Decimal("1")
        with self.assertRaises(ValidationError):
            self.line.save()
        with self.assertRaises(ValidationError):
            self.pay.delete()
        with self.assertRaises(ValidationError):
            self.line.delete()
        self.line.refresh_from_db()
        self.assertEqual(self.line.amount, Decimal("51.00"))


def gift(deposit, amount, fund, person=None, family=None, when=None, nd="0", method="cash", check=""):
    pay = Payment.objects.create(deposit=deposit, date=when or deposit.date, person=person, family=family,
                                 method=method, check_number=check)
    PaymentLine.objects.create(payment=pay, fund=fund, amount=D(amount), non_deductible=D(nd))
    return pay


class FinanceTestCase(TestCase):
    def setUp(self):
        self.user = make_user("fin", FINANCE)
        sign_in(self.client, self.user)
        self.general = Fund.objects.create(name="General", order=0)
        self.building = Fund.objects.create(name="Building", order=1)
        self.meals = Fund.objects.create(name="Festival meal tickets", order=2, deductible=False)
        self.fam = Family.objects.create(name="Sharma family", address1="12 Oak St", city="Round Rock", state="TX", zip_code="78664")
        self.arjun = Person.objects.create(first_name="Arjun", last_name="Sharma", family=self.fam)
        self.meera = Person.objects.create(first_name="Meera", last_name="Sharma", family=self.fam)
        self.solo = Person.objects.create(first_name="Gopal", last_name="Iyer")
        self.dep = Deposit.objects.create(date=date(2027, 1, 3), created_by=self.user)


def entry_data(**over):
    data = {
        "giver_kind": "person", "giver_label": "", "giver_id": "",
        "date": "2027-01-03", "method": "cash", "check_number": "", "comment": "",
        "line-TOTAL_FORMS": "4", "line-INITIAL_FORMS": "0", "line-MIN_NUM_FORMS": "0", "line-MAX_NUM_FORMS": "4",
    }
    for i in range(4):
        data.update({f"line-{i}-fund": "", f"line-{i}-amount": "", f"line-{i}-non_deductible": ""})
    data.update(over)
    return data


class AccessTests(FinanceTestCase):
    def finance_urls(self, pks=None):
        out = []
        for p in finance_urls.urlpatterns:
            self.assertIsInstance(p, URLPattern)
            if p.name.startswith(("gift_aid", "receipt")):
                continue  # one country's pages, closed elsewhere: finance/test_countries.py
            names = re.findall(r"<(?:\w+:)?(\w+)>", str(p.pattern))
            pk = next((v for prefix, v in (pks or {}).items() if p.name.startswith(prefix)), self.dep.pk)
            values = {"pk": pk, "year": 2027, "kind": "family"}
            out.append(reverse(f"finance:{p.name}", kwargs={n: values[n] for n in names}))
        return out

    def test_crm_and_event_coordinators_get_403_everywhere(self):
        urls = self.finance_urls()
        self.assertGreater(len(urls), 25)
        for role in (CRM, EVENTS):
            user = make_user(role.split()[0].lower(), role)
            self.client.logout()
            sign_in(self.client, user)
            for url in urls:
                self.assertEqual(self.client.get(url).status_code, 403, f"{role} GET {url}")
                self.assertEqual(self.client.post(url, {}).status_code, 403, f"{role} POST {url}")
        self.assertEqual(Deposit.objects.count(), 1)

    def test_finance_coordinator_can_open_every_page(self):
        pay = gift(self.dep, "1", self.general, person=self.arjun)
        pledge = Pledge.objects.create(person=self.solo, fund=self.general, fiscal_year=2027, amount=D("10"))
        pks = {"fund": self.general.pk, "pledge": pledge.pk, "payment": pay.pk, "person_": self.arjun.pk,
               "family_": self.fam.pk, "statement_pdf": self.fam.pk}
        for url in self.finance_urls(pks):
            if any(x in url for x in ("/toggle/", "/delete/", "/reopen/", "start-deposit", "/gifts/add/")):
                continue
            r = self.client.get(url)
            self.assertIn(r.status_code, (200, 302), url)

    def test_signed_out_redirects(self):
        self.client.logout()
        r = self.client.get(reverse("finance:home"))
        self.assertEqual(r.status_code, 302)


class HomeAndDepositTests(FinanceTestCase):
    def test_home_shows_open_deposit_and_totals(self):
        gift(self.dep, "51.00", self.general, person=self.arjun)
        r = self.client.get(reverse("finance:home"))
        self.assertContains(r, "Add payment")
        self.assertContains(r, "$51.00")

    def test_start_todays_deposit(self):
        self.dep.closed = True
        self.dep.save()
        r = self.client.get(reverse("finance:home"))
        self.assertContains(r, "Start today's deposit")
        r = self.client.post(reverse("finance:start_deposit"))
        new = Deposit.objects.get(closed=False)
        self.assertRedirects(r, new.get_absolute_url())
        # A second click goes to the same deposit.
        self.client.post(reverse("finance:start_deposit"))
        self.assertEqual(Deposit.objects.filter(closed=False).count(), 1)

    def test_deposit_list_filters_by_year(self):
        Deposit.objects.create(date=date(2026, 5, 1), comment="Old one")
        gift(self.dep, "10.00", self.general)
        gift(self.dep, "15.50", self.building)
        r = self.client.get(reverse("finance:deposits"), {"year": 2027})
        self.assertContains(r, "Jan 3, 2027")
        self.assertNotContains(r, "Old one")
        self.assertContains(r, "$25.50")
        r = self.client.get(reverse("finance:deposits"))
        self.assertContains(r, "Old one")

    def test_create_deposit(self):
        r = self.client.post(reverse("finance:deposit_add"), {"date": "2027-02-07", "kind": "online", "comment": "Card payout"})
        dep = Deposit.objects.get(comment="Card payout")
        self.assertRedirects(r, dep.get_absolute_url())
        self.assertEqual(dep.created_by, self.user)

    def test_deposit_page_queries_stay_low(self):
        for i in range(30):
            pay = gift(self.dep, "11.00", self.general, person=self.arjun if i % 2 else None, family=None if i % 2 else self.fam)
            PaymentLine.objects.create(payment=pay, fund=self.building, amount=D("5"))
        with CaptureQueriesContext(connection) as ctx:
            r = self.client.get(self.dep.get_absolute_url())
        self.assertEqual(r.status_code, 200)
        self.assertLess(len(ctx.captured_queries), 15, "\n".join(q["sql"][:150] for q in ctx.captured_queries))
        self.assertContains(r, "$480.00")

    def test_slip_and_csv(self):
        gift(self.dep, "101.00", self.general, person=self.arjun, method="check", check="4417")
        gift(self.dep, "20.00", self.building, person=self.solo)
        r = self.client.get(reverse("finance:deposit_slip", args=[self.dep.pk]))
        self.assertContains(r, "4417")
        self.assertContains(r, "$121.00")
        self.assertContains(r, "Check")
        r = self.client.get(reverse("finance:deposit_csv", args=[self.dep.pk]))
        self.assertEqual(r["Content-Type"], "text/csv; charset=utf-8")
        body = r.content.decode()
        self.assertIn("Arjun Sharma", body)
        self.assertIn("4417", body)
        self.assertIn("101.00", body)


class PaymentEntryTests(FinanceTestCase):
    def post(self, inline=True, **data):
        headers = {"HTTP_X_INLINE": "1"} if inline else {}
        return self.client.post(reverse("finance:payment_add", args=[self.dep.pk]), entry_data(**data), **headers)

    def test_inline_entry_returns_fragment_and_keeps_date_method_fund(self):
        r = self.post(**{"giver_id": str(self.arjun.pk), "giver_label": f"Arjun Sharma · #{self.arjun.pk}",
                         "date": "2027-01-02", "method": "check", "check_number": "1203",
                         "line-0-fund": str(self.building.pk), "line-0-amount": "251.00"})
        self.assertEqual(r.status_code, 200)
        html = r.content.decode()
        self.assertNotIn("<html", html)
        self.assertIn("Saved", html)
        self.assertIn("$251.00", html)
        pay = Payment.objects.get()
        self.assertEqual(pay.person, self.arjun)
        self.assertEqual(pay.created_by, self.user)
        self.assertEqual(pay.date, date(2027, 1, 2))
        # Next entry: date, method and fund stay; giver, amount and check number are empty; giver box is focused.
        self.assertIn('value="2027-01-02"', html)
        self.assertRegex(html, r'<option value="check" selected>')
        self.assertRegex(html, rf'<option value="{self.building.pk}" selected>')
        self.assertRegex(html, r'name="line-0-amount"(?![^>]*value=)')
        self.assertRegex(html, r'name="check_number"(?![^>]*value=)')
        self.assertRegex(html, r'id="id_giver_label" value=""')
        self.assertIn("autofocus-after", html)

    def test_family_filled_from_person(self):
        self.post(giver_id=str(self.meera.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "21"})
        self.assertEqual(Payment.objects.get().family, self.fam)

    def test_label_with_id_is_enough(self):
        self.post(giver_label=f"Gopal Iyer · #{self.solo.pk}", **{"line-0-fund": str(self.general.pk), "line-0-amount": "5"})
        self.assertEqual(Payment.objects.get().person, self.solo)

    def test_family_and_anonymous_givers(self):
        self.post(giver_kind="family", giver_id=str(self.fam.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "30"})
        self.post(giver_kind="anonymous", **{"line-0-fund": str(self.general.pk), "line-0-amount": "7"})
        fam_gift, anon = Payment.objects.order_by("pk")
        self.assertEqual((fam_gift.family, fam_gift.person), (self.fam, None))
        self.assertEqual((anon.family, anon.person), (None, None))

    def test_split_lines(self):
        r = self.post(giver_id=str(self.arjun.pk), **{
            "line-0-fund": str(self.general.pk), "line-0-amount": "100.10",
            "line-1-fund": str(self.building.pk), "line-1-amount": "50.05", "line-1-non_deductible": "10.00",
            "line-2-fund": str(self.meals.pk), "line-2-amount": "25.00",
            "line-3-fund": str(self.general.pk),  # a fund with no amount is ignored
        })
        self.assertEqual(r.status_code, 200)
        pay = Payment.objects.get()
        lines = list(pay.lines.order_by("pk"))
        self.assertEqual([(ln.fund, ln.amount, ln.non_deductible) for ln in lines], [
            (self.general, D("100.10"), D("0")),
            (self.building, D("50.05"), D("10.00")),
            (self.meals, D("25.00"), D("25.00")),  # fund isn't deductible
        ])
        self.assertEqual(self.dep.total, D("175.15"))
        self.assertContains(r, "$175.15")

    def test_validation_errors_keep_what_was_typed(self):
        cases = [
            ({"giver_id": str(self.arjun.pk), "giver_label": "Arjun Sharma"}, "Enter an amount."),
            ({"giver_id": str(self.arjun.pk), "line-0-fund": str(self.general.pk), "line-0-amount": "0"}, "Amount must be more than zero."),
            ({"giver_id": str(self.arjun.pk), "line-0-fund": str(self.general.pk), "line-0-amount": "-5"}, "Amount must be more than zero."),
            ({"giver_id": str(self.arjun.pk), "line-0-amount": "10"}, "Pick a fund."),
            ({"giver_id": str(self.arjun.pk), "line-0-fund": str(self.general.pk), "line-0-amount": "10", "line-0-non_deductible": "11"},
             "the amount."),
            ({"giver_id": str(self.arjun.pk), "method": "check", "line-0-fund": str(self.general.pk), "line-0-amount": "10"},
             "Enter the check number."),
            ({"giver_label": "Somebody new", "line-0-fund": str(self.general.pk), "line-0-amount": "10"}, "Pick a person from the list"),
        ]
        for data, message in cases:
            r = self.post(comment="kept comment", **data)
            self.assertEqual(r.status_code, 400, data)
            self.assertContains(r, message, status_code=400)
            self.assertContains(r, 'value="kept comment"', status_code=400)
            if data.get("line-0-amount"):
                self.assertContains(r, f'value="{data["line-0-amount"]}"', status_code=400)
        self.assertContains(r, 'value="Somebody new"', status_code=400)
        self.assertFalse(Payment.objects.exists())
        self.assertFalse(PaymentLine.objects.exists())

    def test_without_javascript_redirects(self):
        r = self.post(inline=False, giver_id=str(self.solo.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "9.99"})
        self.assertRedirects(r, self.dep.get_absolute_url())
        r = self.post(inline=False, giver_id=str(self.solo.pk))
        self.assertContains(r, "Enter an amount.", status_code=400)
        self.assertContains(r, "<html", status_code=400)

    def test_edit_and_delete_payment(self):
        pay = gift(self.dep, "10.00", self.general, person=self.arjun)
        url = reverse("finance:payment_edit", args=[pay.pk])
        self.assertContains(self.client.get(url), "Edit gift")
        data = entry_data(giver_id=str(self.solo.pk), **{
            "line-0-fund": str(self.general.pk), "line-0-amount": "12.00",
            "line-1-fund": str(self.building.pk), "line-1-amount": "3.00",
        })
        self.assertRedirects(self.client.post(url, data), self.dep.get_absolute_url())
        pay.refresh_from_db()
        self.assertEqual(pay.person, self.solo)
        self.assertIsNone(pay.family)
        self.assertEqual(self.dep.total, D("15.00"))
        data = entry_data(giver_id=str(self.solo.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "4.00"})
        self.client.post(url, data)
        self.assertEqual(pay.lines.count(), 1)
        self.assertEqual(self.dep.total, D("4.00"))
        self.client.post(reverse("finance:payment_delete", args=[pay.pk]))
        self.assertFalse(Payment.objects.exists())


class CloseReopenTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        self.pay = gift(self.dep, "51.00", self.general, person=self.arjun)

    def close(self):
        r = self.client.get(reverse("finance:deposit_close", args=[self.dep.pk]))
        self.assertContains(r, "$51.00")
        self.client.post(reverse("finance:deposit_close", args=[self.dep.pk]))
        self.dep.refresh_from_db()

    def test_close_locks_through_the_views(self):
        self.close()
        self.assertTrue(self.dep.closed)
        self.assertEqual(self.dep.closed_by, self.user)
        page = self.client.get(self.dep.get_absolute_url())
        self.assertNotContains(page, reverse("finance:payment_edit", args=[self.pay.pk]))
        self.assertNotContains(page, reverse("finance:payment_delete", args=[self.pay.pk]))
        self.assertNotContains(page, "Save gift")
        r = self.client.post(reverse("finance:payment_add", args=[self.dep.pk]),
                             entry_data(giver_id=str(self.arjun.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "5"}),
                             HTTP_X_INLINE="1")
        self.assertEqual(r.status_code, 400)
        edit = reverse("finance:payment_edit", args=[self.pay.pk])
        self.assertRedirects(self.client.get(edit), self.dep.get_absolute_url())
        self.client.post(edit, entry_data(giver_id=str(self.arjun.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": "1"}))
        r = self.client.post(reverse("finance:payment_delete", args=[self.pay.pk]), follow=True)
        self.assertContains(r, "Not deleted")
        self.assertEqual(Payment.objects.count(), 1)
        self.assertEqual(self.dep.total, D("51.00"))
        self.assertTrue(AuditLog.objects.filter(model="finance.deposit", object_id=str(self.dep.pk), action="update").exists())

    def test_reopen_needs_admin(self):
        self.close()
        url = reverse("finance:deposit_reopen", args=[self.dep.pk])
        self.assertNotContains(self.client.get(self.dep.get_absolute_url()), url)
        self.assertEqual(self.client.post(url).status_code, 403)
        self.dep.refresh_from_db()
        self.assertTrue(self.dep.closed)
        admin = make_user("boss", ADMIN)
        self.client.logout()
        sign_in(self.client, admin)
        self.assertContains(self.client.get(self.dep.get_absolute_url()), url)
        self.client.post(url)
        self.dep.refresh_from_db()
        self.assertFalse(self.dep.closed)
        changes = AuditLog.objects.filter(model="finance.deposit", action="update").first().changes
        self.assertEqual(changes["closed"], [True, False])


class FundTests(FinanceTestCase):
    def test_create_edit_hide_delete(self):
        self.client.post(reverse("finance:fund_add"), {"name": "Nitya Seva", "deductible": "on", "active": "on", "order": "5"})
        fund = Fund.objects.get(name="Nitya Seva")
        self.client.post(reverse("finance:fund_edit", args=[fund.pk]), {"name": "Nitya Seva", "description": "Daily worship", "active": "on", "order": "5"})
        fund.refresh_from_db()
        self.assertEqual(fund.description, "Daily worship")
        self.assertFalse(fund.deductible)
        self.client.post(reverse("finance:fund_toggle", args=[fund.pk]))
        fund.refresh_from_db()
        self.assertFalse(fund.active)
        self.client.post(reverse("finance:fund_delete", args=[fund.pk]))
        self.assertFalse(Fund.objects.filter(pk=fund.pk).exists())

    def test_used_fund_cant_be_deleted(self):
        gift(self.dep, "5", self.general)
        r = self.client.post(reverse("finance:fund_delete", args=[self.general.pk]), follow=True)
        self.assertContains(r, "can&#x27;t be deleted")
        self.assertTrue(Fund.objects.filter(pk=self.general.pk).exists())

    def test_hidden_fund_not_offered_for_new_gifts(self):
        self.building.active = False
        self.building.save()
        r = self.client.get(self.dep.get_absolute_url())
        self.assertNotContains(r, f'<option value="{self.building.pk}"')


class FiscalYearTests(TestCase):
    def test_january_start(self):
        self.assertEqual(fiscal.fiscal_year_of(date(2027, 1, 1), 1), 2027)
        self.assertEqual(fiscal.fiscal_year_of(date(2027, 12, 31), 1), 2027)
        self.assertEqual(fiscal.fiscal_range(2027, 1), (date(2027, 1, 1), date(2028, 1, 1)))

    def test_july_start_is_named_by_the_year_it_ends(self):
        self.assertEqual(fiscal.fiscal_year_of(date(2026, 6, 30), 7), 2026)
        self.assertEqual(fiscal.fiscal_year_of(date(2026, 7, 1), 7), 2027)
        self.assertEqual(fiscal.fiscal_year_of(date(2027, 6, 30), 7), 2027)
        self.assertEqual(fiscal.fiscal_range(2027, 7), (date(2026, 7, 1), date(2027, 7, 1)))
        self.assertEqual(fiscal.describe(2027, 7), "Jul 1, 2026 to Jun 30, 2027")

    def test_reads_temple_settings(self):
        s = OrgSettings.load()
        s.fiscal_year_start_month = 4
        s.save()
        self.assertEqual(fiscal.fiscal_year_of(date(2027, 4, 1)), 2028)
        self.assertEqual(fiscal.fiscal_year_of(date(2027, 3, 31)), 2027)


class PledgeTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        s = OrgSettings.load()
        s.fiscal_year_start_month = 7
        s.save()
        early = Deposit.objects.create(date=date(2026, 6, 30))
        late = Deposit.objects.create(date=date(2027, 7, 1))
        # Fiscal year 2027 is Jul 1, 2026 to Jun 30, 2027.
        gift(early, "1000", self.building, person=self.arjun)                      # FY 2026, not counted
        gift(self.dep, "100.25", self.building, person=self.arjun, when=date(2026, 7, 1))  # first day of FY 2027
        gift(self.dep, "50.50", self.building, person=self.arjun)
        gift(self.dep, "75", self.general, person=self.arjun)                     # other fund
        gift(self.dep, "20", self.building, person=self.meera)                   # spouse
        gift(self.dep, "5", self.building, family=self.fam)                      # family only
        gift(late, "999", self.building, person=self.arjun)                        # FY 2028
        self.p_person = Pledge.objects.create(person=self.arjun, family=self.fam, fund=self.building, fiscal_year=2027, amount=D("1200"))
        self.p_family = Pledge.objects.create(family=self.fam, fund=self.building, fiscal_year=2027, amount=D("100"))
        self.p_solo = Pledge.objects.create(person=self.solo, fund=self.building, fiscal_year=2027, amount=D("50"))

    def test_given_so_far(self):
        given = {p.pk: p.given for p in pledges_with_given(Pledge.objects.all(), 2027)}
        self.assertEqual(given[self.p_person.pk], D("150.75"))
        self.assertEqual(given[self.p_family.pk], D("175.75"))
        self.assertEqual(given[self.p_solo.pk], D("0"))

    def test_list_page(self):
        r = self.client.get(reverse("finance:pledges"), {"fy": 2027})
        self.assertContains(r, "$150.75")
        self.assertContains(r, "$1,049.25")  # still to give
        self.assertContains(r, "Met")
        self.assertContains(r, "Jul 1, 2026 to Jun 30, 2027")

    def test_create_edit_delete(self):
        r = self.client.post(reverse("finance:pledge_add"), {
            "giver_kind": "family", "giver_id": str(self.fam.pk), "fund": str(self.general.pk),
            "fiscal_year": "2028", "amount": "600", "frequency": "monthly", "comment": "",
        })
        self.assertEqual(r.status_code, 302)
        p = Pledge.objects.get(fiscal_year=2028)
        self.assertEqual((p.family, p.person, p.amount), (self.fam, None, D("600")))
        r = self.client.post(reverse("finance:pledge_edit", args=[p.pk]), {
            "giver_kind": "person", "giver_id": str(self.solo.pk), "fund": str(self.general.pk),
            "fiscal_year": "2028", "amount": "0", "frequency": "monthly",
        })
        self.assertContains(r, "Amount must be more than zero.")
        r = self.client.post(reverse("finance:pledge_edit", args=[p.pk]), {
            "giver_kind": "person", "giver_id": "", "fund": str(self.general.pk), "fiscal_year": "2028", "amount": "10", "frequency": "once",
        })
        self.assertContains(r, "Pick a person from the list.")
        self.client.post(reverse("finance:pledge_delete", args=[p.pk]))
        self.assertFalse(Pledge.objects.filter(pk=p.pk).exists())


class StatementTests(FinanceTestCase):
    def setUp(self):
        super().setUp()
        dec = Deposit.objects.create(date=date(2026, 12, 27))
        gift(dec, "100.00", self.general, person=self.arjun)
        pay = gift(dec, "60.00", self.building, person=self.meera)
        PaymentLine.objects.create(payment=pay, fund=self.meals, amount=D("40.00"), non_deductible=D("40.00"))
        gift(dec, "25.00", self.general, person=self.solo, nd="5.00")
        gift(dec, "500.00", self.general)  # anonymous, never on a statement
        gift(self.dep, "33.00", self.general, person=self.arjun)  # 2027, not in 2026

    def test_donor_totals_and_deductible(self):
        donors = giving.donors(giving.lines_between(*giving.year_range(2026)))
        by_key = {(d["kind"], d["pk"]): d for d in donors}
        self.assertEqual(set(by_key), {("family", self.fam.pk), ("person", self.solo.pk)})
        fam = by_key[("family", self.fam.pk)]
        self.assertEqual((fam["total"], fam["non_deductible"], fam["deductible"], fam["gifts"]), (D("200.00"), D("40.00"), D("160.00"), 2))
        solo = by_key[("person", self.solo.pk)]
        self.assertEqual((solo["total"], solo["deductible"]), (D("25.00"), D("20.00")))
        self.assertEqual([d["name"] for d in donors], ["Gopal Iyer", "Sharma family"])

    def test_list_and_csv(self):
        r = self.client.get(reverse("finance:statements"), {"year": 2026})
        self.assertContains(r, "Sharma family")
        self.assertContains(r, "$160.00")
        self.assertContains(r, "$225.00 given, $180.00 deductible")
        r = self.client.get(reverse("finance:statements_csv", args=[2026]))
        rows = r.content.decode().splitlines()
        self.assertEqual(len(rows), 3)
        self.assertIn("Sharma family,family,%d,12 Oak St,Round Rock,TX,78664,2,200.00,40.00,160.00" % self.fam.pk, rows)

    def test_pdfs(self):
        s = OrgSettings.load()
        s.tax_id = "12-3456789"
        s.statement_signer = "Temple treasurer"
        s.save()
        for url in [
            reverse("finance:statement_pdf", args=[2026, "family", self.fam.pk]),
            reverse("finance:statement_pdf", args=[2026, "person", self.solo.pk]),
            reverse("finance:statement_pdf", args=[2025, "person", self.solo.pk]),  # no gifts that year
            reverse("finance:statements_pdf", args=[2026]),
        ]:
            r = self.client.get(url)
            self.assertEqual(r.status_code, 200, url)
            self.assertEqual(r["Content-Type"], "application/pdf")
            self.assertTrue(r.content.startswith(b"%PDF"), url)
        self.assertEqual(self.client.get(reverse("finance:statement_pdf", args=[2026, "group", 1])).status_code, 404)

    def test_statement_data_has_address_and_gifts(self):
        from .statements import statement_data

        donors = giving.donors(giving.lines_between(*giving.year_range(2026)))
        data = {d["name"]: d for d in statement_data(2026, donors)}
        fam = data["Sharma family"]
        self.assertEqual(fam["address"], ["12 Oak St", "Round Rock, TX 78664"])
        self.assertEqual(len(fam["gifts"]), 3)
        self.assertEqual(sum(g["amount"] for g in fam["gifts"]), fam["total"])

    def test_giving_history_and_people_links(self):
        r = self.client.get(reverse("finance:person_giving", args=[self.arjun.pk]))
        self.assertContains(r, "$133.00")
        self.assertContains(r, reverse("finance:statement_pdf", args=[2026, "family", self.fam.pk]))
        r = self.client.get(reverse("finance:family_giving", args=[self.fam.pk]))
        self.assertContains(r, "$233.00")
        self.assertContains(r, "Meera Sharma")
        r = self.client.get(self.arjun.get_absolute_url())
        self.assertContains(r, reverse("finance:person_giving", args=[self.arjun.pk]))
        r = self.client.get(self.fam.get_absolute_url())
        self.assertContains(r, reverse("finance:family_giving", args=[self.fam.pk]))


class ReportTests(FinanceTestCase):
    def test_giving_by_fund_and_month(self):
        gift(self.dep, "10.00", self.general)
        gift(Deposit.objects.create(date=date(2027, 2, 7)), "20.00", self.building)
        gift(Deposit.objects.create(date=date(2027, 3, 7)), "99.00", self.building)
        r = self.client.get(reverse("finance:report_funds"), {"start": "2027-01-01", "end": "2027-02-28"})
        self.assertContains(r, "$30.00")
        self.assertContains(r, "Jan 2027")
        self.assertContains(r, "Feb 2027")
        self.assertNotContains(r, "$99.00")
        r = self.client.get(reverse("finance:report_funds"), {"start": "2027-01-01", "end": "2027-02-28", "format": "csv"})
        rows = r.content.decode().splitlines()
        self.assertEqual(rows[0], "month,General,Building,total")
        self.assertEqual(rows[2], "2027-02,0.00,20.00,20.00")
        self.assertEqual(rows[3], "total,10.00,20.00,30.00")

    def test_lapsed_donors(self):
        from django.utils import timezone

        this_fy = fiscal.fiscal_year_of(timezone.localdate())
        last_start, _ = fiscal.fiscal_range(this_fy - 1)
        this_start, _ = fiscal.fiscal_range(this_fy)
        old = Deposit.objects.create(date=last_start)
        new = Deposit.objects.create(date=this_start)
        gift(old, "40", self.general, person=self.solo)
        gift(old, "60", self.general, person=self.arjun)
        gift(new, "5", self.general, person=self.meera)  # family gave again this year
        r = self.client.get(reverse("finance:report_lapsed"))
        self.assertContains(r, "Gopal Iyer")
        self.assertNotContains(r, "Sharma family")
