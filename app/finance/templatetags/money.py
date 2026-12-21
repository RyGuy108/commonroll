from decimal import Decimal, InvalidOperation

from django import template

register = template.Library()


@register.filter
def money(value, currency=None):
    """$1,234.50 from a Decimal (or None, shown as $0.00), in the organization's currency."""
    if value in (None, ""):
        value = Decimal("0")
    try:
        value = Decimal(value)
    except (InvalidOperation, TypeError, ValueError):
        return value
    if currency is None:
        from core.models import TempleSettings

        org = TempleSettings.load()
        currency = (org.currency_symbol, org.currency)
    symbol, code = currency
    sign = "-" if value < 0 else ""
    places = 0 if code == "JPY" else 2
    number = f"{abs(value):,.{places}f}"
    return f"{sign}{symbol}{number}" if symbol else f"{sign}{number} {code}"
