"""People reports. Everyone signed in can see them; nothing financial here."""
import calendar
from datetime import date, datetime, time, timedelta

from core import csvsafe
from django.core.paginator import Paginator
from django.db.models import Count, Min, Prefetch, Q
from django.db.models.functions import Lower
from django.http import HttpResponse
from django.shortcuts import render
from django.urls import reverse
from django.utils import timezone
from django.utils.html import escape
from django.utils.safestring import mark_safe

from core import choices
from core.models import OrgSettings
from events.models import Attendance, Event, EventType
from groups.models import Membership, Group
from people.models import CustomField, Family, Person

CONSENTS = {"email_ok": "Email OK", "text_ok": "Text OK", "photo_ok": "Photo OK"}


def _yes(value):
    return "yes" if value else ""


def _csv_response(filename):
    response = HttpResponse(content_type="text/csv; charset=utf-8")
    response["Content-Disposition"] = f'attachment; filename="{filename}"'
    response.write("\ufeff")  # so Excel reads names with accents correctly
    return response


def _filters(request):
    status = request.GET.get("status", "")
    consent = request.GET.get("consent", "")
    group = request.GET.get("group", "")
    return {
        "status": status if status in dict(choices.choices(choices.STATUS)) else "",
        "consent": consent if consent in CONSENTS else "",
        "group": group if group.isdigit() else "",
    }


def _filtered_people(f):
    qs = Person.objects.all()
    if f["status"]:
        qs = qs.filter(status=f["status"])
    else:
        qs = qs.exclude(status__in=choices.inactive_statuses())
    if f["consent"]:
        qs = qs.filter(**{f["consent"]: True})
    if f["group"]:
        qs = qs.filter(memberships__group_id=f["group"]).distinct()
    return qs


def home(request):
    return render(
        request,
        "reports/home.html",
        {
            "title": "Reports",
            "statuses": choices.choices(choices.STATUS),
            "consents": CONSENTS.items(),
            "groups": Group.objects.filter(active=True).only("id", "name"),
            "today": timezone.localdate(),
        },
    )


def directory(request):
    """The whole directory on one page, for printing.

    Thousands of entries, so the rows are read as plain values and the HTML
    is put together here instead of in the template loop, which is several
    times slower at this size.
    """
    terms = OrgSettings.load().terms
    order = choices.order_of(choices.FAMILY_ROLE)
    members = {}
    people = Person.objects.exclude(status__in=choices.inactive_statuses()).filter(family__active=True).values_list(
        "family_id", "first_name", "last_name", "spiritual_name", "family_role", "mobile")
    for fam_id, first, last, second, role, mobile in people.iterator(chunk_size=2000):
        members.setdefault(fam_id, []).append((order.get(role, len(order)), first, last, second, mobile))
    url = reverse("people:family", args=[0])[:-2]
    families = Family.objects.filter(active=True).order_by(Lower("name"), "pk").values_list(
        "pk", "name", "address1", "address2", "city", "state", "zip_code", "home_phone", "email")
    out, count = [], 0
    for pk, name, address1, address2, city, state, zip_code, home_phone, email in families.iterator(chunk_size=2000):
        mine = members.get(pk)
        if not mine:
            continue
        count += 1
        line3 = " ".join(x for x in [f"{city}," if city else "", state, zip_code] if x).strip(", ")
        out.append(f'<section class="dir-entry"><h3><a href="{url}{pk}/">{escape(name)}</a></h3>')
        out += [f"<div>{escape(line)}</div>" for line in (address1, address2, line3) if line]
        if home_phone:
            out.append(f"<div>Home {escape(home_phone)}</div>")
        if email:
            out.append(f"<div>{escape(email)}</div>")
        out.append('<ul class="list-plain">')
        for _, first, last, second, mobile in sorted(mine, key=lambda m: (m[0], m[1])):
            item = escape(first)
            if last and last not in name:
                item += f" {escape(last)}"
            if terms.spiritual_name and second:
                item += f' <span class="muted">({escape(second)})</span>'
            if mobile:
                item += f' <span class="muted nowrap">{escape(mobile)}</span>'
            out.append(f"<li>{item}</li>")
        out.append("</ul></section>")
    return render(request, "reports/directory.html", {
        "title": "Directory", "entries": mark_safe("".join(out)), "count": count, "printed": timezone.localdate(),
    })


def people_csv(request):
    f = _filters(request)
    fields = list(CustomField.objects.filter(applies_to="person", active=True))
    t = OrgSettings.load().terms
    second = [t.spiritual_label] if t.spiritual_name else []
    statuses = {c.key: c.label for c in choices.items(choices.STATUS)}
    roles = {c.key: c.label for c in choices.items(choices.FAMILY_ROLE)}
    response = _csv_response("people.csv")
    w = csvsafe.writer(response)
    w.writerow(
        ["ID", "First name", "Last name"] + second + [t.household, f"{t.household} role", "Status", "Email", "Mobile",
         "Work phone", "Birthday", "Birth year", "First visit", "Member since", "Email OK", "Text OK", "Photo OK",
         "Contact source"] + [cf.label for cf in fields]
    )
    # Plain rows instead of model objects: about four times faster for ten thousand people.
    rows = _filtered_people(f).order_by(Lower("last_name"), Lower("first_name"), "pk").values_list(
        "pk", "first_name", "last_name", "spiritual_name", "family__name", "family_role", "status", "email", "mobile",
        "work_phone", "birth_month", "birth_day", "birth_year", "first_visit", "joined_on", "email_ok", "text_ok", "photo_ok",
        "contact_source", "custom")
    for (pk, first, last, spiritual, family, role, status, email, mobile, work, b_month, b_day, b_year, first_visit, joined,
         email_ok, text_ok, photo_ok, source, custom) in rows.iterator(chunk_size=2000):
        custom = custom or {}
        w.writerow(
            [pk, first, last] + ([spiritual] if second else []) + [
                family or "", (roles.get(role) or choices.label(choices.FAMILY_ROLE, role)) if role else "",
                statuses.get(status) or choices.label(choices.STATUS, status), email, mobile, work,
                f"{calendar.month_name[b_month]} {b_day}" if b_month and b_day else "", b_year or "", first_visit or "",
                joined or "", _yes(email_ok), _yes(text_ok), _yes(photo_ok), source]
            + [custom.get(cf.key, "") for cf in fields]
        )
    return response


def families_csv(request):
    f = _filters(request)
    any_filter = f["status"] or f["consent"] or f["group"]
    qs = Family.objects.filter(active=True)
    if any_filter:
        qs = qs.filter(pk__in=_filtered_people(f).exclude(family=None).values("family_id"))
    # One pass over the people instead of four counting joins and a prefetch.
    counts = {}
    people = Person.objects.exclude(status__in=choices.inactive_statuses()).filter(family__isnull=False)
    if any_filter:
        people = people.filter(family__in=qs)
    for fam_id, first, email_ok, text_ok, photo_ok in people.order_by(*Person._meta.ordering).values_list(
            "family_id", "first_name", "email_ok", "text_ok", "photo_ok").iterator(chunk_size=2000):
        c = counts.setdefault(fam_id, [[], 0, 0, 0])
        c[0].append(first)
        c[1] += email_ok
        c[2] += text_ok
        c[3] += photo_ok
    response = _csv_response("families.csv")
    w = csvsafe.writer(response)
    w.writerow(
        ["ID", "Family", "Address", "Address line 2", "City", "State", "ZIP", "Country", "Home phone", "Email",
         "Anniversary", "People", "Members", "Email OK people", "Text OK people", "Photo OK people"]
    )
    rows = qs.order_by(Lower("name"), "pk").values_list(
        "pk", "name", "address1", "address2", "city", "state", "zip_code", "country", "home_phone", "email", "anniversary")
    for row in rows.iterator(chunk_size=2000):
        names, n_email, n_text, n_photo = counts.get(row[0], ([], 0, 0, 0))
        w.writerow([*row[:10], row[10] or "", len(names), "; ".join(names), n_email, n_text, n_photo])
    return response


def _month(request):
    value = request.GET.get("month", "")
    return int(value) if value.isdigit() and 1 <= int(value) <= 12 else timezone.localdate().month


def _months():
    return [(i, calendar.month_name[i]) for i in range(1, 13)]


def birthdays(request):
    month = _month(request)
    people = (
        Person.objects.exclude(status__in=choices.inactive_statuses())
        .filter(birth_month=month, birth_day__isnull=False)
        .select_related("family")
        .only("id", "first_name", "last_name", "spiritual_name", "birth_year", "birth_month", "birth_day", "family__name", "mobile")
        .order_by("birth_day", Lower("last_name"))
    )
    today = timezone.localdate()
    rows = []
    for p in people:
        turning = None
        if p.birth_year:
            turning = (today.year if month >= today.month else today.year + 1) - p.birth_year
        rows.append((p, turning))
    return render(
        request,
        "reports/birthdays.html",
        {"title": f"Birthdays in {calendar.month_name[month]}", "rows": rows, "month": month, "months": _months()},
    )


def anniversaries(request):
    month = _month(request)
    families = Family.objects.filter(active=True, anniversary__month=month).order_by("anniversary__day", Lower("name"))
    today = timezone.localdate()
    rows = [(f, (today.year if month >= today.month else today.year + 1) - f.anniversary.year) for f in families]
    return render(
        request,
        "reports/anniversaries.html",
        {"title": f"Anniversaries in {calendar.month_name[month]}", "rows": rows, "month": month, "months": _months()},
    )


def _date(value, default):
    try:
        return date.fromisoformat(value)
    except (TypeError, ValueError):
        return default


def attendance(request):
    today = timezone.localdate()
    start = _date(request.GET.get("start"), today - timedelta(days=90))
    end = _date(request.GET.get("end"), today)
    if end < start:
        start, end = end, start
    kind = request.GET.get("type", "")
    tz = timezone.get_current_timezone()
    lo = datetime.combine(start, time.min, tzinfo=tz)
    hi = datetime.combine(end + timedelta(days=1), time.min, tzinfo=tz)

    events = Event.objects.filter(starts_at__gte=lo, starts_at__lt=hi, cancelled=False).select_related("event_type")
    checkins = Attendance.objects.filter(event__starts_at__gte=lo, event__starts_at__lt=hi, event__cancelled=False)
    ever = Attendance.objects.filter(event__cancelled=False)
    if kind.isdigit():
        events = events.filter(event_type_id=kind)
        checkins = checkins.filter(event__event_type_id=kind)
        ever = ever.filter(event__event_type_id=kind)
    events = events.annotate(checked_in=Count("attendance")).order_by("starts_at")

    ranked = list(checkins.values("person").annotate(n=Count("id")).order_by("-n")[:50])
    first_rows = list(
        ever.values("person").annotate(first=Min("event__starts_at")).filter(first__gte=lo, first__lt=hi).order_by("first")
    )
    ids = {r["person"] for r in ranked} | {r["person"] for r in first_rows}
    people = Person.objects.in_bulk(ids, field_name="pk") if ids else {}
    event_list = list(events)
    context = {
        "title": "Attendance",
        "start": start,
        "end": end,
        "kind": kind,
        "types": EventType.objects.all(),
        "events": event_list,
        "total_checkins": sum(e.checked_in for e in event_list),
        "ranked": [(people[r["person"]], r["n"]) for r in ranked if r["person"] in people],
        "first_timers": [(people[r["person"]], r["first"]) for r in first_rows if r["person"] in people],
    }
    return render(request, "reports/attendance.html", context)


def consent(request):
    active = Person.objects.exclude(status__in=choices.inactive_statuses())
    counts = active.aggregate(
        total=Count("id"),
        n_email_ok=Count("id", filter=Q(email_ok=True)),
        n_text_ok=Count("id", filter=Q(text_ok=True)),
        n_photo_ok=Count("id", filter=Q(photo_ok=True)),
        with_email=Count("id", filter=~Q(email="")),
        email_no_ok=Count("id", filter=~Q(email="") & Q(email_ok=False)),
        ok_no_email=Count("id", filter=Q(email="") & Q(email_ok=True)),
        mobile_no_ok=Count("id", filter=~Q(mobile="") & Q(text_ok=False)),
    )
    missing = active.exclude(email="").filter(email_ok=False).select_related("family").order_by(Lower("last_name"), Lower("first_name"))
    page = Paginator(missing, 50).get_page(request.GET.get("page"))
    return render(request, "reports/consent.html", {"title": "Consent summary", "c": counts, "page": page})


def group_rosters_csv(request):
    group = request.GET.get("group", "")
    qs = Membership.objects.filter(group__active=True).select_related("group", "person")
    if group.isdigit():
        qs = qs.filter(group_id=group)
    qs = qs.order_by(Lower("group__name"), "group_id", Lower("person__last_name"), Lower("person__first_name"))
    response = _csv_response("group-rosters.csv")
    w = csvsafe.writer(response)
    w.writerow(["Group", "Kind", "Role", "First name", "Last name", "Status", "Email", "Mobile", "Email OK", "Text OK", "Photo OK", "Joined"])
    for m in qs.iterator(chunk_size=500):
        p = m.person
        w.writerow(
            [m.group.name, m.group.get_kind_display(), m.role, p.first_name, p.last_name, p.get_status_display(),
             p.email, p.mobile, _yes(p.email_ok), _yes(p.text_ok), _yes(p.photo_ok), m.joined_on]
        )
    return response
