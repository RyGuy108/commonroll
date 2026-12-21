"""People reports. Everyone signed in can see them; nothing financial here."""
import calendar
import csv
from datetime import date, datetime, time, timedelta

from django.core.paginator import Paginator
from django.db.models import Count, Min, Prefetch, Q
from django.db.models.functions import Lower
from django.http import HttpResponse
from django.shortcuts import render
from django.utils import timezone

from core import choices
from core.models import TempleSettings
from events.models import Attendance, Event, EventType
from groups.models import Membership, TempleGroup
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
            "groups": TempleGroup.objects.filter(active=True).only("id", "name"),
            "today": date.today(),
        },
    )


def directory(request):
    families = (
        Family.objects.filter(active=True)
        .order_by(Lower("name"), "pk")
        .prefetch_related(
            Prefetch(
                "members",
                queryset=Person.objects.exclude(status__in=choices.inactive_statuses()).only(
                    "id", "family_id", "first_name", "last_name", "spiritual_name", "family_role", "mobile", "email"
                ),
            )
        )
    )
    order = choices.order_of(choices.FAMILY_ROLE)
    rows = []
    for fam in families:
        members = sorted(fam.members.all(), key=lambda p: (order.get(p.family_role, len(order)), p.first_name))
        if members:
            rows.append((fam, members))
    return render(request, "reports/directory.html", {"title": "Directory", "rows": rows, "printed": timezone.localdate()})


def people_csv(request):
    f = _filters(request)
    fields = list(CustomField.objects.filter(applies_to="person", active=True))
    qs = _filtered_people(f).select_related("family").order_by(Lower("last_name"), Lower("first_name"), "pk")
    response = _csv_response("people.csv")
    t = TempleSettings.load().terms
    second = [t.spiritual_label] if t.spiritual_name else []
    w = csv.writer(response)
    w.writerow(
        ["ID", "First name", "Last name"] + second + [t.household, f"{t.household} role", "Status", "Email", "Mobile",
         "Work phone", "Birthday", "Birth year", "First visit", "Member since", "Email OK", "Text OK", "Photo OK",
         "Contact source"] + [cf.label for cf in fields]
    )
    for p in qs.iterator(chunk_size=500):
        custom = p.custom or {}
        w.writerow(
            [p.pk, p.first_name, p.last_name] + ([p.spiritual_name] if second else []) + [p.family.name if p.family_id else "",
             p.get_family_role_display() if p.family_role else "", p.get_status_display(), p.email, p.mobile,
             p.work_phone, p.birthday, p.birth_year or "", p.first_visit or "", p.joined_on or "",
             _yes(p.email_ok), _yes(p.text_ok), _yes(p.photo_ok), p.contact_source]
            + [custom.get(cf.key, "") for cf in fields]
        )
    return response


def families_csv(request):
    f = _filters(request)
    any_filter = f["status"] or f["consent"] or f["group"]
    qs = Family.objects.filter(active=True)
    if any_filter:
        qs = qs.filter(pk__in=_filtered_people(f).exclude(family=None).values("family_id"))
    inactive = choices.inactive_statuses()
    qs = qs.order_by(Lower("name"), "pk").annotate(
        n_members=Count("members", filter=~Q(members__status__in=inactive), distinct=True),
        n_email=Count("members", filter=Q(members__email_ok=True) & ~Q(members__status__in=inactive), distinct=True),
        n_text=Count("members", filter=Q(members__text_ok=True) & ~Q(members__status__in=inactive), distinct=True),
        n_photo=Count("members", filter=Q(members__photo_ok=True) & ~Q(members__status__in=inactive), distinct=True),
    ).prefetch_related(Prefetch("members", queryset=Person.objects.exclude(status__in=choices.inactive_statuses()).only("id", "family_id", "first_name")))
    response = _csv_response("families.csv")
    w = csv.writer(response)
    w.writerow(
        ["ID", "Family", "Address", "Address line 2", "City", "State", "ZIP", "Country", "Home phone", "Email",
         "Anniversary", "People", "Members", "Email OK people", "Text OK people", "Photo OK people"]
    )
    for fam in qs:
        w.writerow(
            [fam.pk, fam.name, fam.address1, fam.address2, fam.city, fam.state, fam.zip_code, fam.country,
             fam.home_phone, fam.email, fam.anniversary or "", fam.n_members,
             "; ".join(p.first_name for p in fam.members.all()), fam.n_email, fam.n_text, fam.n_photo]
        )
    return response


def _month(request):
    value = request.GET.get("month", "")
    return int(value) if value.isdigit() and 1 <= int(value) <= 12 else date.today().month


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
    today = date.today()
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
    today = date.today()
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
    w = csv.writer(response)
    w.writerow(["Group", "Kind", "Role", "First name", "Last name", "Status", "Email", "Mobile", "Email OK", "Text OK", "Photo OK", "Joined"])
    for m in qs.iterator(chunk_size=500):
        p = m.person
        w.writerow(
            [m.group.name, m.group.get_kind_display(), m.role, p.first_name, p.last_name, p.get_status_display(),
             p.email, p.mobile, _yes(p.email_ok), _yes(p.text_ok), _yes(p.photo_ok), m.joined_on]
        )
    return response
