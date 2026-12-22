"""Year-end giving statements as PDF (reportlab).

One donor per page. Totals come from the aggregate rows in giving.donors(),
and the gift list from one query for all donors. Paper size, date order and
wording follow the organization's country (core/countries.py). In the United
Kingdom a statement also says how much is covered by Gift Aid; in Canada the
statement is an official donation receipt with a serial number
(finance/receipts.py).
"""
from io import BytesIO
from xml.sax.saxutils import escape

from django.utils import timezone
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4, letter
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import inch
from reportlab.platypus import KeepTogether, PageBreak, Paragraph, SimpleDocTemplate, Spacer, Table, TableStyle

from core.countries import day, profile
from people.models import Family

from . import giving
from .templatetags.money import money


def gifts_by_donor(year, keys=None):
    """{(kind, pk): [line rows]} for the calendar year, ordered by date."""
    start, end = giving.year_range(year)
    lines = giving.lines_between(start, end).exclude(payment__family__isnull=True, payment__person__isnull=True)
    if keys is not None and len(keys) == 1:
        kind, pk = next(iter(keys))
        lines = giving.donor_lines(lines, kind, pk)
    rows = lines.order_by("payment__date", "payment_id", "pk").values(
        "payment__date", "payment__family_id", "payment__person_id", "fund__name", "amount", "non_deductible"
    )
    out = {}
    for r in rows:
        key = ("family", r["payment__family_id"]) if r["payment__family_id"] else ("person", r["payment__person_id"])
        out.setdefault(key, []).append(r)
    return out


def statement_data(year, donors):
    """Everything a set of statements needs, in two or three queries."""
    gifts = gifts_by_donor(year, keys={(d["kind"], d["pk"]) for d in donors})
    families = Family.objects.in_bulk([d["pk"] for d in donors if d["kind"] == "family"])
    out = []
    for d in donors:
        if d["kind"] == "family":
            fam = families.get(d["pk"])
            address = fam.address_lines if fam else []
        else:
            address = []
        out.append({**d, "address": address, "gifts": gifts.get((d["kind"], d["pk"]), [])})
    return out


def _styles():
    ss = getSampleStyleSheet()
    return {
        "org": ParagraphStyle("org", parent=ss["Normal"], fontName="Helvetica-Bold", fontSize=14, leading=18),
        "small": ParagraphStyle("small", parent=ss["Normal"], fontSize=9, leading=12, textColor=colors.HexColor("#5c534a")),
        "normal": ParagraphStyle("normal", parent=ss["Normal"], fontSize=10, leading=14),
        "title": ParagraphStyle("title", parent=ss["Normal"], fontName="Helvetica-Bold", fontSize=12, leading=16, spaceBefore=6),
    }


def _p(text, style):
    return Paragraph(escape(str(text or "")).replace("\n", "<br/>"), style)


COMPRESS = 1  # tests turn this off to read the text of a PDF


def _page(here):
    return letter if here.paper == "letter" else A4


def _header(org, here, st):
    story = [_p(org.name, st["org"])]
    contact = [org.address_line, org.phone]
    story.append(_p(" · ".join(c for c in contact if c), st["small"]))
    if org.tax_id:
        story.append(_p(f"{here.tax_id} {org.tax_id}", st["small"]))
    return story


def _gift_table(here, gifts, total, advantage, eligible, described=False):
    data = [["Date", "Fund", "Amount", here.not_deductible]]
    for g in gifts:
        back = money(g["non_deductible"]) if g["non_deductible"] else ""
        if back and described and g.get("payment__comment"):
            back = f"{back} ({g['payment__comment'][:30]})"
        data.append([day(g["payment__date"], country=here), g["fund__name"], money(g["amount"]), back])
    data.append(["Total", "", money(total), money(advantage) if advantage else ""])
    bold_from = -1
    if here.deductible:
        data.append([here.deductible, "", money(eligible), ""])
        bold_from = -2
    table = Table(data, colWidths=[1.2 * inch, 2.4 * inch, 1.1 * inch, 1.9 * inch], repeatRows=1)
    table.setStyle(TableStyle([
        ("FONT", (0, 0), (-1, 0), "Helvetica-Bold", 9),
        ("FONT", (0, 1), (-1, -1), "Helvetica", 9),
        ("FONT", (0, bold_from), (-1, -1), "Helvetica-Bold", 9),
        ("ALIGN", (2, 0), (-1, -1), "RIGHT"),
        ("LINEBELOW", (0, 0), (-1, 0), 0.6, colors.HexColor("#8a7f73")),
        ("LINEABOVE", (0, bold_from), (-1, bold_from), 0.6, colors.HexColor("#8a7f73")),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 3),
        ("TOPPADDING", (0, 0), (-1, -1), 3),
    ]))
    return table


def _signature(org, st, label=""):
    return [Spacer(1, 0.35 * inch), _p("______________________________", st["normal"]),
            _p(org.statement_signer or f"For {org.name}", st["normal"])] + ([_p(label, st["small"])] if label else [])


def _donor_story(org, here, year, donor, st, today):
    story = _header(org, here, st)
    story += [Spacer(1, 0.3 * inch), _p(here.statement_title.format(year=year), st["title"]),
              _p(f"Prepared {day(today, long=True, country=here)}", st["small"]), Spacer(1, 0.2 * inch)]
    story.append(_p(donor["name"], st["normal"]))
    for line in donor["address"]:
        story.append(_p(line, st["normal"]))
    story.append(Spacer(1, 0.25 * inch))
    story.append(_gift_table(here, donor["gifts"], donor["total"], donor["non_deductible"], donor["deductible"]))
    story.append(Spacer(1, 0.3 * inch))
    tail = []
    if donor.get("gift_aid"):
        tail.append(_p(
            f"Gift Aid: {money(donor['gift_aid'])} of these donations is covered by your Gift Aid declaration, and we "
            "claim the basic-rate tax on it from HMRC. If you pay less Income Tax and Capital Gains Tax in a tax year "
            "than the Gift Aid claimed on all your donations, it is your responsibility to pay the difference. Please "
            "tell us if you want to cancel your declaration, change your name or home address, or no longer pay "
            "enough tax.", st["normal"]))
        tail.append(Spacer(1, 0.12 * inch))
    if org.statement_note:
        tail.append(_p(org.statement_note, st["normal"]))
    if org.tax_id:
        tail.append(_p(here.tax_line.format(name=org.name, tax_id=org.tax_id), st["small"]))
    tail += _signature(org, st)
    story.append(KeepTogether(tail))
    return story


def _gift_aid_totals(year, donors):
    """{(kind, pk): amount covered by a declaration} for the donors of the year."""
    from people.models import Person

    from . import giftaid

    lines = giving.lines_between(*giving.year_range(year))
    out = {}
    for d in donors:
        key = (d["kind"], d["pk"])
        mine = giving.donor_lines(lines, *key)
        people = list(Person.objects.filter(pk__in=mine.exclude(payment__person__isnull=True).values("payment__person"))
                      .values_list("pk", flat=True))
        if people:
            out[key] = giftaid.covered_total(mine, people)
    return out


def render_pdf(org, year, donors, today=None):
    """PDF bytes with one page (or more, for long lists) per donor."""
    today = today or timezone.localdate()
    here = profile(org.country)
    st = _styles()
    buf = BytesIO()
    doc = SimpleDocTemplate(buf, pagesize=_page(here), leftMargin=0.9 * inch, rightMargin=0.9 * inch,
                            topMargin=0.8 * inch, bottomMargin=0.8 * inch,
                            title=f"Giving statements {year}", author=org.name, pageCompression=COMPRESS)
    gift_aid = _gift_aid_totals(year, donors) if org.country == "GB" else {}
    story = []
    for i, donor in enumerate(statement_data(year, donors)):
        if i:
            story.append(PageBreak())
        donor["gift_aid"] = gift_aid.get((donor["kind"], donor["pk"]))
        story += _donor_story(org, here, year, donor, st, today)
    if not story:
        story = [_p(org.name, st["org"]), _p(f"No gifts on file for {year}.", st["normal"])]
    doc.build(story)
    return buf.getvalue()


def render_receipts(org, receipts):
    """PDF bytes of official donation receipts (Canada), one per page, each with its serial number."""
    from . import receipts as rules

    here = profile(org.country)
    st = _styles()
    buf = BytesIO()
    doc = SimpleDocTemplate(buf, pagesize=_page(here), leftMargin=0.9 * inch, rightMargin=0.9 * inch,
                            topMargin=0.8 * inch, bottomMargin=0.8 * inch, title="Official donation receipts", author=org.name,
                            pageCompression=COMPRESS)
    story = []
    for i, r in enumerate(receipts):
        if i:
            story.append(PageBreak())
        gifts = list(
            giving.donor_lines(rules.receiptable_lines(r.year), *r.donor_key).order_by("payment__date", "pk")
            .values("payment__date", "fund__name", "amount", "non_deductible", "payment__comment")
        )
        story += _header(org, here, st)
        story += [Spacer(1, 0.3 * inch), _p(here.statement_title, st["title"]),
                  _p(f"Receipt number {r.number:06d}", st["normal"])]
        if r.cancelled:
            story.append(_p("CANCELLED" + (f": replaced by receipt number {r.replaced_by.number:06d}"
                                           if hasattr(r, "replaced_by") else ""), st["title"]))
        if r.replaces_id:
            story.append(_p(f"This receipt replaces receipt number {r.replaces.number:06d}, which is cancelled.", st["small"]))
        place = f" at {r.issued_at}" if r.issued_at else ""
        story += [_p(f"Issued {day(r.issued_on, long=True, country=here)}{place}", st["small"]),
                  _p(f"Gifts received in {r.year}", st["small"]), Spacer(1, 0.2 * inch),
                  _p(r.donor_name, st["normal"]), _p(r.donor_address, st["normal"]), Spacer(1, 0.25 * inch)]
        if r.cancelled:
            # The gifts may have changed since; the figures are the ones the receipt was issued with.
            gifts = []
        story.append(_gift_table(here, gifts, r.total, r.advantage, r.eligible, described=True))
        tail = [Spacer(1, 0.3 * inch)]
        if org.statement_note:
            tail.append(_p(org.statement_note, st["normal"]))
        tail += _signature(org, st, "Authorized signature")
        tail += [Spacer(1, 0.2 * inch), _p(rules.CRA, st["small"])]
        story.append(KeepTogether(tail))
    if not story:
        story = [_p(org.name, st["org"]), _p("No receipts have been issued.", st["normal"])]
    doc.build(story)
    return buf.getvalue()
