from datetime import timedelta

from django.db.models import Count
from django.shortcuts import render
from django.utils import timezone

from accounts.roles import has, require
from events.models import Event
from finance.models import Deposit
from people.models import Person


def _birthdays(today, days=7):
    pairs = {((today + timedelta(d)).month, (today + timedelta(d)).day): d for d in range(days)}
    people = Person.objects.exclude(status="inactive").filter(birth_month__isnull=False, birth_day__isnull=False)
    from django.db.models import Q

    q = Q()
    for month, day in pairs:
        q |= Q(birth_month=month, birth_day=day)
    found = list(people.filter(q).only("id", "first_name", "last_name", "birth_month", "birth_day"))
    found.sort(key=lambda p: pairs[(p.birth_month, p.birth_day)])
    return found


def today(request):
    now = timezone.localtime()
    start = now.replace(hour=0, minute=0, second=0, microsecond=0)
    events = (
        Event.objects.filter(starts_at__gte=start, starts_at__lt=start + timedelta(days=1), cancelled=False)
        .annotate(checked_in=Count("attendance"))
        .order_by("starts_at")
    )
    upcoming = Event.objects.filter(starts_at__gte=start + timedelta(days=1), cancelled=False).order_by("starts_at")[:5]
    context = {
        "title": "Today",
        "now": now,
        "events": events,
        "upcoming": upcoming,
        "birthdays": _birthdays(now.date()),
        "new_people": Person.objects.order_by("-created_at")[:6],
        "people_count": Person.objects.exclude(status="inactive").count(),
    }
    if has(request.user, "finance"):
        context["open_deposits"] = Deposit.objects.filter(closed=False).order_by("-date")[:3]
    return render(request, "core/today.html", context)


@require("admin")
def admin_home(request):
    return render(request, "core/coming_soon.html", {"title": "Admin"})
