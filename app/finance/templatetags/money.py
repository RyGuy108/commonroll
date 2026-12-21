from decimal import Decimal, InvalidOperation

from django import template

register = template.Library()


@register.filter
def money(value):
    """$1,234.50 from a Decimal (or None, shown as $0.00)."""
    if value in (None, ""):
        value = Decimal("0")
    try:
        value = Decimal(value)
    except (InvalidOperation, TypeError, ValueError):
        return value
    sign = "-" if value < 0 else ""
    return f"{sign}${abs(value):,.2f}"
