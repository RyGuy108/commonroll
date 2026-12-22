"""Modules: optional parts of the CRM that plug themselves in.

A module is an ordinary Django app. In its AppConfig.ready() it calls
`register()` with what it adds: its URLs, a section so each organization
can switch it on, menu items, panels for the person page, API resources
and the capability that guards it. Nothing else in the CRM imports the
module, so removing its app removes it cleanly.

Built-in modules are listed in settings.CRM_MODULES. Others are added with
the CRM_EXTRA_APPS environment variable. See docs/MODULES.md.
"""
from dataclasses import dataclass, field


@dataclass
class Module:
    key: str
    label: str
    urls: str = ""                 # dotted path of the module's urlconf
    prefix: str = ""               # where the urls go, e.g. "memberships/"
    nav: list = field(default_factory=list)            # (label, url name, capability or "")
    person_panels: list = field(default_factory=list)  # templates shown on a person's page (context: p)
    page_objects: object = None    # callable -> {url name: kwargs}, for pages that need an object in their URL
    api: list = field(default_factory=list)            # api.resources.Resource objects


MODULES = {}


def register(module, section=None, capabilities=None):
    """Add a module. `section` is a core.sections.Section; `capabilities` maps a capability to the roles that get it."""
    from accounts import roles

    from . import sections

    MODULES[module.key] = module
    if section is not None:
        sections.register(section)
    for cap, allowed in (capabilities or {}).items():
        roles.register_capability(cap, allowed)
    return module


def all_modules():
    return list(MODULES.values())


def _on(module, off):
    return module.key not in off


def nav(capabilities, off):
    """Menu items of the modules that are switched on, for what this user may do."""
    out = []
    for m in MODULES.values():
        if _on(m, off):
            out += [(label, name) for label, name, cap in m.nav if not cap or cap in capabilities]
    return out


def person_panels(off):
    return [t for m in MODULES.values() if _on(m, off) for t in m.person_panels]


def page_objects():
    out = {}
    for m in MODULES.values():
        if m.page_objects:
            out.update(m.page_objects())
    return out


def api_resources(off=()):
    return {r.name: r for m in MODULES.values() if _on(m, off) for r in m.api}
