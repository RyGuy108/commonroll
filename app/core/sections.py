"""Parts of the CRM an organization can turn off (Admin > Settings).

A section that is off disappears from menus and its pages answer 404. Its
records stay in the database, so turning it back on loses nothing.

Each section says which pages belong to it with `(app_name, url_name prefix)`
pairs, and which staff capability it switches off with it, if any. Modules
add their own with `register()`.
"""
from dataclasses import dataclass


@dataclass(frozen=True)
class Section:
    key: str
    label: str
    help: str
    urls: tuple = ()       # (app_name, url_name prefix); "" matches every page of the app
    capability: str = ""   # accounts.roles capability that is off while the section is off
    needs: str = ""        # another section this one is part of
    term: str = ""         # the organization's own word to show instead of `label`, e.g. "gifts"
    country: str = ""      # only for organizations in this country; not a switch in Settings
    default_on: bool = True  # False: off until an organization ticks it (what modules should use)

    def name(self, terms=None):
        return getattr(terms, self.term, None) or self.label if self.term else self.label


SECTIONS = {}


def register(section):
    SECTIONS[section.key] = section
    return section


register(Section("checkin", "Check-in", "Check people in at events and add walk-ins.",
                 urls=(("events", "checkin"), ("events", "walkin")), capability="checkin"))
register(Section("giving", "Gifts", "Funds, deposits, gift entry, statements and giving reports.",
                 urls=(("finance", ""),), capability="finance", term="gifts"))
register(Section("pledges", "Pledges", "Promises to give, compared with what came in.",
                 urls=(("finance", "pledge"),), needs="giving"))
register(Section("online", "Online giving", "A public page where people give by card through Stripe.",
                 urls=(("give", ""), ("finance", "online")), needs="giving"))
register(Section("email", "Email", "Email to a group, a status or everyone who agreed to it.",
                 urls=(("comms", ""),), capability="email"))


# Pages that only make sense under one country's tax rules. They follow the
# country in Settings instead of a switch.
register(Section("gift_aid", "Gift Aid", "Declarations and claims to HMRC.",
                 urls=(("finance", "gift_aid"),), needs="giving", country="GB"))
register(Section("receipts", "Official receipts", "Numbered official donation receipts.",
                 urls=(("finance", "receipt"),), needs="giving", country="CA"))


def all_sections():
    """The sections an organization can switch on and off."""
    return [s for s in SECTIONS.values() if not s.country]


def off_keys(org=None):
    """Keys of the sections that are off, including ones whose parent is off."""
    if org is None:
        from .models import OrgSettings

        org = OrgSettings.load()
    off = {k for k in (org.sections_off or []) if k in SECTIONS}
    off |= {s.key for s in SECTIONS.values() if s.country and s.country != org.country}
    off |= {s.key for s in SECTIONS.values() if not s.default_on and s.key not in (org.sections_on or [])}
    off |= {s.key for s in SECTIONS.values() if s.needs in off}
    return off


def store(org, ticked):
    """Save which switchable sections are ticked on `org` (not saved to the database here)."""
    ticked = set(ticked)
    org.sections_off = [s.key for s in all_sections() if s.default_on and s.key not in ticked]
    org.sections_on = [s.key for s in all_sections() if not s.default_on and s.key in ticked]


def ticked(org):
    """Keys of the switchable sections that are on for `org`, for a form's initial value."""
    return [s.key for s in all_sections()
            if (s.key not in (org.sections_off or [])) if s.default_on or s.key in (org.sections_on or [])]


def is_on(key, org=None):
    return key not in off_keys(org)


def off_capabilities(org=None):
    off = off_keys(org)
    return {SECTIONS[k].capability for k in off if SECTIONS[k].capability}


def section_for(app_name, url_name):
    """The sections a page belongs to (most specific first)."""
    found = []
    for s in SECTIONS.values():
        for app, prefix in s.urls:
            if app == app_name and (url_name or "").startswith(prefix):
                found.append((len(prefix), s.key))
    return [key for _, key in sorted(found, reverse=True)]


class Sections:
    """Attribute access for templates: {% if sections.pledges %}."""

    def __init__(self, org=None):
        self._off = off_keys(org)

    def __getattr__(self, name):
        if name.startswith("_"):
            raise AttributeError(name)
        return name in SECTIONS and name not in self._off


class SectionMiddleware:
    """Pages of a section that is turned off answer 404."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        return self.get_response(request)

    def process_view(self, request, view, args, kwargs):
        match = request.resolver_match
        if match is None or not match.app_name:
            return None
        keys = section_for(match.app_name, match.url_name)
        if keys and any(k in off_keys() for k in keys):
            from django.http import Http404

            raise Http404("This section is turned off.")
        return None
