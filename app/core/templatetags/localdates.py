"""The `date` filter, with the day and month in the order the organization's country uses.

Templates write US-style formats ("M j, Y"); in a day-first country the same
format comes out as "j M Y". Loaded as a builtin (settings.TEMPLATES), so it
takes the place of Django's own filter in every template.
"""
import re

from django import template
from django.template import defaultfilters

from core.countries import profile

register = template.Library()

_MONTH_DAY = re.compile(r"\b([MFN]) j\b,?")


def localize(fmt):
    """'M j, Y' -> 'j M Y' and 'l, F j' -> 'l, j F'. Formats without a month-day pair are unchanged."""
    return _MONTH_DAY.sub(r"j \1", fmt)


@register.filter(name="date", expects_localtime=True, is_safe=False)
def date(value, arg=None):
    if arg and profile().day_first:
        arg = localize(arg)
    return defaultfilters.date(value, arg)
