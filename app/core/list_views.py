"""Admin > Lists: the statuses, kinds of group and household roles an organization uses."""
from django import forms
from django.contrib import messages
from django.db.models import Count
from django.http import Http404
from django.shortcuts import redirect, render
from django.utils.text import slugify

from accounts.roles import require

from . import choices
from .models import Choice
from .presets import LIST_KINDS

LISTS = {key: (title, help_text) for key, title, help_text in LIST_KINDS}


def usage(list_name):
    """How many records hold each key of a list."""
    from groups.models import Group
    from people.models import Person

    if list_name == choices.STATUS:
        rows = Person.objects.values("status").annotate(n=Count("id")).values_list("status", "n")
    elif list_name == choices.FAMILY_ROLE:
        rows = Person.objects.exclude(family_role="").values("family_role").annotate(n=Count("id")).values_list("family_role", "n")
    else:
        rows = Group.objects.values("kind").annotate(n=Count("id")).values_list("kind", "n")
    return dict(rows)


class ChoiceForm(forms.ModelForm):
    class Meta:
        model = Choice
        fields = ["label", "order", "active", "is_default", "means_inactive"]
        widgets = {"order": forms.NumberInput(attrs={"min": 0, "style": "width:5rem"})}


class BaseChoiceFormSet(forms.BaseModelFormSet):
    def __init__(self, *args, list_name, **kwargs):
        self.list_name = list_name
        super().__init__(*args, **kwargs)

    def add_fields(self, form, index):
        super().add_fields(form, index)
        form.fields["label"].required = False
        # The column headings name these for sighted people; a screen reader needs each one named.
        for name, said in [("order", "Order"), ("active", "In use"), ("is_default", "Default"), ("means_inactive", "No longer active")]:
            form.fields[name].widget.attrs["aria-label"] = said
        if self.list_name != choices.STATUS:
            del form.fields["means_inactive"]
        if self.list_name == choices.FAMILY_ROLE:
            del form.fields["is_default"]

    def rows(self):
        """Forms that will be kept: saved items, and new rows with a label."""
        return [f for f in self.forms if f.instance.pk or (f.cleaned_data or {}).get("label")]

    def clean(self):
        if any(f.errors for f in self.forms):
            return
        live = []
        for f in self.rows():
            cd = f.cleaned_data
            if f.instance.pk and not (cd.get("label") or "").strip():
                f.add_error("label", "Give it a name, or untick In use to stop using it.")
            if cd.get("active"):
                live.append(cd)
        if not live:
            raise forms.ValidationError("Keep at least one item in use.")
        if self.list_name != choices.FAMILY_ROLE:
            defaults = [cd for cd in live if cd.get("is_default")]
            if len(defaults) != 1:
                raise forms.ValidationError("Tick Default on exactly one item that is in use.")
        if self.list_name == choices.STATUS:
            if all(cd.get("means_inactive") for cd in live):
                raise forms.ValidationError("Keep at least one status in use that doesn't mean no longer active.")
            if any(cd.get("is_default") and cd.get("means_inactive") for cd in live):
                raise forms.ValidationError("The default status for new people can't be one that means no longer active.")


ChoiceFormSet = forms.modelformset_factory(Choice, form=ChoiceForm, formset=BaseChoiceFormSet, extra=2, can_delete=False)


def _new_key(list_name, label):
    base = slugify(label)[:24] or "item"
    key, n = base, 2
    while Choice.objects.filter(list=list_name, key=key).exists():
        key, n = f"{base}-{n}", n + 1
    return key


@require("admin")
def lists_home(request):
    groups = [(key, title, help_text, choices.items(key)) for key, title, help_text in LIST_KINDS]
    return render(request, "core/admin/lists.html", {"title": "Lists", "lists": groups})


@require("admin")
def list_edit(request, list_name):
    if list_name not in LISTS:
        raise Http404
    title, help_text = LISTS[list_name]
    qs = Choice.objects.filter(list=list_name).order_by("order", "pk")
    formset = ChoiceFormSet(request.POST or None, queryset=qs, list_name=list_name, prefix="c")
    if request.method == "POST" and formset.is_valid():
        for f in formset.rows():
            if not f.has_changed() and f.instance.pk:
                continue
            item = f.save(commit=False)
            item.label = item.label.strip()
            if not item.pk:
                item.list, item.key = list_name, _new_key(list_name, item.label)
            item.save()  # logged in the audit log like any other record
        messages.success(request, f"{title} saved.")
        return redirect("core:list_edit", list_name=list_name)
    used = usage(list_name)
    rows = [(f, used.get(f.instance.key, 0) if f.instance.pk else None) for f in formset.forms]
    return render(
        request,
        "core/admin/list_edit.html",
        {"title": title, "help": help_text, "formset": formset, "rows": rows, "list_name": list_name},
    )
