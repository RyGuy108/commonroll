"""Staff roles and what each one may do.

An account with no role can open nothing but its own account pages, so
access is always something an admin chose to give. Viewer is the read-only
role: it grants no capability below, only the pages that need none.

An organization has admins and volunteers. Volunteers get one or more
coordinator roles. Roles are Django groups with these names, so an admin can
change a person's role on the Staff accounts screen.

A capability that belongs to a section turned off in Settings (core/sections.py)
is off for everyone, so its menu items and buttons disappear with it.
"""
from functools import wraps

from django.core.exceptions import PermissionDenied

ADMIN = "Admin"
CRM = "CRM coordinator"
EVENTS = "Event coordinator"
FINANCE = "Finance coordinator"
VIEWER = "Viewer"
ROLES = [ADMIN, CRM, EVENTS, FINANCE, VIEWER]

def role_help():
    """What each role may do, in the organization's own words and without the sections it has turned off."""
    from core.models import OrgSettings
    from core.sections import off_keys

    t, off = OrgSettings.load().terms, off_keys()
    people = f"{t.people.lower()} and {t.households.lower()}"
    work = ", ".join(["groups", "events"] + [w for key, w in [("checkin", "check-in"), ("email", "email")] if key not in off])
    money = ["Deposits", t.gifts.lower()] + (["pledges"] if "pledges" not in off else []) + ["funds", "statements"]
    return {
        VIEWER: f"Look up {people}, groups, events and reports. Can't change anything.",
        ADMIN: "Everything, including staff accounts, settings, imports, deletes and the audit log.",
        CRM: f"Add and edit {people}, notes, {work}.",
        EVENTS: f"Add and edit {t.people.lower()}, {work}.",
        FINANCE: (f"{', '.join(money)} and giving reports." if "giving" not in off
                  else "Nothing while the giving section is turned off."),
    }


_CAPS = {
    "edit_people": {ADMIN, CRM, EVENTS},
    "notes": {ADMIN, CRM},
    "manage_groups": {ADMIN, CRM, EVENTS},
    "manage_events": {ADMIN, CRM, EVENTS},
    "checkin": {ADMIN, CRM, EVENTS},
    "email": {ADMIN, CRM, EVENTS},
    "finance": {ADMIN, FINANCE},
    "delete": {ADMIN},
    "import_people": {ADMIN},
    "admin": {ADMIN},
}
CAPABILITIES = sorted(_CAPS)


def register_capability(name, allowed):
    """Add a capability for a module, e.g. register_capability("memberships", {ADMIN, CRM})."""
    _CAPS[name] = set(allowed)
    CAPABILITIES[:] = sorted(_CAPS)


class Capabilities:
    """Attribute access for templates: {% if can.finance %}."""

    def __init__(self, allowed):
        self._allowed = frozenset(allowed)

    def __getattr__(self, name):
        if name.startswith("_"):
            raise AttributeError(name)
        return name in self._allowed

    def __contains__(self, name):
        return name in self._allowed

    def __iter__(self):
        return iter(sorted(self._allowed))


def user_roles(user):
    if user is None or not user.is_authenticated or not user.is_active:
        return set()
    cached = getattr(user, "_crm_roles", None)
    if cached is None:
        cached = set(user.groups.values_list("name", flat=True))
        if user.is_superuser:
            cached.add(ADMIN)
        user._crm_roles = cached
    return cached


def _off():
    from core.sections import off_capabilities

    return off_capabilities()


def capabilities(user):
    roles = user_roles(user)
    if not roles:
        return Capabilities(())
    off = _off()
    return Capabilities(cap for cap, allowed in _CAPS.items() if roles & allowed and cap not in off)


def has(user, cap):
    if cap not in _CAPS:
        raise ValueError(f"unknown capability {cap}")
    return bool(user_roles(user) & _CAPS[cap]) and cap not in _off()


def require(cap):
    """View decorator: 403 unless the user's roles grant `cap`."""

    def deco(view):
        @wraps(view)
        def wrapped(request, *args, **kwargs):
            if not has(request.user, cap):
                raise PermissionDenied
            return view(request, *args, **kwargs)

        return wrapped

    return deco
