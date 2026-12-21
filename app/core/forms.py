from django import forms

from people.models import CustomField

from .models import TempleSettings
from .presets import TERM_FIELDS


TERM_NAMES = [name for name, _, _ in TERM_FIELDS]


class TempleSettingsForm(forms.ModelForm):
    use_preset = forms.BooleanField(
        label="Use the words for this type",
        required=False,
        help_text="Replaces the words below with the usual ones for the type you picked.",
    )

    class Meta:
        model = TempleSettings
        fields = [
            "name", "org_type", "address", "city", "state", "zip_code", "phone", "email", "tax_id",
            "currency", "fiscal_year_start_month", "statement_note", "statement_signer",
            *TERM_NAMES, "spiritual_name_enabled", "spiritual_name_label", "spiritual_name_help",
        ]
        widgets = {"statement_note": forms.Textarea(attrs={"rows": 3})}
        help_texts = {"email": "Replies to email you send from the CRM go here."}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        for name, label, hint in TERM_FIELDS:
            self.fields[name].label = label
            self.fields[name].help_text = hint

    def term_fields(self):
        return [self[name] for name in TERM_NAMES]

    def clean(self):
        cd = super().clean()
        for name in TERM_NAMES:
            if name in cd:
                cd[name] = (cd[name] or "").strip()
        return cd

    def save(self, commit=True):
        obj = super().save(commit=False)
        if self.cleaned_data.get("use_preset"):
            obj.apply_preset_terms()
        if commit:
            obj.save()
        return obj


class CustomFieldForm(forms.ModelForm):
    class Meta:
        model = CustomField
        fields = ["applies_to", "label", "key", "kind", "choices", "order", "active"]
        widgets = {"choices": forms.Textarea(attrs={"rows": 4})}
        labels = {"applies_to": "For", "kind": "Type", "active": "In use"}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        t = TempleSettings.load().terms
        self.fields["applies_to"].choices = [("person", t.people), ("family", t.households)]
        if self.instance.pk:
            # Saved answers are stored under the key, so it can't change once in use.
            for name in ("applies_to", "key"):
                self.fields[name].disabled = True
                self.fields[name].help_text = "Can't be changed after the field is made."

    def clean(self):
        cd = super().clean()
        if cd.get("kind") == "choice" and not [c for c in (cd.get("choices") or "").splitlines() if c.strip()]:
            self.add_error("choices", "List the options, one per line.")
        key, applies_to = cd.get("key"), cd.get("applies_to")
        if key and applies_to and not self.instance.pk:
            if CustomField.objects.filter(key=key, applies_to=applies_to).exists():
                self.add_error("key", "Another field already uses this short name.")
        return cd
