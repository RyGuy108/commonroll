"""Guards on the pages that were slow at size: the number of queries must not grow with the data."""
from datetime import date
from decimal import Decimal as D

from django.core.management import call_command
from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN
from finance.models import Deposit, Fund, Payment, PaymentLine, Pledge
from people.models import Family, Person

from .models import OrgSettings
from .testing import make_user, sign_in


class SpeedTests(TestCase):
    def setUp(self):
        OrgSettings.load()
        sign_in(self.client, make_user("admin", ADMIN))
        self.fund = Fund.objects.create(name="General")
        self.fam = Family.objects.create(name="Rao household", city="Riverton")
        self.people = [Person.objects.create(first_name=n, last_name="Rao", family=self.fam, email_ok=n != "Ben")
                       for n in ("Asha", "Ben")]

    def gifts(self, deposits, each):
        for i in range(deposits):
            dep = Deposit.objects.create(date=date(2026, 1, 1 + i))
            for _ in range(each):
                pay = Payment.objects.create(deposit=dep, date=dep.date, person=self.people[0], family=self.fam)
                PaymentLine.objects.create(payment=pay, fund=self.fund, amount=D("10"))

    def count(self, url):
        self.client.get(url)
        with self.assertNumQueries(self.queries(url)):
            self.client.get(url)

    def queries(self, url):
        from django.db import connection
        from django.test.utils import CaptureQueriesContext

        with CaptureQueriesContext(connection) as q:
            self.assertEqual(self.client.get(url).status_code, 200)
        return len(q)

    def test_queries_do_not_grow_with_the_data(self):
        self.gifts(2, 2)
        urls = [reverse(n) for n in ("finance:funds", "finance:deposits", "finance:home", "reports:directory")]
        urls += [reverse("reports:people_csv"), reverse("reports:families_csv")]
        before = {u: self.queries(u) for u in urls}
        self.gifts(6, 5)
        for i in range(30):
            fam = Family.objects.create(name=f"Household {i}")
            Person.objects.create(first_name="Kid", last_name=str(i), family=fam)
        self.assertEqual({u: self.queries(u) for u in urls}, before)

    def test_fund_and_deposit_totals(self):
        self.gifts(2, 3)
        for person in self.people:
            Pledge.objects.create(person=person, fund=self.fund, fiscal_year=2026, amount=D("100"))
        empty = Fund.objects.create(name="Empty")
        funds = {f.name: f for f in self.client.get(reverse("finance:funds")).context["funds"]}
        self.assertEqual((funds["General"].n_lines, funds["General"].n_pledges), (6, 2))
        self.assertEqual((funds["Empty"].n_lines, funds["Empty"].n_pledges, empty.pk > 0), (0, 0, True))
        Deposit.objects.create(date=date(2026, 3, 1))
        page = list(self.client.get(reverse("finance:deposits")).context["page"])
        self.assertEqual([(d.n_payments, d.amount) for d in page], [(0, None), (3, D("30.00")), (3, D("30.00"))])

    def test_directory_and_exports_are_unchanged(self):
        Person.objects.create(first_name="<b>Zed</b>", last_name="O'Neil & Co", family=self.fam, mobile="512-555-0100")
        Family.objects.create(name="Nobody home")
        r = self.client.get(reverse("reports:directory"))
        self.assertContains(r, "1 households")
        self.assertContains(r, f'<h3><a href="{self.fam.get_absolute_url()}">Rao household</a></h3>')
        self.assertContains(r, "<li>Asha</li>")                                   # the last name is in the household's name
        self.assertContains(r, "&lt;b&gt;Zed&lt;/b&gt; O&#x27;Neil &amp; Co")     # typed text is never run as HTML
        self.assertNotContains(r, "<b>Zed</b>")
        self.assertNotContains(r, "Nobody home")
        rows = self.client.get(reverse("reports:families_csv")).content.decode().splitlines()
        rao = next(row for row in rows if "Rao household" in row)
        self.assertTrue(rao.endswith(",3,<b>Zed</b>; Asha; Ben,1,0,0"), rao)  # people, names, then Email, Text and Photo OK
        self.assertTrue(any(row.startswith(f"{Family.objects.get(name='Nobody home').pk},Nobody home") for row in rows))
        people = self.client.get(reverse("reports:people_csv")).content.decode()
        self.assertIn("Asha,Rao", people)
        self.assertIn("Rao household", people)

    def test_pages_are_compressed_and_prefetched(self):
        r = self.client.get(reverse("people:list"), headers={"Accept-Encoding": "gzip"})
        self.assertEqual(r["Content-Encoding"], "gzip")
        self.assertContains(self.client.get(reverse("people:list")), 'type="speculationrules"')

    def test_bench_command(self):
        import io

        out = io.StringIO()
        call_command("bench", runs=1, stdout=out)
        self.assertIn("pages · median", out.getvalue())
