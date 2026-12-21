"""Fiscal years.

The rule used everywhere in Donations: a fiscal year is named by the calendar
year it ends in. With the temple's start month S (Temple settings):

* S = 1 (January): fiscal year 2027 is Jan 1, 2027 to Dec 31, 2027.
* S > 1, e.g. S = 7 (July): fiscal year 2027 is Jul 1, 2026 to Jun 30, 2027.

Year-end statements always use calendar years, because that is what donors
file taxes on.
"""
from datetime import date

from core.models import TempleSettings


def start_month(settings=None):
    month = (settings or TempleSettings.load()).fiscal_year_start_month or 1
    return month if 1 <= month <= 12 else 1


def fiscal_year_of(d, month=None):
    month = month or start_month()
    if month > 1 and d.month >= month:
        return d.year + 1
    return d.year


def fiscal_range(fy, month=None):
    """(first day, day after the last day) of fiscal year `fy`."""
    month = month or start_month()
    if month == 1:
        return date(fy, 1, 1), date(fy + 1, 1, 1)
    return date(fy - 1, month, 1), date(fy, month, 1)


def describe(fy, month=None):
    """'Jul 1, 2026 to Jun 30, 2027' for screens."""
    from datetime import timedelta

    first, after = fiscal_range(fy, month)
    last = after - timedelta(days=1)
    return f"{first:%b} {first.day}, {first.year} to {last:%b} {last.day}, {last.year}"
