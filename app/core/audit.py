"""Audit trail: every save and delete of the organization's records writes an AuditLog row.

Models opt in with `audited = True` on the class. Finance models list the
fields to compare so a changed amount always shows old and new values.
"""
import threading
from contextlib import contextmanager
from decimal import Decimal

from django.db.models.signals import post_delete, post_save, pre_save
from django.dispatch import receiver

from .middleware import current_user, current_via
from .models import AuditLog


def _plain(value):
    if isinstance(value, Decimal):
        return str(value)
    if hasattr(value, "isoformat"):
        return value.isoformat()
    if hasattr(value, "pk"):
        return value.pk
    return value


def _snapshot(instance):
    data = {}
    for field in instance._meta.concrete_fields:
        if field.name in {"created_at", "updated_at"}:
            continue
        data[field.name] = _plain(getattr(instance, field.attname))
    return data


def record(action, instance, summary=None, changes=None, actor=None):
    AuditLog.objects.create(
        actor=actor or current_user(),
        action=action,
        model=instance._meta.label_lower if hasattr(instance, "_meta") else str(instance),
        object_id=str(getattr(instance, "pk", "") or ""),
        summary=(summary or str(instance))[:255],
        changes=changes or {},
        via=current_via(),
    )


_quiet = threading.local()


@contextmanager
def paused():
    """Skip the audit log for changes made inside, e.g. filling a new install's lists at setup."""
    _quiet.on = getattr(_quiet, "on", 0) + 1
    try:
        yield
    finally:
        _quiet.on -= 1


def _audited(sender):
    return getattr(sender, "audited", False) and not getattr(_quiet, "on", 0)


@receiver(pre_save)
def _remember_old(sender, instance, **kwargs):
    if not _audited(sender) or not instance.pk:
        return
    try:
        old = sender.objects.get(pk=instance.pk)
    except sender.DoesNotExist:
        return
    instance._audit_before = _snapshot(old)


@receiver(post_save)
def _after_save(sender, instance, created, raw=False, **kwargs):
    if raw or not _audited(sender):
        return
    after = _snapshot(instance)
    if created:
        record("create", instance, changes={"new": after})
        return
    before = getattr(instance, "_audit_before", {})
    diff = {k: [before.get(k), v] for k, v in after.items() if before.get(k) != v}
    if diff:
        record("update", instance, changes=diff)


@receiver(post_delete)
def _after_delete(sender, instance, **kwargs):
    if _audited(sender):
        record("delete", instance, changes={"old": _snapshot(instance)})
