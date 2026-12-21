"""Staff roles and what each one may do.

The temple has admins and volunteers. Volunteers get one or more coordinator
roles. Roles are Django groups with these names, so an admin can change a
person's role on the Users screen. Mirrors config/iskcon/access-profiles.json.
"""
from functools import wraps

from django.core.exceptions import PermissionDenied

ADMIN = "Admin"
CRM = "CRM coordinator"
EVENTS = "Event coordinator"
FINANCE = "Finance coordinator"
ROLES = [ADMIN, CRM, EVENTS, FINANCE]

ROLE_HELP = {
    ADMIN: "Everything, including users, settings, imports, deletes and the audit log.",
    CRM: "Add and edit people and families, notes, groups, events, check-in and email.",
    EVENTS: "Add and edit people, groups, events, check-in and email.",
    FINANCE: "Deposits, donations, pledges, funds, statements and giving reports.",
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


def capabilities(user):
    roles = user_roles(user)
    return Capabilities(cap for cap, allowed in _CAPS.items() if roles & allowed)


def has(user, cap):
    if cap not in _CAPS:
        raise ValueError(f"unknown capability {cap}")
    return bool(user_roles(user) & _CAPS[cap])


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
