from django import forms

from people.models import CustomField

from .models import TempleSettings


class TempleSettingsForm(forms.ModelForm):
    class Meta:
        model = TempleSettings
        fields = [
            "name", "address", "city", "state", "zip_code", "phone", "email", "tax_id",
            "fiscal_year_start_month", "statement_note", "statement_signer",
        ]
        widgets = {"statement_note": forms.Textarea(attrs={"rows": 3})}
        help_texts = {"email": "Replies to temple email go here."}


class CustomFieldForm(forms.ModelForm):
    class Meta:
        model = CustomField
        fields = ["applies_to", "label", "key", "kind", "choices", "order", "active"]
        widgets = {"choices": forms.Textarea(attrs={"rows": 4})}
        labels = {"applies_to": "For", "kind": "Type", "active": "In use"}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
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
