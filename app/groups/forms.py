from django import forms

from core import choices

from .models import TempleGroup


class GroupForm(forms.ModelForm):
    class Meta:
        model = TempleGroup
        fields = ["name", "kind", "description", "roles", "active"]
        widgets = {"description": forms.Textarea(attrs={"rows": 3})}
        labels = {"active": "Active", "roles": "Roles"}
        help_texts = {"active": "Inactive groups are hidden from lists and pickers but keep their roster."}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        current = self.instance.kind if self.instance.pk else None
        self.fields["kind"] = forms.ChoiceField(
            choices=choices.choices(choices.GROUP_KIND, current=current),
            initial=current or choices.default_group_kind(),
            help_text="Kinds are listed in Admin > Lists.",
        )

    def clean_roles(self):
        roles = [r.strip() for r in (self.cleaned_data.get("roles") or "").split(",") if r.strip()]
        if not roles:
            roles = ["Member"]
        for r in roles:
            if len(r) > 40:
                raise forms.ValidationError(f"“{r[:40]}…” is too long; keep each role under 40 letters.")
        seen = []
        for r in roles:
            if r.lower() not in [s.lower() for s in seen]:
                seen.append(r)
        return ", ".join(seen)
