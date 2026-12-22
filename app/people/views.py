from datetime import date

from django.contrib import messages
from django.utils import timezone
from django.core.paginator import Paginator
from django.db import transaction
from django.db.models import Prefetch, Sum
from django.db.models.functions import Lower
from django.http import Http404, JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.views.decorators.http import require_POST

from accounts.roles import has, require
from core import choices
from core.models import OrgSettings

from .forms import ContactForm, FamilyForm, MemberFormSet, NoteForm, PersonForm
from .models import Family, Note, Person
from .search import families_matching, people_matching

PAGE = 50


def _inline(request):
    return request.headers.get("X-Inline") == "1"


def person_list(request):
    q = request.GET.get("q", "").strip()
    status = request.GET.get("status", "")
    consent = request.GET.get("consent", "")
    qs = people_matching(q) if q else Person.objects.select_related("family")
    if status:
        qs = qs.filter(status=status)
    elif not q:
        qs = qs.exclude(status__in=choices.inactive_statuses())
    if consent in {"email_ok", "text_ok", "photo_ok"}:
        qs = qs.filter(**{consent: True})
    if q:
        exact = list(qs[:2])
        if len(exact) == 1 and request.GET.get("go") != "list":
            return redirect(exact[0])
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    families = families_matching(q)[:8] if q else []
    return render(
        request,
        "people/person_list.html",
        {
            "title": OrgSettings.load().terms.people,
            "page": page,
            "q": q,
            "status": status,
            "consent": consent,
            "statuses": choices.choices(choices.STATUS),
            "families": families,
        },
    )


def suggest(request):
    """Type-ahead for pickers: ?q=...&kind=person|family."""
    q = request.GET.get("q", "").strip()
    kind = request.GET.get("kind", "person")
    results = []
    if len(q) >= 2:
        if kind == "family":
            for f in families_matching(q)[:12]:
                results.append({"id": f.pk, "label": f"{f.name} · #{f.pk}"})
        else:
            for p in people_matching(q).exclude(status__in=choices.inactive_statuses())[:12]:
                extra = p.family.name if p.family_id else (p.email or p.mobile)
                results.append({"id": p.pk, "label": f"{p.full_name}{' · ' + extra if extra else ''} · #{p.pk}"})
    return JsonResponse({"results": results})


def person_detail(request, pk):
    person = get_object_or_404(Person.objects.select_related("family"), pk=pk)
    context = {
        "title": person.full_name,
        "p": person,
        "relatives": person.family.members.exclude(pk=person.pk) if person.family_id else [],
        "memberships": person.memberships.select_related("group"),
        "attendance": person.attendance.select_related("event").order_by("-checked_in_at")[:8],
        "contact_form": ContactForm(instance=person),
        "custom": _custom_values(person, "person"),
    }
    if has(request.user, "notes"):
        context["notes"] = person.notes.select_related("created_by")
        context["note_form"] = NoteForm()
    if has(request.user, "finance"):
        context["giving"] = _giving_summary(person=person)
    return render(request, "people/person_detail.html", context)


def _custom_values(obj, applies_to):
    from .models import CustomField

    values = obj.custom or {}
    return [(cf.label, values.get(cf.key)) for cf in CustomField.objects.filter(applies_to=applies_to, active=True) if values.get(cf.key) not in (None, "")]


def _giving_summary(person=None, family=None):
    from finance.models import PaymentLine

    year = timezone.localdate().year
    lines = PaymentLine.objects.filter(payment__date__year=year)
    if person is not None:
        lines = lines.filter(payment__person=person)
    else:
        lines = lines.filter(payment__family=family)
    return {"year": year, "total": lines.aggregate(t=Sum("amount"))["t"] or 0, "count": lines.values("payment").distinct().count()}


@require("edit_people")
def person_edit(request, pk=None):
    person = get_object_or_404(Person, pk=pk) if pk else None
    initial = {}
    if person is None and request.GET.get("family"):
        initial = {"family": request.GET["family"], "family_role": "child"}
        fam = Family.objects.filter(pk=request.GET["family"]).first()
        if fam and fam.members.exists():
            initial["last_name"] = fam.members.first().last_name
    form = PersonForm(request.POST or None, instance=person, initial=initial)
    if request.method == "POST" and form.is_valid():
        with transaction.atomic():
            saved = form.save()
        messages.success(request, f"Saved {saved.full_name}.")
        if "add_another" in request.POST:
            return redirect("people:add_person")
        return redirect(saved)
    possible_dupes = []
    if request.method == "POST" and person is None and form.is_bound:
        possible_dupes = _possible_duplicates(form.data.get("email"), form.data.get("mobile"))
    return render(
        request,
        "people/person_form.html",
        {"title": f"Edit {person.full_name}" if person else "Add person", "form": form, "p": person, "dupes": possible_dupes},
    )


def _possible_duplicates(email, mobile):
    from .forms import digits

    qs = Person.objects.none()
    if email:
        qs |= Person.objects.filter(email__iexact=email.strip())
    d = digits(mobile)[-10:]
    if len(d) >= 7:
        qs |= Person.objects.filter(phone_digits__contains=d)
    return list(qs[:5])


@require("edit_people")
@require_POST
def person_contact(request, pk):
    person = get_object_or_404(Person, pk=pk)
    form = ContactForm(request.POST, instance=person)
    saved = False
    if form.is_valid():
        form.save()
        saved = True
    if _inline(request):
        return render(request, "people/_contact.html", {"p": person, "contact_form": form, "saved": saved}, status=200 if saved else 400)
    if saved:
        messages.success(request, "Contact details saved.")
    else:
        messages.error(request, "Contact details not saved: " + "; ".join(e for errs in form.errors.values() for e in errs))
    return redirect(person)


@require("delete")
@require_POST
def person_delete(request, pk):
    person = get_object_or_404(Person, pk=pk)
    if person.payments.exists():
        messages.error(request, f"{person.full_name} has {OrgSettings.load().terms.gifts.lower()} on file, so mark them Inactive instead of deleting.")
        return redirect(person)
    name = person.full_name
    person.delete()
    messages.success(request, f"Deleted {name}.")
    return redirect("people:list")


@require("notes")
@require_POST
def add_note(request, kind, pk):
    if kind not in ("person", "family"):
        raise Http404
    obj = get_object_or_404(Person if kind == "person" else Family, pk=pk)
    form = NoteForm(request.POST)
    if form.is_valid():
        Note.objects.create(text=form.cleaned_data["text"], created_by=request.user, **{kind: obj})
        messages.success(request, "Note added.")
    return redirect(obj)


@require("notes")
@require_POST
def delete_note(request, pk):
    note = get_object_or_404(Note, pk=pk)
    target = note.person or note.family
    if note.created_by_id != request.user.pk and not has(request.user, "admin"):
        messages.error(request, "Only the person who wrote a note, or an admin, can delete it.")
    else:
        note.delete()
        messages.success(request, "Note deleted.")
    return redirect(target)


def family_list(request):
    q = request.GET.get("q", "").strip()
    qs = families_matching(q) if q else Family.objects.filter(active=True)
    qs = qs.order_by(Lower("name"), "pk").prefetch_related(
        Prefetch("members", queryset=Person.objects.only("id", "first_name", "last_name", "family_id", "family_role"))
    )
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    return render(request, "people/family_list.html", {"title": OrgSettings.load().terms.households, "page": page, "q": q})


def family_detail(request, pk):
    family = get_object_or_404(Family, pk=pk)
    order = choices.order_of(choices.FAMILY_ROLE)
    members = sorted(family.members.all(), key=lambda p: (order.get(p.family_role, len(order)), -(p.age() or 0)))
    context = {"title": family.name, "f": family, "members": members, "custom": _custom_values(family, "family")}
    if has(request.user, "notes"):
        context["notes"] = family.notes.select_related("created_by")
        context["note_form"] = NoteForm()
    if has(request.user, "finance"):
        context["giving"] = _giving_summary(family=family)
    return render(request, "people/family_detail.html", context)


@require("edit_people")
def family_add(request):
    """A household and its people in one form, so a family of four is one save."""
    form = FamilyForm(request.POST or None, prefix="fam")
    members = MemberFormSet(request.POST or None, prefix="m", initial=[{"family_role": "head"}, {"family_role": "spouse"}])
    if request.method == "POST" and form.is_valid() and members.is_valid():
        rows = [m.cleaned_data for m in members if m.cleaned_data.get("first_name")]
        if not rows:
            members._non_form_errors = members.error_class(["Add at least one person."])
        else:
            with transaction.atomic():
                family = form.save()
                for row in rows:
                    Person.objects.create(
                        family=family,
                        first_name=row["first_name"].strip(),
                        last_name=(row.get("last_name") or "").strip(),
                        family_role=row.get("family_role") or "",
                        email=row.get("email") or "",
                        mobile=row.get("mobile") or "",
                        email_ok=row.get("email_ok", False),
                        text_ok=row.get("text_ok", False),
                    )
            messages.success(request, f"Added {family.name} with {len(rows)} {(OrgSettings.load().terms.person if len(rows) == 1 else OrgSettings.load().terms.people).lower()}.")
            return redirect(family)
    return render(request, "people/family_add.html", {"title": "Add family", "form": form, "members": members})


@require("edit_people")
def family_edit(request, pk):
    family = get_object_or_404(Family, pk=pk)
    form = FamilyForm(request.POST or None, instance=family)
    if request.method == "POST" and form.is_valid():
        form.save()
        messages.success(request, f"{OrgSettings.load().terms.household} saved.")
        return redirect(family)
    return render(request, "people/family_form.html", {"title": f"Edit {family.name}", "form": form, "f": family})
