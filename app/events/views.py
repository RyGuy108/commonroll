import calendar
import re
from datetime import date, time, timedelta

from django.contrib import messages
from django.core.paginator import Paginator
from django.db import IntegrityError, transaction
from django.db.models import Count, OuterRef, Subquery
from django.db.models.functions import Coalesce
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.utils.text import slugify
from django.views.decorators.http import require_POST

from accounts.roles import require
from core import choices
from groups.csvutil import csv_response
from people.models import Person
from people.search import people_matching

from .forms import DEFAULT_MINUTES, DEFAULT_START, EventForm, EventTypeForm, WalkInForm, local_dt
from .models import Attendance, Event, EventType

PAGE = 50
RESULTS = 15
RECENT = 25


def _int(value):
    value = (value or "").strip()
    return int(value) if value.isdigit() else 0


def _inline(request):
    return request.headers.get("X-Inline") == "1"


def _today_bounds():
    today = timezone.localdate()
    start = local_dt(today, time.min)
    return today, start, local_dt(today + timedelta(days=1), time.min)


# Lists and calendar -----------------------------------------------------------------------------


def event_list(request):
    when = "past" if request.GET.get("when") == "past" else "upcoming"
    _, start, _ = _today_bounds()
    qs = Event.objects.select_related("event_type").annotate(checked_in=Count("attendance"))
    if when == "past":
        qs = qs.filter(starts_at__lt=start).order_by("-starts_at")
    else:
        qs = qs.filter(starts_at__gte=start).order_by("starts_at")
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    return render(request, "events/event_list.html", {"title": "Events", "page": page, "when": when})


def _parse_month(value):
    m = re.fullmatch(r"(\d{4})-(\d{1,2})", value or "")
    if m:
        year, month = int(m.group(1)), int(m.group(2))
        if 1900 <= year <= 2200 and 1 <= month <= 12:
            return year, month
    today = timezone.localdate()
    return today.year, today.month


def calendar_view(request):
    year, month = _parse_month(request.GET.get("month"))
    first = date(year, month, 1)
    nxt = date(year + (month == 12), month % 12 + 1, 1)
    prev = (first - timedelta(days=1)).replace(day=1)
    events = Event.objects.filter(
        starts_at__gte=local_dt(first, time.min), starts_at__lt=local_dt(nxt, time.min)
    ).order_by("starts_at")
    by_day = {}
    for e in events:
        by_day.setdefault(timezone.localtime(e.starts_at).date(), []).append(e)
    weeks = [
        [{"day": d, "in_month": d.month == month, "events": by_day.get(d, []) if d.month == month else []} for d in week]
        for week in calendar.Calendar(firstweekday=6).monthdatescalendar(year, month)
    ]
    return render(
        request,
        "events/calendar.html",
        {
            "title": first.strftime("%B %Y"),
            "month": first,
            "weeks": weeks,
            "prev": f"{prev:%Y-%m}",
            "next": f"{nxt:%Y-%m}",
            "this_month": f"{timezone.localdate():%Y-%m}",
            "today": timezone.localdate(),
            "day_names": ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"],
        },
    )


# One event --------------------------------------------------------------------------------------


def event_detail(request, pk):
    event = get_object_or_404(Event.objects.select_related("event_type", "group"), pk=pk)
    qs = event.attendance.select_related("person", "checked_in_by").order_by("-checked_in_at")
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    return render(request, "events/event_detail.html", {"title": event.title, "e": event, "page": page, "day": _event_day(event)})


def _type_defaults():
    return {
        str(t.pk): {"name": t.name, "start": t.default_start.strftime("%H:%M") if t.default_start else "", "minutes": t.default_minutes}
        for t in EventType.objects.all()
    }


@require("manage_events")
def event_edit(request, pk=None):
    event = get_object_or_404(Event, pk=pk) if pk else None
    initial = {}
    if event is None:
        initial["date"] = request.GET.get("date") or timezone.localdate()
        if request.GET.get("type", "").isdigit():
            initial["event_type"] = request.GET["type"]
    form = EventForm(request.POST or None, instance=event, initial=initial)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Saved {saved.title}.")
        return redirect(saved)
    return render(
        request,
        "events/event_form.html",
        {"title": f"Edit {event.title}" if event else "Add event", "form": form, "e": event, "type_defaults": _type_defaults()},
    )


@require("manage_events")
@require_POST
def event_cancel(request, pk):
    event = get_object_or_404(Event, pk=pk)
    event.cancelled = request.POST.get("restore") != "1"
    event.save(update_fields=["cancelled"])
    messages.success(request, f"{'Cancelled' if event.cancelled else 'Restored'} {event.title}.")
    return redirect(event)


def attendance_csv(request, pk):
    event = get_object_or_404(Event, pk=pk)
    rows = (
        [
            a.person.first_name, a.person.last_name, a.person.mobile, a.person.email,
            timezone.localtime(a.checked_in_at).strftime("%Y-%m-%d %H:%M"),
            (a.checked_in_by.get_full_name() or a.checked_in_by.get_username()) if a.checked_in_by else "",
            "yes" if a.person.first_visit == timezone.localtime(event.starts_at).date() else "",
        ]
        for a in event.attendance.select_related("person", "checked_in_by").order_by("checked_in_at")
    )
    day = timezone.localtime(event.starts_at)
    return csv_response(
        f"{slugify(event.title) or 'event'}-{day:%Y-%m-%d}-attendance.csv",
        ["First name", "Last name", "Mobile", "Email", "Checked in", "Checked in by", "First visit"],
        rows,
    )


@require("checkin")
@require_POST
def attendance_remove(request, pk, aid):
    att = get_object_or_404(Attendance.objects.select_related("person"), pk=aid, event_id=pk)
    name = att.person.full_name
    att.delete()
    messages.success(request, f"Removed {name}'s check-in.")
    return redirect("events:detail", pk=pk)


# Event types ------------------------------------------------------------------------------------


@require("manage_events")
def type_list(request):
    form = EventTypeForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Added {saved.name}.")
        return redirect("events:types")
    types = EventType.objects.annotate(used=Count("events")).order_by("name")
    return render(request, "events/type_list.html", {"title": "Event types", "types": types, "form": form})


@require("manage_events")
def type_edit(request, pk):
    etype = get_object_or_404(EventType, pk=pk)
    form = EventTypeForm(request.POST or None, instance=etype)
    if request.method == "POST" and form.is_valid():
        form.save()
        messages.success(request, f"Saved {etype.name}.")
        return redirect("events:types")
    return render(
        request, "events/type_form.html", {"title": f"Edit {etype.name}", "form": form, "t": etype, "used": etype.events.exists()}
    )


@require("manage_events")
@require_POST
def type_delete(request, pk):
    etype = get_object_or_404(EventType, pk=pk)
    if etype.events.exists():
        messages.error(request, f"{etype.name} is used by events, so it can't be deleted.")
    else:
        etype.delete()
        messages.success(request, f"Deleted {etype.name}.")
    return redirect("events:types")


# Check-in ---------------------------------------------------------------------------------------


@require("checkin")
def checkin_today(request):
    today, start, end = _today_bounds()
    events = list(
        Event.objects.filter(starts_at__gte=start, starts_at__lt=end, cancelled=False)
        .annotate(checked_in=Count("attendance"))
        .order_by("starts_at")
    )
    if len(events) == 1:
        return redirect("events:checkin", pk=events[0].pk)
    return render(
        request,
        "events/checkin_pick.html",
        {"title": "Check-in", "events": events, "today": today, "types": EventType.objects.all() if not events else []},
    )


@require("manage_events")
@require_POST
def checkin_start(request):
    """Start today's event in one tap from the check-in screen."""
    today = timezone.localdate()
    tid = request.POST.get("type", "")
    etype = EventType.objects.filter(pk=tid).first() if tid.isdigit() else None
    title = etype.name if etype else ((request.POST.get("title") or "").strip()[:140] or "Sunday Feast")
    starts = local_dt(today, (etype.default_start if etype and etype.default_start else DEFAULT_START))
    minutes = etype.default_minutes if etype else DEFAULT_MINUTES
    event = Event.objects.create(event_type=etype, title=title, starts_at=starts, ends_at=starts + timedelta(minutes=minutes))
    return redirect("events:checkin", pk=event.pk)


def _event_day(event):
    return timezone.localtime(event.starts_at).date()


def _board(event):
    """Counts, the group roster and the latest check-ins."""
    day = _event_day(event)
    att = event.attendance
    ctx = {
        "e": event,
        "count": att.count(),
        "first_timers": att.filter(person__first_visit=day).count(),
        "recent": list(att.select_related("person", "checked_in_by").order_by("-checked_in_at", "-pk")[:RECENT]),
    }
    if event.group_id:
        checked = dict(att.filter(person__memberships__group_id=event.group_id).values_list("person_id", "checked_in_at"))
        roster = list(
            Person.objects.filter(memberships__group_id=event.group_id).only("id", "first_name", "last_name").order_by("first_name", "last_name")
        )
        ctx["roster"] = [(p, checked.get(p.pk)) for p in roster]
        ctx["roster_count"] = len(checked)
    return ctx


def _results(event, q):
    if len(q.strip()) < 2:
        return []
    family_size = (
        Person.objects.filter(family_id=OuterRef("family_id")).order_by().values("family_id").annotate(c=Count("pk")).values("c")
    )
    checked = Attendance.objects.filter(event=event, person_id=OuterRef("pk")).values("checked_in_at")[:1]
    qs = people_matching(q).annotate(family_size=Coalesce(Subquery(family_size), 0), checked_at=Subquery(checked))
    return list(qs[:RESULTS])


@require("checkin")
def checkin_page(request, pk):
    event = get_object_or_404(Event.objects.select_related("group"), pk=pk)
    q = request.GET.get("q", "").strip()
    ctx = {
        "title": f"Check-in: {event.title}",
        "q": q,
        "results": _results(event, q),
        "walkin": WalkInForm(),
        **_board(event),
    }
    return render(request, "events/checkin.html", ctx)


@require("checkin")
def checkin_search(request, pk):
    event = get_object_or_404(Event, pk=pk)
    q = request.GET.get("q", "").strip()
    return render(request, "events/_results.html", {"e": event, "q": q, "results": _results(event, q)})


@require("checkin")
def checkin_board(request, pk):
    event = get_object_or_404(Event.objects.select_related("group"), pk=pk)
    return render(request, "events/_board.html", _board(event))


def _check_in(event, people, user):
    """Check people in; anyone already checked in is left as is. Returns the newly checked-in."""
    done = set(Attendance.objects.filter(event=event, person__in=people).values_list("person_id", flat=True))
    added = []
    for person in people:
        if person.pk in done:
            continue
        try:
            with transaction.atomic():
                Attendance.objects.create(event=event, person=person, checked_in_by=user)
        except IntegrityError:
            continue  # Another volunteer checked them in a moment ago.
        added.append(person)
    return added


def _names(people):
    names = [p.full_name for p in people]
    if len(names) <= 2:
        return " and ".join(names)
    return ", ".join(names[:-1]) + " and " + names[-1]


def _after_checkin(request, event, note):
    if _inline(request):
        if request.POST.get("back") == "walkin":
            return render(request, "events/_walkin.html", {"e": event, "walkin": WalkInForm(), "note": note, "refresh": True})
        return render(request, "events/_board.html", {**_board(event), "note": note})
    messages.success(request, note)
    return redirect("events:checkin", pk=event.pk)


@require("checkin")
@require_POST
def checkin_add(request, pk):
    event = get_object_or_404(Event.objects.select_related("group"), pk=pk)
    person = get_object_or_404(Person.objects.select_related("family"), pk=_int(request.POST.get("person")))
    people = [person]
    if request.POST.get("family") == "1" and person.family_id:
        people = list(Person.objects.filter(family_id=person.family_id).order_by("pk"))
    added = _check_in(event, people, request.user)
    if added:
        note = f"Checked in {_names(added)}."
    else:
        note = f"{person.full_name if len(people) == 1 else 'Everyone in ' + person.family.name} was already checked in."
    return _after_checkin(request, event, note)


@require("checkin")
@require_POST
def checkin_undo(request, pk):
    event = get_object_or_404(Event.objects.select_related("group"), pk=pk)
    person = get_object_or_404(Person, pk=_int(request.POST.get("person")))
    deleted, _ = Attendance.objects.filter(event=event, person=person).delete()
    note = f"Undid {person.full_name}'s check-in." if deleted else f"{person.full_name} wasn't checked in."
    return _after_checkin(request, event, note)


def _possible_duplicates(email, mobile):
    qs = Person.objects.none()
    if email:
        qs |= Person.objects.filter(email__iexact=email)
    d = re.sub(r"\D", "", mobile or "")[-10:]
    if len(d) >= 7:
        qs |= Person.objects.filter(phone_digits__contains=d)
    return list(qs.select_related("family")[:5])


@require("checkin")
@require_POST
def walkin(request, pk):
    event = get_object_or_404(Event.objects.select_related("group"), pk=pk)
    form = WalkInForm(request.POST)
    if not form.is_valid():
        if _inline(request):
            return render(request, "events/_walkin.html", {"e": event, "walkin": form}, status=400)
        messages.error(request, "Walk-in not added: " + "; ".join(e for errs in form.errors.values() for e in errs))
        return redirect("events:checkin", pk=event.pk)
    cd = form.cleaned_data
    if request.POST.get("confirm_new") != "1":
        dupes = _possible_duplicates(cd["email"], cd["mobile"])
        if dupes:
            if _inline(request):
                return render(request, "events/_walkin.html", {"e": event, "walkin": form, "dupes": dupes}, status=400)
            messages.warning(request, "Someone with that email or phone is already on file. Search for them, or add the walk-in again to confirm.")
            return redirect(reverse("events:checkin", kwargs={"pk": event.pk}) + f"?q={cd['email'] or cd['mobile']}")
    with transaction.atomic():
        person = Person.objects.create(
            first_name=cd["first_name"],
            last_name=cd["last_name"],
            mobile=cd["mobile"],
            email=cd["email"],
            email_ok=cd["email_ok"],
            text_ok=cd["text_ok"],
            status=choices.default_status(),
            contact_source="check-in",
            first_visit=timezone.localdate(),
        )
        Attendance.objects.create(event=event, person=person, checked_in_by=request.user)
    note = f"Added {person.full_name} and checked them in."
    if _inline(request):
        return render(request, "events/_walkin.html", {"e": event, "walkin": WalkInForm(), "note": note, "refresh": True, "added": person})
    messages.success(request, note)
    return redirect("events:checkin", pk=event.pk)


