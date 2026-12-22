"""Gift Aid (United Kingdom).

A charity can claim basic-rate tax back on a gift of money from an
individual who has given a Gift Aid declaration. HMRC asks for the donor's
name, house name or number and postcode, the date of the gift (or of the
last one in a series) and the amount, on its schedule spreadsheet.

What is claimed here: gift lines given by a named person who has a
declaration covering the date, with nothing received in return, in a fund
marked deductible, and not already in a claim. Gifts where the donor got
something back are left for the treasurer, because the benefit rules need a
person's judgement.

Sources: gov.uk/claim-gift-aid/gift-aid-declarations and
gov.uk/guidance/schedule-spreadsheet-to-claim-back-tax-on-gift-aid-donations.
"""
import re
from collections import defaultdict
from decimal import Decimal

from django.db import transaction

from . import giving
from .models import GiftAidClaim, GiftAidClaimLine, GiftAidDeclaration, PaymentLine

RATE = Decimal("0.25")  # basic rate 20%: 20p of tax on every 80p given
SCHEDULE_HEADER = ["Title", "First name", "Last name", "House name or number", "Postcode", "Aggregated donations",
                   "Sponsored event", "Donation date", "Amount"]
SCHEDULE_ROWS = 1000  # HMRC takes up to 1,000 donors per schedule


def declarations_by_person(person_ids=None):
    qs = GiftAidDeclaration.objects.all()
    if person_ids is not None:
        qs = qs.filter(person_id__in=person_ids)
    out = defaultdict(list)
    for d in qs:
        out[d.person_id].append(d)
    return out


def covered(declarations, d):
    return any(x.covers_date(d) for x in declarations)


def candidate_lines(start, end):
    """Unclaimed gift lines from named people between the dates (end included), with what a claim needs."""
    from datetime import timedelta

    return (
        giving.lines_between(start, end + timedelta(days=1))
        .filter(payment__person__isnull=False, non_deductible=0, fund__deductible=True, gift_aid__isnull=True)
        .select_related("payment__person__family", "fund")
        .order_by("payment__date", "pk")
    )


def house(address):
    """The house name or number HMRC wants: '12A' from '12A High Street', else the whole first line."""
    address = (address or "").strip()
    m = re.match(r"^(?:flat|apt|unit)?\s*\d+[A-Za-z]?(?:[/-]\d+[A-Za-z]?)?", address, flags=re.I)
    return (m.group(0) if m else address)[:40].strip()


def postcode(value):
    """'sw1a1aa' -> 'SW1A 1AA': capitals, with the space before the last three characters."""
    compact = re.sub(r"\s+", "", value or "").upper()
    return f"{compact[:-3]} {compact[-3:]}" if len(compact) > 4 else compact


def review(start, end):
    """Sort the candidate lines into those ready to claim and those held back.

    Returns (ready, problems): ready is a list of lines; problems maps a
    reason to the people it applies to.
    """
    lines = list(candidate_lines(start, end))
    decls = declarations_by_person({line.payment.person_id for line in lines})
    ready, problems = [], defaultdict(dict)
    for line in lines:
        person = line.payment.person
        if not covered(decls.get(person.pk, []), line.payment.date):
            continue  # no declaration: nothing to claim, nothing to fix
        fam = person.family
        if not fam or not fam.address1 or not fam.zip_code:
            problems["No home address and postcode on file"][person.pk] = person
        elif not person.last_name:
            problems["No last name on file"][person.pk] = person
        else:
            ready.append(line)
    return ready, {reason: list(people.values()) for reason, people in problems.items()}


@transaction.atomic
def start_claim(start, end, user):
    ready, _ = review(start, end)
    if not ready:
        return None
    claim = GiftAidClaim.objects.create(start=start, end=end, created_by=user,
                                        total=sum((line.amount for line in ready), Decimal("0")))
    GiftAidClaimLine.objects.bulk_create(
        [GiftAidClaimLine(claim=claim, line=line, person=line.payment.person, amount=line.amount) for line in ready]
    )
    return claim


def schedule_rows(claim):
    """One row per donor in HMRC's column order: the last gift's date and the total given."""
    donors = {}
    rows = claim.lines.select_related("person__family", "line__payment").order_by("person__last_name", "person__first_name")
    for cl in rows:
        d = donors.setdefault(cl.person_id, {"person": cl.person, "date": cl.line.payment.date, "amount": Decimal("0")})
        d["date"] = max(d["date"], cl.line.payment.date)
        d["amount"] += cl.amount
    out = []
    for d in donors.values():
        p, fam = d["person"], d["person"].family
        out.append(["", p.first_name[:35], p.last_name.replace("-", " ")[:35], house(fam.address1 if fam else ""),
                    postcode(fam.zip_code if fam else ""), "", "", d["date"].strftime("%d/%m/%y"), f"{d['amount']:.2f}"])
    return out


def covered_total(lines, person_ids):
    """How much of `lines` is covered by a declaration, for the note on a donor's statement."""
    decls = declarations_by_person(person_ids)
    total = Decimal("0")
    rows = lines.filter(payment__person_id__in=person_ids, non_deductible=0, fund__deductible=True).values_list(
        "payment__person_id", "payment__date", "amount")
    for person_id, d, amount in rows:
        if covered(decls.get(person_id, []), d):
            total += amount
    return giving.m(total)


def claimed_lines(claim):
    return PaymentLine.objects.filter(gift_aid__claim=claim)
