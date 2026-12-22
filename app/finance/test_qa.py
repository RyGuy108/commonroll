"""Money entry under odd amounts, and totals that must add up to the cent."""
from decimal import Decimal as D

from django.urls import reverse

from . import giving
from .models import Payment, PaymentLine
from .tests import FinanceTestCase, entry_data, gift


class MoneyEdgeTests(FinanceTestCase):
    def enter(self, amount, **more):
        data = entry_data(giver_id=str(self.arjun.pk), **{"line-0-fund": str(self.general.pk), "line-0-amount": amount, **more})
        return self.client.post(reverse("finance:payment_add", args=[self.dep.pk]), data)

    def test_amounts_that_are_not_money_are_refused(self):
        for amount in ["0", "-5", "abc", "", "1e3", "1E2", "1_000", "10.999", "NaN", "Infinity", "99999999999999", "1,5,0", "$"]:
            before = Payment.objects.count()
            r = self.enter(amount)
            with self.subTest(amount=amount):
                self.assertIn(r.status_code, (200, 400))
                self.assertEqual(Payment.objects.count(), before, f"{amount!r} was saved as a gift")

    def test_good_amounts_are_kept_to_the_cent(self):
        for typed, kept in [("10", "10.00"), ("10.5", "10.50"), ("0.01", "0.01"), (" 25.00 ", "25.00")]:
            self.enter(typed)
            with self.subTest(typed=typed):
                self.assertEqual(PaymentLine.objects.order_by("-pk").first().amount, D(kept))

    def test_what_was_received_cannot_exceed_the_gift(self):
        before = Payment.objects.count()
        self.enter("10", **{"line-0-non_deductible": "10.01"})
        self.assertEqual(Payment.objects.count(), before)

    def test_many_small_gifts_add_up_exactly(self):
        for _ in range(60):
            gift(self.dep, "0.10", self.general, person=self.arjun)
            gift(self.dep, "0.07", self.meals, person=self.meera, nd="0.03")
        lines = PaymentLine.objects.filter(payment__deposit=self.dep, amount__lt=1)
        totals = giving.totals(lines)
        self.assertEqual((totals["total"], totals["non_deductible"], totals["deductible"]), (D("10.20"), D("1.80"), D("8.40")))
        self.assertEqual(sum(f["total"] for f in giving.by_fund(lines)), D("10.20"))
