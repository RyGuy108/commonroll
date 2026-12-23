"""The Admin area: settings, extra fields, the audit log and backups."""
import json
from datetime import date, datetime, time, timedelta

from django.contrib import messages
from django.contrib.auth.models import User
from django.core.paginator import Paginator
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone

import config
from accounts.roles import require
from people.models import CustomField

from . import backups
from .audit import record
from .forms import CustomFieldForm, OrgSettingsForm
from . import checklist
from .models import AuditLog, OrgLogo, OrgSettings


@require("admin")
def admin_home(request):
    files = backups.latest()
    for f in files or []:
        f["modified"] = datetime.fromtimestamp(f["modified"], tz=timezone.get_current_timezone())
    return render(
        request,
        "core/admin/home.html",
        {"title": "Admin", "backups": files, "backup_dir": backups.backup_dir(), "todo": checklist.todo(OrgSettings.load()), "version": config.__version__},
    )


@require("admin")
def org_settings(request):
    obj = OrgSettings.load()
    names = [*OrgSettingsForm.Meta.fields, "sections_off", "sections_on", "logo_version"]
    before = {n: str(getattr(obj, n)) for n in names}
    form = OrgSettingsForm(request.POST or None, request.FILES or None, instance=obj)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        changes = {n: [before[n], str(getattr(saved, n))] for n in names if str(getattr(saved, n)) != before[n]}
        if changes:
            record("update", saved, summary="Settings changed", changes=changes)
        messages.success(request, "Settings saved.")
        return redirect("core:settings")
    return render(request, "core/admin/settings.html", {"title": "Settings", "form": form})


def logo(request):
    """The uploaded logo. Open to everyone, like the sign-in page that shows it."""
    from django.http import Http404, HttpResponse

    row = OrgLogo.objects.first()
    if row is None:
        # No logo uploaded yet: the plain mark, in the organization's colour.
        from .colors import default_mark

        response = HttpResponse(default_mark(OrgSettings.load().accent_color), content_type="image/svg+xml")
    else:
        response = HttpResponse(bytes(row.data), content_type=row.content_type)
    # An SVG can carry scripts; this keeps one opened directly from running anything.
    response["Content-Security-Policy"] = "default-src 'none'; style-src 'unsafe-inline'; sandbox"
    response["X-Content-Type-Options"] = "nosniff"
    response["Cache-Control"] = "public, max-age=31536000, immutable" if request.GET.get("v") else "no-cache"
    return response


@require("admin")
def custom_fields(request):
    fields = CustomField.objects.all()
    return render(request, "core/admin/fields.html", {"title": "Extra fields", "fields": fields})


@require("admin")
def custom_field_edit(request, pk=None):
    obj = get_object_or_404(CustomField, pk=pk) if pk else None
    form = CustomFieldForm(request.POST or None, instance=obj)
    if request.method == "POST":
        if obj and "deactivate" in request.POST:
            obj.active = False
            obj.save(update_fields=["active"])
            messages.success(request, f"{obj.label} is no longer in use. Saved answers are kept.")
            return redirect("core:custom_fields")
        if form.is_valid():
            saved = form.save()
            messages.success(request, f"Saved {saved.label}.")
            return redirect("core:custom_fields")
    title = f"Edit {obj.label}" if obj else "Add an extra field"
    return render(request, "core/admin/field_form.html", {"title": title, "form": form, "obj": obj})


def _readable(value):
    if value is None or value == "":
        return "—"
    if isinstance(value, bool):
        return "yes" if value else "no"
    if isinstance(value, (dict, list)):
        return json.dumps(value, ensure_ascii=False)
    return str(value)


def change_rows(entry):
    """Turn an AuditLog's changes JSON into (field, old, new) rows."""
    data = entry.changes or {}
    if set(data) == {"new"} and isinstance(data["new"], dict):
        return [(k, "", _readable(v)) for k, v in data["new"].items() if v not in (None, "", [], {}, False)]
    if set(data) == {"old"} and isinstance(data["old"], dict):
        return [(k, _readable(v), "") for k, v in data["old"].items() if v not in (None, "", [], {}, False)]
    rows = []
    for k, v in data.items():
        if isinstance(v, list) and len(v) == 2:
            rows.append((k, _readable(v[0]), _readable(v[1])))
        else:
            rows.append((k, "", _readable(v)))
    return rows


def _day(value):
    try:
        return date.fromisoformat(value)
    except (TypeError, ValueError):
        return None


@require("admin")
def audit_log(request):
    qs = AuditLog.objects.select_related("actor")
    f = {k: request.GET.get(k, "").strip() for k in ("model", "action", "user", "start", "end", "object")}
    if f["model"]:
        qs = qs.filter(model=f["model"])
    if f["action"] in dict(AuditLog.ACTIONS):
        qs = qs.filter(action=f["action"])
    if f["user"].isdigit():
        qs = qs.filter(actor_id=f["user"])
    if f["object"]:
        qs = qs.filter(object_id=f["object"])
    tz = timezone.get_current_timezone()
    start, end = _day(f["start"]), _day(f["end"])
    if start:
        qs = qs.filter(at__gte=datetime.combine(start, time.min, tzinfo=tz))
    if end:
        qs = qs.filter(at__lt=datetime.combine(end + timedelta(days=1), time.min, tzinfo=tz))
    page = Paginator(qs, 50).get_page(request.GET.get("page"))
    entries = [(e, change_rows(e)) for e in page]
    return render(
        request,
        "core/admin/audit.html",
        {
            "title": "Audit log",
            "page": page,
            "entries": entries,
            "f": f,
            "models": AuditLog.objects.order_by("model").values_list("model", flat=True).distinct(),
            "actions": AuditLog.ACTIONS,
            "users": User.objects.filter(pk__in=AuditLog.objects.exclude(actor=None).values("actor_id")).order_by("username"),
        },
    )
