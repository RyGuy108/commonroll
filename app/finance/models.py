"""Donations.

A deposit is one bank deposit (a Sunday's cash and checks, or an online
payout). Each payment belongs to one deposit and is split across funds by
its lines. Once a deposit is closed its payments can't change, so totals on
statements and bank records agree.
"""
from decimal import Decimal

from django.conf import settings
from django.core.exceptions import ValidationError
from django.db import models
from django.db.models import Sum
from django.urls import reverse


class Fund(models.Model):
    audited = True

    name = models.CharField(max_length=80, unique=True, help_text="e.g. General, Building, Food for Life, Nitya Seva.")
    description = models.CharField(max_length=200, blank=True)
    deductible = models.BooleanField(default=True, help_text="Gifts to this fund are tax-deductible by default.")
    active = models.BooleanField(default=True)
    order = models.PositiveSmallIntegerField(default=0)

    class Meta:
        ordering = ["order", "name"]

    def __str__(self):
        return self.name


class Deposit(models.Model):
    audited = True

    KIND_CHOICES = [("bank", "Cash and checks"), ("online", "Online / card payout"), ("other", "Other")]

    date = models.DateField(db_index=True)
    kind = models.CharField(max_length=10, choices=KIND_CHOICES, default="bank")
    comment = models.CharField(max_length=200, blank=True)
    closed = models.BooleanField(default=False)
    closed_at = models.DateTimeField(null=True, blank=True)
    closed_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, blank=True, on_delete=models.SET_NULL, related_name="+")
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL, related_name="+")
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-date", "-pk"]

    def __str__(self):
        return f"Deposit {self.date:%b %d, %Y}" + (" (closed)" if self.closed else "")

    def get_absolute_url(self):
        return reverse("finance:deposit", args=[self.pk])

    @property
    def total(self):
        return PaymentLine.objects.filter(payment__deposit=self).aggregate(t=Sum("amount"))["t"] or Decimal("0")


class Payment(models.Model):
    audited = True

    METHOD_CHOICES = [("cash", "Cash"), ("check", "Check"), ("card", "Card"), ("online", "Online"), ("other", "Other")]

    deposit = models.ForeignKey(Deposit, on_delete=models.PROTECT, related_name="payments")
    date = models.DateField(db_index=True)
    family = models.ForeignKey("people.Family", null=True, blank=True, on_delete=models.PROTECT, related_name="payments")
    person = models.ForeignKey(
        "people.Person", null=True, blank=True, on_delete=models.PROTECT, related_name="payments",
        help_text="Who gave it, if one person. Statements go to this person or their family.",
    )
    method = models.CharField(max_length=10, choices=METHOD_CHOICES, default="cash")
    check_number = models.CharField(max_length=20, blank=True)
    comment = models.CharField(max_length=200, blank=True)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL, related_name="+")
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-date", "-pk"]
        indexes = [models.Index(fields=["family", "date"]), models.Index(fields=["person", "date"])]

    def __str__(self):
        return f"{self.giver_name} {self.date:%b %d, %Y}"

    @property
    def giver_name(self):
        if self.person_id:
            return self.person.full_name
        if self.family_id:
            return self.family.name
        return "Anonymous"

    @property
    def total(self):
        return sum((line.amount for line in self.lines.all()), Decimal("0"))

    def clean(self):
        if self.deposit_id and self.deposit.closed:
            raise ValidationError("This deposit is closed. Reopen it before changing its payments.")
        if self.method == "check" and not self.check_number:
            raise ValidationError({"check_number": "Enter the check number."})

    def save(self, *args, **kwargs):
        if self.person_id and not self.family_id and self.person.family_id:
            self.family_id = self.person.family_id
        if self.pk:
            old = Payment.objects.select_related("deposit").get(pk=self.pk)
            if old.deposit.closed:
                raise ValidationError("This payment is in a closed deposit and can't change.")
        if self.deposit.closed:
            raise ValidationError("This deposit is closed.")
        super().save(*args, **kwargs)

    def delete(self, *args, **kwargs):
        if self.deposit.closed:
            raise ValidationError("This payment is in a closed deposit and can't be deleted.")
        return super().delete(*args, **kwargs)


class PaymentLine(models.Model):
    audited = True

    payment = models.ForeignKey(Payment, on_delete=models.CASCADE, related_name="lines")
    fund = models.ForeignKey(Fund, on_delete=models.PROTECT, related_name="lines")
    amount = models.DecimalField(max_digits=10, decimal_places=2)
    non_deductible = models.DecimalField(
        max_digits=10, decimal_places=2, default=Decimal("0"),
        help_text="Value of anything given in return (a meal, a book). Shown on statements.",
    )

    def __str__(self):
        return f"{self.amount} to {self.fund}"

    def clean(self):
        if self.amount is not None and self.amount <= 0:
            raise ValidationError({"amount": "Amount must be more than zero."})
        if self.non_deductible and self.amount is not None and self.non_deductible > self.amount:
            raise ValidationError({"non_deductible": "Can't be more than the amount."})

    def save(self, *args, **kwargs):
        if self.payment.deposit.closed:
            raise ValidationError("This deposit is closed.")
        super().save(*args, **kwargs)

    def delete(self, *args, **kwargs):
        if self.payment.deposit.closed:
            raise ValidationError("This deposit is closed.")
        return super().delete(*args, **kwargs)

    @property
    def deductible_amount(self):
        return self.amount - (self.non_deductible or 0)


class Pledge(models.Model):
    """A promise to give, e.g. a monthly nitya seva or a building pledge for the year."""

    audited = True

    FREQ_CHOICES = [("once", "Once"), ("monthly", "Monthly"), ("quarterly", "Quarterly"), ("yearly", "Yearly")]

    family = models.ForeignKey("people.Family", null=True, blank=True, on_delete=models.CASCADE, related_name="pledges")
    person = models.ForeignKey("people.Person", null=True, blank=True, on_delete=models.CASCADE, related_name="pledges")
    fund = models.ForeignKey(Fund, on_delete=models.PROTECT, related_name="pledges")
    fiscal_year = models.PositiveSmallIntegerField(help_text="The year the pledge is for, e.g. 2027.")
    amount = models.DecimalField(max_digits=10, decimal_places=2, help_text="Total for the year.")
    frequency = models.CharField(max_length=10, choices=FREQ_CHOICES, default="once")
    comment = models.CharField(max_length=200, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-fiscal_year", "fund"]

    def __str__(self):
        return f"{self.amount} to {self.fund} in {self.fiscal_year}"

    def clean(self):
        if not self.family_id and not self.person_id:
            raise ValidationError("Pick the family or person who made the pledge.")
