"""CSV exports that a spreadsheet can't be tricked into running.

A cell that starts with =, +, - or @ is treated as a formula by Excel and
Google Sheets, so a name typed as `=HYPERLINK(...)` would run when someone
opens an export. Text cells like that get a leading apostrophe, which
spreadsheets show as plain text. Numbers, dates and phone numbers are left
alone.
"""
import csv
import re

_FORMULA = ("=", "+", "-", "@", "\t", "\r")
_NUMBER_OR_PHONE = re.compile(r"^[+-]?[\d\s().,/-]*$")


def safe(value):
    if isinstance(value, str) and value.startswith(_FORMULA) and not _NUMBER_OR_PHONE.match(value):
        return "'" + value
    return value


class SafeWriter:
    def __init__(self, target, **kwargs):
        self._writer = csv.writer(target, **kwargs)

    def writerow(self, row):
        return self._writer.writerow([safe(v) for v in row])

    def writerows(self, rows):
        for row in rows:
            self.writerow(row)


def writer(target, **kwargs):
    """Use in place of csv.writer for anything a person will open in a spreadsheet."""
    return SafeWriter(target, **kwargs)
