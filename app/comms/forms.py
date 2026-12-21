from django import forms

from core import choices
from groups.models import TempleGroup
from people.models import Person


class ComposeForm(forms.Form):
    AUDIENCE_CHOICES = [("group", "A group"), ("status", "People by status"), ("everyone", "Everyone (not inactive)")]

    audience = forms.ChoiceField(choices=AUDIENCE_CHOICES, widget=forms.RadioSelect, initial="group", label="Send to")
    group = forms.ModelChoiceField(queryset=TempleGroup.objects.none(), required=False, empty_label="Pick a group")
    status = forms.ChoiceField(choices=[], required=False)
    subject = forms.CharField(max_length=200)
    body = forms.CharField(
        widget=forms.Textarea(attrs={"rows": 12}),
        max_length=20000,
        label="Message",
        help_text="Plain text. A line saying why they get it and how to stop is added at the end.",
    )

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["group"].queryset = TempleGroup.objects.filter(active=True).only("id", "name")
        self.fields["status"].choices = [("", "Pick a status")] + choices.choices(choices.STATUS)

    def clean(self):
        cd = super().clean()
        if cd.get("audience") == "group" and not cd.get("group"):
            self.add_error("group", "Pick a group.")
        if cd.get("audience") == "status" and not cd.get("status"):
            self.add_error("status", "Pick a status.")
        return cd
