"""The organization's own lists (statuses, kinds of group, household roles).

During a request each list is read once and kept until the request ends
(or a list item is saved), so labels used many times on a page cost one
query. Outside a request nothing is kept.
"""
import threading

from django.db.models.signals import post_delete, post_save

_local = threading.local()

STATUS, GROUP_KIND, FAMILY_ROLE = "status", "group_kind", "family_role"


def start_request_cache():
    _local.cache = {}


def end_request_cache():
    _local.cache = None


def clear_cache(**kwargs):
    if getattr(_local, "cache", None) is not None:
        _local.cache = {}


def request_cached(key):
    cache = getattr(_local, "cache", None)
    return cache.get(key) if cache is not None else None


def request_cache_put(key, value):
    cache = getattr(_local, "cache", None)
    if cache is not None:
        cache[key] = value
    return value


def request_cache_forget(key):
    cache = getattr(_local, "cache", None)
    if cache is not None:
        cache.pop(key, None)


def items(list_name):
    """Every item of a list, in order, including ones no longer in use."""
    cache = getattr(_local, "cache", None)
    if cache is not None and list_name in cache:
        return cache[list_name]
    from .models import Choice

    rows = list(Choice.objects.filter(list=list_name).order_by("order", "pk"))
    if cache is not None:
        cache[list_name] = rows
    return rows


def choices(list_name, current=None):
    """(key, label) pairs for a picker: items in use, plus `current` if it is turned off."""
    return [(c.key, c.label) for c in items(list_name) if c.active or c.key == current]


def label(list_name, key):
    if not key:
        return ""
    for c in items(list_name):
        if c.key == key:
            return c.label
    return key.replace("-", " ").replace("_", " ").capitalize()


def default(list_name, fallback=""):
    live = [c for c in items(list_name) if c.active]
    for c in live:
        if c.is_default:
            return c.key
    return live[0].key if live else fallback


def default_status():
    return default(STATUS, "guest")


def default_group_kind():
    return default(GROUP_KIND, "other")


def inactive_statuses():
    return [c.key for c in items(STATUS) if c.means_inactive]


def order_of(list_name):
    return {c.key: i for i, c in enumerate(items(list_name))}


def install_preset(org_type, replace=False):
    """Add the usual items for `org_type`. Items already there are kept unless `replace`."""
    from .models import Choice
    from .presets import lists_for

    for list_name, rows in lists_for(org_type).items():
        if replace:
            keys = {row[0] for row in rows}
            used = in_use(list_name)
            Choice.objects.filter(list=list_name).exclude(key__in=keys | used).delete()
            Choice.objects.filter(list=list_name).update(active=False, is_default=False)
        for order, row in enumerate(rows):
            key, text, flags = (row + (set(),))[:3]
            obj, created = Choice.objects.get_or_create(
                list=list_name, key=key,
                defaults={"label": text, "order": order, "is_default": "default" in flags,
                          "means_inactive": "inactive" in flags},
            )
            if replace and not created:
                obj.label, obj.order, obj.active = text, order, True
                obj.is_default, obj.means_inactive = "default" in flags, "inactive" in flags
                obj.save()
    clear_cache()


def in_use(list_name):
    """Keys of a list that some record holds."""
    from groups.models import TempleGroup
    from people.models import Person

    if list_name == STATUS:
        values = Person.objects.values_list("status", flat=True)
    elif list_name == FAMILY_ROLE:
        values = Person.objects.exclude(family_role="").values_list("family_role", flat=True)
    else:
        values = TempleGroup.objects.values_list("kind", flat=True)
    return set(values.distinct())


def connect():
    from .models import Choice

    post_save.connect(clear_cache, sender=Choice, dispatch_uid="choices-cache")
    post_delete.connect(clear_cache, sender=Choice, dispatch_uid="choices-cache-del")
