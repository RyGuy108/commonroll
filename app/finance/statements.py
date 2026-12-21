"""Year-end giving statements as PDF (reportlab).

One donor per page. Totals come from the aggregate rows in giving.donors(),
and the gift list from one query for all donors.
"""
from io import BytesIO
from xml.sax.saxutils import escape

from django.utils import timezone
from reportlab.lib import colors
from reportlab.lib.pagesizes import letter
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import inch
from reportlab.platypus import KeepTogether, PageBreak, Paragraph, SimpleDocTemplate, Spacer, Table, TableStyle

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
        "temple": ParagraphStyle("temple", parent=ss["Normal"], fontName="Helvetica-Bold", fontSize=14, leading=18),
        "small": ParagraphStyle("small", parent=ss["Normal"], fontSize=9, leading=12, textColor=colors.HexColor("#5c534a")),
        "normal": ParagraphStyle("normal", parent=ss["Normal"], fontSize=10, leading=14),
        "title": ParagraphStyle("title", parent=ss["Normal"], fontName="Helvetica-Bold", fontSize=12, leading=16, spaceBefore=6),
    }


def _p(text, style):
    return Paragraph(escape(str(text or "")).replace("\n", "<br/>"), style)


def _donor_story(temple, year, donor, st, today):
    story = [_p(temple.name, st["temple"])]
    contact = [temple.address_line, temple.phone]
    story.append(_p(" · ".join(c for c in contact if c), st["small"]))
    if temple.tax_id:
        story.append(_p(f"EIN {temple.tax_id}", st["small"]))
    story += [Spacer(1, 0.3 * inch), _p(f"Giving statement for {year}", st["title"]),
              _p(f"Prepared {today:%B} {today.day}, {today.year}", st["small"]), Spacer(1, 0.2 * inch)]
    story.append(_p(donor["name"], st["normal"]))
    for line in donor["address"]:
        story.append(_p(line, st["normal"]))
    story.append(Spacer(1, 0.25 * inch))

    data = [["Date", "Fund", "Amount", "Not deductible"]]
    for g in donor["gifts"]:
        d = g["payment__date"]
        data.append([f"{d:%b} {d.day}, {d.year}", g["fund__name"], money(g["amount"]),
                     money(g["non_deductible"]) if g["non_deductible"] else ""])
    data.append(["Total", "", money(donor["total"]), money(donor["non_deductible"]) if donor["non_deductible"] else ""])
    data.append(["Tax-deductible total", "", money(donor["deductible"]), ""])
    table = Table(data, colWidths=[1.3 * inch, 2.9 * inch, 1.2 * inch, 1.3 * inch], repeatRows=1)
    table.setStyle(TableStyle([
        ("FONT", (0, 0), (-1, 0), "Helvetica-Bold", 9),
        ("FONT", (0, 1), (-1, -1), "Helvetica", 9),
        ("FONT", (0, -2), (-1, -1), "Helvetica-Bold", 9),
        ("ALIGN", (2, 0), (-1, -1), "RIGHT"),
        ("LINEBELOW", (0, 0), (-1, 0), 0.6, colors.HexColor("#8a7f73")),
        ("LINEABOVE", (0, -2), (-1, -2), 0.6, colors.HexColor("#8a7f73")),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 3),
        ("TOPPADDING", (0, 0), (-1, -1), 3),
    ]))
    story.append(table)
    story.append(Spacer(1, 0.3 * inch))
    tail = []
    if temple.statement_note:
        tail.append(_p(temple.statement_note, st["normal"]))
    if temple.tax_id:
        tail.append(_p(f"{temple.name} is a tax-exempt organization, EIN {temple.tax_id}.", st["small"]))
    tail.append(Spacer(1, 0.35 * inch))
    tail.append(_p("______________________________", st["normal"]))
    tail.append(_p(temple.statement_signer or f"For {temple.name}", st["normal"]))
    story.append(KeepTogether(tail))
    return story


def render_pdf(temple, year, donors, today=None):
    """PDF bytes with one page (or more, for long lists) per donor."""
    today = today or timezone.localdate()
    st = _styles()
    buf = BytesIO()
    doc = SimpleDocTemplate(buf, pagesize=letter, leftMargin=0.9 * inch, rightMargin=0.9 * inch,
                            topMargin=0.8 * inch, bottomMargin=0.8 * inch,
                            title=f"Giving statements {year}", author=temple.name)
    story = []
    for i, donor in enumerate(statement_data(year, donors)):
        if i:
            story.append(PageBreak())
        story += _donor_story(temple, year, donor, st, today)
    if not story:
        story = [_p(temple.name, st["temple"]), _p(f"No gifts on file for {year}.", st["normal"])]
    doc.build(story)
    return buf.getvalue()
