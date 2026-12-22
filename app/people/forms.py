import re
from datetime import date

from django import forms

from core import choices
from core.models import OrgSettings

from .models import CustomField, Family, Person

STATE_HELP = "Two letters, e.g. TX."


def digits(value):
    return re.sub(r"\D", "", value or "")


def normalize_phone(value):
    """Store US numbers as (512) 555-0100; leave anything else as typed."""
    d = digits(value)
    if len(d) == 11 and d.startswith("1"):
        d = d[1:]
    if len(d) == 10:
        return f"({d[:3]}) {d[3:6]}-{d[6:]}"
    return (value or "").strip()


class BirthdayMixin:
    def clean_birth(self):
        cd = self.cleaned_data
        y, m, d = cd.get("birth_year"), cd.get("birth_month"), cd.get("birth_day")
        if (m and not d) or (d and not m):
            raise forms.ValidationError("Enter both the month and the day of the birthday, or neither.")
        if m and d:
            try:
                date(y or 2000, m, d)
            except ValueError:
                raise forms.ValidationError("That birthday isn't a real date.")
        if y and y > date.today().year:
            raise forms.ValidationError("Birth year is in the future.")


class CustomFieldsMixin:
    """Adds one form field per active CustomField and reads/writes instance.custom."""

    applies_to = "person"

    def add_custom_fields(self):
        self.custom_defs = list(CustomField.objects.filter(applies_to=self.applies_to, active=True))
        current = (self.instance.custom or {}) if self.instance and self.instance.pk else {}
        for cf in self.custom_defs:
            name = f"custom__{cf.key}"
            initial = current.get(cf.key)
            if cf.kind == "number":
                field = forms.DecimalField(required=False)
            elif cf.kind == "date":
                field = forms.DateField(required=False, widget=forms.DateInput(attrs={"type": "date"}))
            elif cf.kind == "yesno":
                field = forms.BooleanField(required=False)
            elif cf.kind == "choice":
                field = forms.ChoiceField(required=False, choices=[("", "—")] + [(c, c) for c in cf.choice_list])
            else:
                field = forms.CharField(required=False, max_length=500)
            field.label = cf.label
            field.initial = initial
            self.fields[name] = field

    def custom_bound_fields(self):
        return [self[f"custom__{cf.key}"] for cf in getattr(self, "custom_defs", [])]

    def save_custom(self, obj):
        data = dict(obj.custom or {})
        for cf in self.custom_defs:
            value = self.cleaned_data.get(f"custom__{cf.key}")
            if value in (None, "", False) and cf.kind != "yesno":
                data.pop(cf.key, None)
            else:
                data[cf.key] = value.isoformat() if hasattr(value, "isoformat") else (str(value) if cf.kind == "number" else value)
        obj.custom = data


class PersonForm(BirthdayMixin, CustomFieldsMixin, forms.ModelForm):
    applies_to = "person"
    family_name_new = forms.CharField(
        label="Or start a new family", required=False, max_length=120, help_text="Leave both empty for no family."
    )

    class Meta:
        model = Person
        fields = [
            "first_name", "last_name", "spiritual_name", "email", "mobile", "status",
            "email_ok", "text_ok", "photo_ok",
            "family", "family_role", "gender", "birth_month", "birth_day", "birth_year",
            "work_phone", "first_visit", "joined_on", "contact_source",
        ]
        widgets = {
            "first_visit": forms.DateInput(attrs={"type": "date"}),
            "joined_on": forms.DateInput(attrs={"type": "date"}),
            "email": forms.EmailInput(attrs={"autocomplete": "off"}),
            "mobile": forms.TextInput(attrs={"type": "tel", "autocomplete": "off"}),
            "work_phone": forms.TextInput(attrs={"type": "tel"}),
            "birth_month": forms.Select(choices=[("", "Month")] + [(i, date(2000, i, 1).strftime("%B")) for i in range(1, 13)]),
            "birth_day": forms.NumberInput(attrs={"min": 1, "max": 31, "placeholder": "Day"}),
            "birth_year": forms.NumberInput(attrs={"min": 1900, "placeholder": "Year (optional)"}),
        }

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["family"].queryset = Family.objects.all()
        self.fields["family"].required = False
        # Picked with the type-ahead box next to it; a 600-option list is slow on phones.
        self.fields["family"].widget = forms.HiddenInput()
        fam_id = self.initial.get("family") or (self.instance.family_id if self.instance and self.instance.pk else None)
        if self.is_bound:
            fam_id = self.data.get(self.add_prefix("family")) or None
        fam = Family.objects.filter(pk=fam_id).first() if fam_id and str(fam_id).isdigit() else None
        self.family_label = f"{fam.name} · #{fam.pk}" if fam else ""
        self.fields["status"] = forms.ChoiceField(
            choices=choices.choices(choices.STATUS, current=self.instance.status if self.instance.pk else None),
            initial=self.instance.status if self.instance.pk else choices.default_status(),
        )
        self.fields["family_role"] = forms.ChoiceField(
            choices=[("", "—")] + choices.choices(choices.FAMILY_ROLE, current=self.instance.family_role or None),
            required=False,
        )
        terms = OrgSettings.load().terms
        household = terms.household.lower()
        self.fields["family_name_new"].label = f"Or start a new {household}"
        self.fields["family_name_new"].help_text = f"Leave both empty for no {household}."
        self.fields["family_role"].label = f"{terms.household} role"
        if terms.spiritual_name:
            self.fields["spiritual_name"].label = terms.spiritual_label
            self.fields["spiritual_name"].help_text = terms.spiritual_help
        else:
            del self.fields["spiritual_name"]
        self.add_custom_fields()

    def clean_mobile(self):
        return normalize_phone(self.cleaned_data.get("mobile"))

    def clean_work_phone(self):
        return normalize_phone(self.cleaned_data.get("work_phone"))

    def clean_email(self):
        return (self.cleaned_data.get("email") or "").strip().lower()

    def clean(self):
        cleaned = super().clean()
        self.clean_birth()
        if cleaned.get("family") and cleaned.get("family_name_new"):
            self.add_error("family_name_new", f"Pick an existing {OrgSettings.load().terms.household.lower()} or type a new one, not both.")
        return cleaned

    def save(self, commit=True):
        person = super().save(commit=False)
        new_name = self.cleaned_data.get("family_name_new")
        if new_name:
            person.family = Family.objects.create(name=new_name)
            person.family_role = person.family_role or "head"
        self.save_custom(person)
        if commit:
            person.save()
        return person


class ContactForm(forms.ModelForm):
    """The few fields people change most, editable right on the person page."""

    class Meta:
        model = Person
        fields = ["email", "mobile", "email_ok", "text_ok", "photo_ok"]

    def clean_mobile(self):
        return normalize_phone(self.cleaned_data.get("mobile"))

    def clean_email(self):
        return (self.cleaned_data.get("email") or "").strip().lower()


class FamilyForm(CustomFieldsMixin, forms.ModelForm):
    applies_to = "family"

    class Meta:
        model = Family
        fields = ["name", "address1", "address2", "city", "state", "zip_code", "home_phone", "email", "anniversary"]
        widgets = {"anniversary": forms.DateInput(attrs={"type": "date"}), "home_phone": forms.TextInput(attrs={"type": "tel"})}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        from core.countries import profile

        here = profile()
        self.fields["state"].label, self.fields["zip_code"].label = here.region, here.postcode
        self.add_custom_fields()

    def clean_home_phone(self):
        return normalize_phone(self.cleaned_data.get("home_phone"))

    def save(self, commit=True):
        family = super().save(commit=False)
        self.save_custom(family)
        if commit:
            family.save()
        return family


class MemberRowForm(forms.Form):
    """One person in the Add family form."""

    first_name = forms.CharField(max_length=80, required=False)
    last_name = forms.CharField(max_length=80, required=False)
    family_role = forms.ChoiceField(choices=[], required=False, label="Role")
    email = forms.EmailField(required=False)
    mobile = forms.CharField(max_length=30, required=False, widget=forms.TextInput(attrs={"type": "tel"}))
    email_ok = forms.BooleanField(required=False, label="Email OK")
    text_ok = forms.BooleanField(required=False, label="Text OK")

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["family_role"].choices = [("", "—")] + choices.choices(choices.FAMILY_ROLE)

    def clean(self):
        cd = super().clean()
        if not cd.get("first_name") and (cd.get("email") or cd.get("mobile") or cd.get("last_name")):
            self.add_error("first_name", "Enter a first name.")
        cd["mobile"] = normalize_phone(cd.get("mobile"))
        cd["email"] = (cd.get("email") or "").lower()
        return cd


MemberFormSet = forms.formset_factory(MemberRowForm, extra=0, min_num=1, max_num=12, validate_min=False)


class NoteForm(forms.Form):
    text = forms.CharField(widget=forms.Textarea(attrs={"rows": 3}), label="Add a note", max_length=5000)
