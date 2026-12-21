from datetime import date
from decimal import Decimal

from django.core.exceptions import ValidationError
from django.test import TestCase

from people.models import Family, Person

from .models import Deposit, Fund, Payment, PaymentLine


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
