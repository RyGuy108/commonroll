"""What differs between countries: how dates and addresses are written, the
paper size, and the wording of giving statements.

An organization picks its country in Settings. Code asks `profile()` for the
current one and never branches on the country code itself, except in
finance, where the United Kingdom and Canada have their own rules (Gift Aid
and official donation receipts).
"""
from dataclasses import dataclass


@dataclass(frozen=True)
class Country:
    code: str
    day_first: bool = True               # 21 Dec 2026 rather than Dec 21, 2026
    paper: str = "A4"
    region: str = "State or region"
    postcode: str = "Postal code"
    tax_id: str = "Registration number"
    tax_id_help: str = "Printed on giving statements."
    statement_title: str = "Giving statement for {year}"
    deductible: str = ""                 # label of the total a donor can claim; "" leaves the row out
    not_deductible: str = "Value received"
    tax_line: str = "{name}, registration number {tax_id}."
    statement_note: str = ""             # the note a new install starts with


_US_NOTE = ("No goods or services were provided in exchange for these contributions, "
            "except where an amount is shown as not deductible.")

COUNTRIES = {
    "US": Country(
        "US", day_first=False, paper="letter", region="State", postcode="ZIP", tax_id="EIN",
        tax_id_help="Your IRS employer identification number, printed on giving statements.",
        deductible="Tax-deductible total", not_deductible="Not deductible",
        tax_line="{name} is a tax-exempt organization, EIN {tax_id}.", statement_note=_US_NOTE,
    ),
    "CA": Country(
        "CA", day_first=False, paper="letter", region="Province", postcode="Postal code",
        tax_id="Charity registration number",
        tax_id_help="The registration number the CRA gave you, e.g. 12345 6789 RR0001. Printed on official donation receipts.",
        statement_title="Official donation receipt for income tax purposes",
        deductible="Eligible amount of gift for tax purposes", not_deductible="Advantage",
        tax_line="Charity registration number {tax_id}.",
    ),
    "GB": Country(
        "GB", region="County", postcode="Postcode", tax_id="Charity number",
        tax_id_help="Your registered charity number, printed on donation statements.",
        statement_title="Statement of donations for {year}",
        tax_line="{name} is a registered charity, number {tax_id}.",
    ),
    "AU": Country("AU", region="State", postcode="Postcode", tax_id="ABN",
                  tax_id_help="Your Australian business number, printed on giving statements.",
                  tax_line="{name}, ABN {tax_id}."),
    "IE": Country("IE", region="County", postcode="Eircode", tax_id="Charity number",
                  tax_line="{name} is a registered charity, number {tax_id}."),
    "IN": Country("IN", region="State", postcode="PIN code"),
    "NZ": Country("NZ", region="Region", postcode="Postcode", tax_id="Charity registration number"),
    "SG": Country("SG", region="Region", postcode="Postal code", tax_id="UEN"),
    "ZA": Country("ZA", region="Province", postcode="Postal code", tax_id="NPO number"),
}
GENERAL = Country("ZZ")


def profile(code=None):
    """The country profile for `code`, or for the organization's own country."""
    if code is None:
        from .models import OrgSettings

        code = OrgSettings.load().country
    return COUNTRIES.get(code, GENERAL)


def day(d, long=False, year=True, country=None):
    """A date the way the country writes it: 'Dec 21, 2026' or '21 Dec 2026' (long: full month name)."""
    p = country or profile()
    month = d.strftime("%B" if long else "%b")
    if p.day_first:
        return f"{d.day} {month} {d.year}" if year else f"{d.day} {month}"
    return f"{month} {d.day}, {d.year}" if year else f"{month} {d.day}"
