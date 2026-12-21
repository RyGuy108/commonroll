"""Totals for screens, statements and reports, all done with aggregate queries.

Donors are grouped the way statements go out: by family when the payment has a
family (a person's gifts get their family when saved), otherwise by person.
Anonymous gifts have neither and never appear on a statement.
"""
from datetime import date
from decimal import Decimal

from django.db.models import Count, Sum

from .models import PaymentLine

ZERO = Decimal("0.00")
CENT = Decimal("0.01")


def m(value):
    """Exact cents, whatever the database hands back for a sum."""
    return Decimal(value or 0).quantize(CENT)


def lines_between(start, end):
    """Payment lines dated start <= date < end."""
    return PaymentLine.objects.filter(payment__date__gte=start, payment__date__lt=end)


def year_range(year):
    return date(year, 1, 1), date(year + 1, 1, 1)


def totals(lines):
    """{'total', 'non_deductible', 'deductible', 'gifts'} for a PaymentLine queryset."""
    agg = lines.aggregate(total=Sum("amount"), nd=Sum("non_deductible"), gifts=Count("payment", distinct=True))
    total = m(agg["total"])
    nd = m(agg["nd"])
    return {"total": total, "non_deductible": nd, "deductible": total - nd, "gifts": agg["gifts"] or 0}


def by_fund(lines):
    rows = (
        lines.values("fund_id", "fund__name")
        .annotate(total=Sum("amount"), nd=Sum("non_deductible"), gifts=Count("payment", distinct=True))
        .order_by("fund__order", "fund__name")
    )
    return [{"fund_id": r["fund_id"], "name": r["fund__name"], "total": m(r["total"]),
             "non_deductible": m(r["nd"]), "gifts": r["gifts"]} for r in rows]


def _donor(kind, pk, name, sort, agg):
    total = m(agg["total"])
    nd = m(agg["nd"])
    return {"kind": kind, "pk": pk, "name": name, "sort": sort, "total": total, "non_deductible": nd,
            "deductible": total - nd, "gifts": agg["gifts"]}


def donors(lines):
    """One row per donor (family, or person without a family on the gift), sorted by name."""
    aggs = dict(total=Sum("amount"), nd=Sum("non_deductible"), gifts=Count("payment", distinct=True))
    fams = lines.filter(payment__family__isnull=False).values("payment__family", "payment__family__name").annotate(**aggs).order_by()
    people = (
        lines.filter(payment__family__isnull=True, payment__person__isnull=False)
        .values("payment__person", "payment__person__first_name", "payment__person__last_name")
        .annotate(**aggs)
        .order_by()
    )
    out = [_donor("family", r["payment__family"], r["payment__family__name"], r["payment__family__name"].lower(), r) for r in fams]
    for r in people:
        first, last = r["payment__person__first_name"], r["payment__person__last_name"]
        name = " ".join(p for p in [first, last] if p)
        out.append(_donor("person", r["payment__person"], name, f"{last} {first}".strip().lower(), r))
    out.sort(key=lambda d: (d["sort"], d["kind"], d["pk"]))
    return out


def donor_lines(lines, kind, pk):
    if kind == "family":
        return lines.filter(payment__family_id=pk)
    return lines.filter(payment__family__isnull=True, payment__person_id=pk)


def donor_keys(lines):
    """Set of (kind, pk) who gave in `lines`."""
    keys = {("family", f) for f in lines.filter(payment__family__isnull=False).values_list("payment__family", flat=True).distinct()}
    keys |= {
        ("person", p)
        for p in lines.filter(payment__family__isnull=True, payment__person__isnull=False)
        .values_list("payment__person", flat=True)
        .distinct()
    }
    return keys


def by_month(lines):
    """[(month date, {fund_id: total}, month total)] for a by-month table."""
    from django.db.models.functions import TruncMonth

    rows = (
        lines.annotate(month=TruncMonth("payment__date"))
        .values("month", "fund_id")
        .annotate(total=Sum("amount"))
        .order_by("month")
    )
    months = {}
    for r in rows:
        month = r["month"]
        if hasattr(month, "date"):
            month = month.date()
        months.setdefault(month, {})[r["fund_id"]] = m(r["total"])
    return [(month, funds, sum(funds.values(), ZERO)) for month, funds in sorted(months.items())]


def by_year(lines):
    from django.db.models.functions import ExtractYear

    rows = (
        lines.annotate(year=ExtractYear("payment__date"))
        .values("year")
        .annotate(total=Sum("amount"), nd=Sum("non_deductible"), gifts=Count("payment", distinct=True))
        .order_by("-year")
    )
    return [{"year": r["year"], "total": m(r["total"]), "non_deductible": m(r["nd"]),
             "deductible": m(r["total"]) - m(r["nd"]), "gifts": r["gifts"]} for r in rows]

