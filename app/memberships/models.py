"""Memberships and dues.

A level is a kind of membership with its yearly (or other) dues. A term is
one person's membership at a level from one date to another, with the dues
for it and the day they were paid. Renewing adds the next term, so the
history stays.
"""
from datetime import date
from decimal import Decimal

from django.utils import timezone
from django.core.exceptions import ValidationError
from django.db import models


def add_months(d, months):
    month = d.month - 1 + months
    year, month = d.year + month // 12, month % 12 + 1
    for day in (d.day, 30, 29, 28):
        try:
            return date(year, month, day)
        except ValueError:
            continue


class Level(models.Model):
    audited = True

    name = models.CharField(max_length=80, unique=True, help_text="e.g. Individual, Family, Student, Patron.")
    dues = models.DecimalField(max_digits=10, decimal_places=2, default=Decimal("0"), help_text="For one term.")
    months = models.PositiveSmallIntegerField("term in months", default=12)
    active = models.BooleanField("in use", default=True)
    order = models.PositiveSmallIntegerField(default=0)

    class Meta:
        ordering = ["order", "name"]

    def __str__(self):
        return self.name


class Term(models.Model):
    audited = True

    METHOD_CHOICES = [("", "—"), ("cash", "Cash"), ("check", "Check"), ("card", "Card"), ("online", "Online"), ("other", "Other")]

    person = models.ForeignKey("people.Person", on_delete=models.CASCADE, related_name="membership_terms")
    level = models.ForeignKey(Level, on_delete=models.PROTECT, related_name="terms")
    starts_on = models.DateField()
    ends_on = models.DateField(help_text="The last day of the term.")
    dues = models.DecimalField(max_digits=10, decimal_places=2, default=Decimal("0"))
    paid_on = models.DateField(null=True, blank=True)
    method = models.CharField(max_length=10, choices=METHOD_CHOICES, blank=True)
    note = models.CharField(max_length=200, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-ends_on", "-pk"]
        indexes = [models.Index(fields=["ends_on"]), models.Index(fields=["person", "ends_on"])]

    def __str__(self):
        return f"{self.person}: {self.level} to {self.ends_on.isoformat()}"

    def clean(self):
        if self.starts_on and self.ends_on and self.ends_on < self.starts_on:
            raise ValidationError({"ends_on": "The term can't end before it starts."})

    @property
    def paid(self):
        return self.dues <= 0 or self.paid_on is not None

    def state(self, today=None):
        """'current', 'due' (in term, dues not paid), 'upcoming' or 'ended'."""
        today = today or timezone.localdate()
        if today > self.ends_on:
            return "ended"
        if today < self.starts_on:
            return "upcoming"
        return "current" if self.paid else "due"
