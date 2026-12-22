from django import forms

from people.models import CustomField

from . import sections
from .models import OrgLogo, OrgSettings
from .presets import TERM_FIELDS

LOGO_MAX_BYTES = 512 * 1024


def logo_type(data):
    """The content type of an uploaded logo, or None if it isn't a PNG, JPEG, WebP or SVG image."""
    if data[:8] == b"\x89PNG\r\n\x1a\n":
        return "image/png"
    if data[:3] == b"\xff\xd8\xff":
        return "image/jpeg"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "image/webp"
    head = data[:2048].lstrip(b"\xef\xbb\xbf \t\r\n").lower()
    if head.startswith(b"<svg") or (head.startswith(b"<?xml") and b"<svg" in head):
        return "image/svg+xml"
    return None


def section_choices():
    terms = OrgSettings.load().terms
    return [(s.key, s.name(terms)) for s in sections.all_sections()]


TERM_NAMES = [name for name, _, _ in TERM_FIELDS]


class OrgSettingsForm(forms.ModelForm):
    use_preset = forms.BooleanField(
        label="Use the words for this type",
        required=False,
        help_text="Replaces the words below with the usual ones for the type you picked.",
    )

    use_preset_lists = forms.BooleanField(
        label="Use the lists for this type", required=False,
        help_text="Swaps the statuses, kinds of group and household roles for the usual ones for the type above. "
                  "Items your records still use are kept, marked as no longer in use. Change any of them in Admin > Lists.",
    )
    sections_on = forms.MultipleChoiceField(
        label="Sections in use", required=False, widget=forms.CheckboxSelectMultiple,
        help_text="A section that is off leaves the menus and its pages close. Its records are kept.",
    )
    logo = forms.FileField(
        label="Logo", required=False,
        help_text="PNG, JPEG, WebP or SVG, up to 512 KB. Shown beside your name on every screen.",
    )
    remove_logo = forms.BooleanField(label="Remove the logo", required=False)

    class Meta:
        model = OrgSettings
        fields = [
            "name", "org_type", "address", "city", "state", "zip_code", "country", "time_zone", "accent_color",
            "phone", "email", "tax_id",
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
        from .countries import profile

        here = profile(self.instance.country)
        self.fields["state"].label, self.fields["zip_code"].label = here.region, here.postcode
        self.fields["tax_id"].label, self.fields["tax_id"].help_text = here.tax_id, here.tax_id_help
        from .models import time_zone_choices

        self.fields["time_zone"] = forms.ChoiceField(
            label="Time zone", choices=time_zone_choices, help_text=self.fields["time_zone"].help_text)
        self.fields["accent_color"].widget = forms.TextInput(attrs={"type": "color"})
        self.fields["sections_on"].choices = section_choices
        self.fields["sections_on"].initial = sections.ticked(self.instance)
        self.fields["logo"].widget.attrs["accept"] = "image/png,image/jpeg,image/webp,image/svg+xml"
        self._logo = None

    def section_help(self):
        return sections.all_sections()

    def clean_accent_color(self):
        from . import colors

        value = (self.cleaned_data.get("accent_color") or "").lower()
        rgb = colors.parse(value)
        if rgb is None:
            raise forms.ValidationError("Pick a colour.")
        if colors.contrast_with_white(rgb) < 4.5:
            raise forms.ValidationError("That colour is too light for white text to read on it. Pick a darker one.")
        return value

    def clean_logo(self):
        upload = self.cleaned_data.get("logo")
        if not upload:
            return None
        if upload.size > LOGO_MAX_BYTES:
            raise forms.ValidationError("That file is larger than 512 KB.")
        data = upload.read()
        kind = logo_type(data)
        if kind is None:
            raise forms.ValidationError("Use a PNG, JPEG, WebP or SVG image.")
        self._logo = (data, kind)
        return upload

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
        sections.store(obj, self.cleaned_data.get("sections_on") or [])
        if self._logo:
            data, kind = self._logo
            OrgLogo.objects.update_or_create(pk=1, defaults={"data": data, "content_type": kind})
            obj.logo_version += 1
        elif self.cleaned_data.get("remove_logo") and obj.logo_version:
            OrgLogo.objects.all().delete()
            obj.logo_version = 0
        if commit:
            obj.save()
            if self.cleaned_data.get("use_preset_lists"):
                from . import choices

                choices.install_preset(obj.org_type, replace=True)
        return obj


class CustomFieldForm(forms.ModelForm):
    class Meta:
        model = CustomField
        fields = ["applies_to", "label", "key", "kind", "choices", "order", "active"]
        widgets = {"choices": forms.Textarea(attrs={"rows": 4})}
        labels = {"applies_to": "For", "kind": "Type", "active": "In use"}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        t = OrgSettings.load().terms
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
