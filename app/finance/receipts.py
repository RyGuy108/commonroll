"""Official donation receipts (Canada).

The Canada Revenue Agency lists what a receipt for a cash gift must show:
a statement that it is an official receipt for income tax purposes, the
charity's name, address and registration number, a unique serial number,
where and when it was issued, the year the gifts were received, the donor's
name and address, the amount, the amount and description of any advantage,
the eligible amount, an authorized signature, and the CRA's name and
website. A gift whose advantage is more than 80% of its amount can't be
receipted, so those gift lines are left off.

Source: canada.ca/charities-giving ("What information must be on an
official donation receipt from a registered charity?").
"""
from decimal import Decimal

from django.db import transaction
from django.db.models import F, Max
from django.utils import timezone

from people.models import Family, Person

from . import giving
from .models import Receipt

CRA = "Canada Revenue Agency: canada.ca/charities-giving"
ADVANTAGE_LIMIT = Decimal("0.8")


def receiptable_lines(year):
    """Gift lines of the calendar year that may go on a receipt."""
    lines = giving.lines_between(*giving.year_range(year))
    return lines.exclude(non_deductible__gt=F("amount") * ADVANTAGE_LIMIT)


def current(year):
    """{donor key: the receipt in force} for the year."""
    return {r.donor_key: r for r in Receipt.objects.filter(year=year, cancelled=False)}


def status(year):
    """Donor rows for the year with their receipt: each gets 'receipt' and 'changed' (gifts differ from what was issued)."""
    have = current(year)
    rows = giving.donors(receiptable_lines(year))
    seen = set()
    for d in rows:
        key = (d["kind"], d["pk"])
        seen.add(key)
        r = have.get(key)
        d["receipt"] = r
        d["changed"] = bool(r) and (r.total, r.advantage) != (d["total"], d["non_deductible"])
    # A receipt whose gifts were all removed afterwards still needs attention.
    for key, r in have.items():
        if key not in seen:
            rows.append({"kind": key[0], "pk": key[1], "name": r.donor_name, "sort": r.donor_name.lower(), "gifts": 0,
                         "total": giving.ZERO, "non_deductible": giving.ZERO, "deductible": giving.ZERO,
                         "receipt": r, "changed": True})
    return rows


def _donor_details(year, kind, pk):
    """(name, address) as they should be printed: the people who gave, and the household's address."""
    lines = giving.donor_lines(receiptable_lines(year), kind, pk)
    givers = list(
        Person.objects.filter(pk__in=lines.exclude(payment__person__isnull=True).values("payment__person"))
        .order_by("pk")
    )
    names = [p.full_name for p in givers]
    family = Family.objects.filter(pk=pk).first() if kind == "family" else (givers[0].family if givers else None)
    if kind == "person" and not family:
        family = Person.objects.select_related("family").get(pk=pk).family
    name = " and ".join(names) if names else (family.name if family else "")
    return name, "\n".join(family.address_lines) if family else ""


def _next_number():
    return (Receipt.objects.aggregate(n=Max("number"))["n"] or 0) + 1


@transaction.atomic
def issue(year, user, org, only=None):
    """Issue a receipt to every donor of the year who has none, or reissue the ones in `only` whose gifts changed.

    Returns (issued, skipped): skipped are donors with no address on file.
    """
    issued, skipped = [], []
    today = timezone.localdate()
    for d in status(year):
        key = (d["kind"], d["pk"])
        old = d["receipt"]
        if only is not None and key not in only:
            continue
        if old and not d["changed"]:
            continue
        if old:
            old.cancelled = True
            old.save(update_fields=["cancelled"])
        if d["total"] <= 0:
            continue
        name, address = _donor_details(year, *key)
        if not address:
            skipped.append(d)
            continue
        issued.append(Receipt.objects.create(
            number=_next_number(), year=year, donor_name=name[:200], donor_address=address,
            family_id=d["pk"] if d["kind"] == "family" else None, person_id=d["pk"] if d["kind"] == "person" else None,
            total=d["total"], advantage=d["non_deductible"], eligible=d["deductible"],
            issued_on=today, issued_at=org.city, issued_by=user, replaces=old,
        ))
    return issued, skipped
