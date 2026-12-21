import re

from django.contrib import messages
from django.core.paginator import Paginator
from django.db import transaction
from django.db.models import Count
from django.db.models.functions import Lower
from django.shortcuts import get_object_or_404, redirect, render
from django.utils.http import url_has_allowed_host_and_scheme
from django.utils.text import slugify
from django.views.decorators.http import require_POST

from accounts.roles import require
from core import choices
from people.models import Person

from .csvutil import csv_response
from .forms import GroupForm
from .models import Membership, TempleGroup

PAGE = 50


def _int(value):
    value = (value or "").strip()
    return int(value) if value.isdigit() else 0


def _inline(request):
    return request.headers.get("X-Inline") == "1"


def _next_or(request, fallback):
    target = request.POST.get("next") or request.GET.get("next")
    if target and url_has_allowed_host_and_scheme(target, allowed_hosts={request.get_host()}, require_https=request.is_secure()):
        return redirect(target)
    return redirect(fallback)


def group_list(request):
    kind = request.GET.get("kind", "")
    show_inactive = request.GET.get("inactive") == "1"
    qs = TempleGroup.objects.annotate(member_count=Count("memberships")).order_by(Lower("name"), "pk")
    if kind in dict(choices.choices(choices.GROUP_KIND)):
        qs = qs.filter(kind=kind)
    else:
        kind = ""
    if not show_inactive:
        qs = qs.filter(active=True)
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    return render(
        request,
        "groups/group_list.html",
        {"title": "Groups", "page": page, "kind": kind, "kinds": choices.choices(choices.GROUP_KIND), "show_inactive": show_inactive},
    )


def _roster(group):
    """Members sorted by role (other roles first, in the group's order, then the default role), then name."""
    roles = group.role_list
    default = roles[0]
    order = {r.lower(): i for i, r in enumerate(roles[1:])}
    members = list(group.memberships.select_related("person"))

    def key(m):
        r = m.role.lower()
        if r == default.lower():
            rank = len(roles) + 1
        else:
            rank = order.get(r, len(roles))
        return (rank, r, m.person.last_name.lower(), m.person.first_name.lower())

    members.sort(key=key)
    return members


def group_detail(request, pk):
    group = get_object_or_404(TempleGroup, pk=pk)
    roster = _roster(group)
    return render(
        request,
        "groups/group_detail.html",
        {"title": group.name, "g": group, "roster": roster, "role_choices": _role_choices(group, roster)},
    )


def _role_choices(group, roster=()):
    """The group's roles plus any older role someone still holds."""
    roles = list(group.role_list)
    lowered = {r.lower() for r in roles}
    for m in roster:
        if m.role.lower() not in lowered:
            roles.append(m.role)
            lowered.add(m.role.lower())
    return roles


@require("manage_groups")
def group_edit(request, pk=None):
    group = get_object_or_404(TempleGroup, pk=pk) if pk else None
    form = GroupForm(request.POST or None, instance=group)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Saved {saved.name}.")
        return redirect(saved)
    return render(
        request,
        "groups/group_form.html",
        {"title": f"Edit {group.name}" if group else "Add group", "form": form, "g": group},
    )


@require("delete")
@require_POST
def group_delete(request, pk):
    group = get_object_or_404(TempleGroup, pk=pk)
    name = group.name
    group.delete()
    messages.success(request, f"Deleted {name}.")
    return redirect("groups:list")


_ID_AT_END = re.compile(r"#(\d+)\s*$")


def _picked_ids(request):
    """Ids from the picker: hidden `person` inputs, or a typed suggestion label ending in #id."""
    ids = []
    for value in request.POST.getlist("person"):
        if value.strip().isdigit():
            ids.append(int(value))
    m = _ID_AT_END.search(request.POST.get("person_text", ""))
    if m:
        ids.append(int(m.group(1)))
    return list(dict.fromkeys(ids))


@require("manage_groups")
@require_POST
def add_members(request, pk):
    group = get_object_or_404(TempleGroup, pk=pk)
    ids = _picked_ids(request)
    people = list(Person.objects.filter(pk__in=ids))
    if not people:
        messages.error(request, "Pick someone from the list first.")
        return _next_or(request, group)
    existing = set(group.memberships.filter(person__in=people).values_list("person_id", flat=True))
    added = []
    with transaction.atomic():
        for person in people:
            if person.pk in existing:
                continue
            Membership.objects.create(group=group, person=person, role=group.role_list[0])
            added.append(person.full_name)
    if added:
        messages.success(request, f"Added {', '.join(added)} to {group.name}.")
    if existing:
        messages.info(request, f"{len(existing)} already in {group.name}.")
    return _next_or(request, group)


@require("manage_groups")
@require_POST
def join_group(request):
    """From a person's page: put them in a group with its default role."""
    person = get_object_or_404(Person, pk=_int(request.POST.get("person")))
    group_id = request.POST.get("group", "")
    group = get_object_or_404(TempleGroup, pk=group_id if group_id.isdigit() else 0)
    _, created = Membership.objects.get_or_create(group=group, person=person, defaults={"role": group.role_list[0]})
    if created:
        messages.success(request, f"Added {person.full_name} to {group.name}.")
    else:
        messages.info(request, f"{person.full_name} is already in {group.name}.")
    return redirect(person)


@require("manage_groups")
@require_POST
def member_role(request, pk, mid):
    member = get_object_or_404(Membership.objects.select_related("person", "group"), pk=mid, group_id=pk)
    role = (request.POST.get("role") or "").strip()[:40]
    allowed = {r.lower(): r for r in _role_choices(member.group, [member])}
    saved = False
    if role.lower() in allowed:
        new_role = allowed[role.lower()]
        if new_role != member.role:
            member.role = new_role
            member.save(update_fields=["role"])
        saved = True
    if _inline(request):
        return render(
            request,
            "groups/_member_row.html",
            {"m": member, "g": member.group, "role_choices": _role_choices(member.group, [member]), "saved": saved},
            status=200 if saved else 400,
        )
    if saved:
        messages.success(request, f"{member.person.full_name} is now {member.role}.")
    else:
        messages.error(request, "That role isn't one of this group's roles.")
    return redirect(member.group)


@require("manage_groups")
@require_POST
def member_remove(request, pk, mid):
    member = get_object_or_404(Membership.objects.select_related("person", "group"), pk=mid, group_id=pk)
    group, name = member.group, member.person.full_name
    member.delete()
    messages.success(request, f"Removed {name} from {group.name}.")
    return redirect(group)


def roster_csv(request, pk):
    group = get_object_or_404(TempleGroup, pk=pk)
    rows = (
        [
            m.person.first_name, m.person.last_name, m.role, m.person.mobile, m.person.email,
            "yes" if m.person.email_ok else "no", "yes" if m.person.text_ok else "no", m.joined_on.isoformat(),
        ]
        for m in _roster(group)
    )
    return csv_response(
        f"{slugify(group.name) or 'group'}-roster.csv",
        ["First name", "Last name", "Role", "Mobile", "Email", "Email OK", "Text OK", "Joined"],
        rows,
    )
