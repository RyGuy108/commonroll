from datetime import timedelta

from core import csvsafe
from django import forms
from django.contrib import messages
from django.core.paginator import Paginator
from django.db.models import F, Max, Q
from django.http import HttpResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.utils.http import url_has_allowed_host_and_scheme
from django.views.decorators.http import require_POST

from accounts.roles import require
from core.models import OrgSettings
from people.models import Person

from .models import Level, Term, add_months

SOON = 30  # days before the end of a term when it shows as "ending soon"
VIEWS = [("current", "Current"), ("due", "Dues owed"), ("soon", "Ending soon"), ("lapsed", "Lapsed"), ("all", "All terms")]


def latest_terms():
    """Each person's latest term: the one that says where their membership stands."""
    return Term.objects.annotate(last=Max("person__membership_terms__ends_on")).filter(ends_on=F("last"))


def filtered(view, today):
    qs = latest_terms().select_related("person", "level")
    if view == "current":
        return qs.filter(starts_on__lte=today, ends_on__gte=today)
    if view == "due":
        return qs.filter(starts_on__lte=today, ends_on__gte=today, paid_on__isnull=True, dues__gt=0)
    if view == "soon":
        return qs.filter(ends_on__gte=today, ends_on__lte=today + timedelta(days=SOON))
    if view == "lapsed":
        return qs.filter(ends_on__lt=today)
    return Term.objects.select_related("person", "level")


@require("memberships")
def term_list(request):
    today = timezone.localdate()
    view = request.GET.get("view") if request.GET.get("view") in dict(VIEWS) else "current"
    qs = filtered(view, today).order_by("ends_on", "person__last_name", "person__first_name")
    q = request.GET.get("q", "").strip()
    if q:
        qs = qs.filter(Q(person__first_name__icontains=q) | Q(person__last_name__icontains=q) | Q(level__name__icontains=q))
    if request.GET.get("format") == "csv":
        response = HttpResponse(content_type="text/csv; charset=utf-8")
        response["Content-Disposition"] = f'attachment; filename="memberships-{view}.csv"'
        w = csvsafe.writer(response)
        w.writerow(["Person ID", "First name", "Last name", "Email", "Level", "Starts", "Ends", "Dues", "Paid on", "State"])
        for t in qs:
            w.writerow([t.person_id, t.person.first_name, t.person.last_name, t.person.email, t.level.name, t.starts_on,
                        t.ends_on, t.dues, t.paid_on or "", t.state(today)])
        return response
    page = Paginator(qs, 50).get_page(request.GET.get("page"))
    for t in page:
        t.now = t.state(today)
    counts = {key: filtered(key, today).count() for key, _ in VIEWS[:4]}
    return render(request, "memberships/list.html", {
        "title": "Memberships", "page": page, "view": view, "views": [(k, label, counts.get(k)) for k, label in VIEWS],
        "q": q, "soon": SOON, "levels": Level.objects.count(),
    })


class LevelForm(forms.ModelForm):
    class Meta:
        model = Level
        fields = ["name", "dues", "months", "order", "active"]

    def clean_months(self):
        months = self.cleaned_data["months"]
        if not 1 <= months <= 120:
            raise forms.ValidationError("Between 1 and 120 months.")
        return months


@require("memberships")
def levels(request):
    return render(request, "memberships/levels.html", {"title": "Membership levels", "levels": Level.objects.all()})


@require("memberships")
def level_edit(request, pk=None):
    level = get_object_or_404(Level, pk=pk) if pk else None
    form = LevelForm(request.POST or None, instance=level)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Saved {saved.name}.")
        return redirect("memberships:levels")
    return render(request, "memberships/form.html", {
        "title": f"Edit {level.name}" if level else "Add a level", "form": form, "back": "memberships:levels",
    })


class TermForm(forms.ModelForm):
    class Meta:
        model = Term
        fields = ["level", "starts_on", "ends_on", "dues", "paid_on", "method", "note"]
        widgets = {n: forms.DateInput(attrs={"type": "date"}) for n in ("starts_on", "ends_on", "paid_on")}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        current = self.instance.level_id if self.instance.pk else None
        self.fields["level"].queryset = Level.objects.filter(Q(active=True) | Q(pk=current))
        self.fields["ends_on"].required = self.fields["dues"].required = False
        if not self.instance.pk:
            self.initial["dues"] = None  # empty, so a new term takes the level's dues
        self.fields["ends_on"].help_text = "Leave empty to use the level's term."
        self.fields["dues"].help_text = "Leave empty to use the level's dues."

    def clean(self):
        cd = super().clean()
        level, start = cd.get("level"), cd.get("starts_on")
        if level and start:
            if not cd.get("ends_on"):
                cd["ends_on"] = add_months(start, level.months) - timedelta(days=1)
            if cd.get("dues") is None:
                cd["dues"] = level.dues
        return cd


def _next_start(person, today):
    last = person.membership_terms.order_by("-ends_on").first()
    if last and last.ends_on >= today - timedelta(days=SOON):
        return last.ends_on + timedelta(days=1), last.level_id  # a renewal carries on from the last term
    return today, last.level_id if last else None


@require("memberships")
def term_edit(request, pk=None, term_pk=None):
    """Start or renew a person's membership (pk = the person), or change a term (term_pk)."""
    today = timezone.localdate()
    if term_pk:
        term = get_object_or_404(Term.objects.select_related("person"), pk=term_pk)
        person, initial = term.person, {}
    else:
        person = get_object_or_404(Person, pk=pk)
        start, level = _next_start(person, today)
        term, initial = Term(person=person), {"starts_on": start, "level": level}
    form = TermForm(request.POST or None, instance=term, initial=initial)
    if request.method == "POST" and form.is_valid():
        form.save()
        messages.success(request, f"Saved {person.full_name}'s membership to {form.instance.ends_on:%Y-%m-%d}.")
        return redirect(person)
    return render(request, "memberships/form.html", {
        "title": f"Membership: {person.full_name}", "form": form, "person": person, "term": term if term_pk else None,
    })


@require("memberships")
@require_POST
def term_paid(request, pk):
    term = get_object_or_404(Term, pk=pk)
    if not term.paid_on:
        term.paid_on = timezone.localdate()
        term.method = request.POST.get("method", "") if request.POST.get("method", "") in dict(Term.METHOD_CHOICES) else ""
        term.save(update_fields=["paid_on", "method"])
        messages.success(request, f"Marked {term.person.full_name}'s dues as paid today.")
    back = request.POST.get("next", "")
    if url_has_allowed_host_and_scheme(back, allowed_hosts={request.get_host()}):
        return redirect(back)
    return redirect("memberships:list")


@require("memberships")
@require_POST
def term_delete(request, pk):
    term = get_object_or_404(Term, pk=pk)
    person = term.person
    term.delete()
    messages.success(request, "Term deleted.")
    return redirect(person)


def person_terms(person):
    """For the panel on a person's page."""
    today = timezone.localdate()
    terms = list(person.membership_terms.select_related("level")[:6])
    for t in terms:
        t.now = t.state(today)
    return {"terms": terms, "currency": OrgSettings.load().currency}
