from datetime import datetime, time, timedelta

from django import forms
from django.db.models import Q
from django.utils import timezone

from groups.models import TempleGroup
from people.forms import normalize_phone

from .models import Event, EventType

DEFAULT_START = time(10, 0)
DEFAULT_MINUTES = 120


def local_dt(day, at):
    return timezone.make_aware(datetime.combine(day, at))


class EventTypeForm(forms.ModelForm):
    class Meta:
        model = EventType
        fields = ["name", "default_start", "default_minutes"]
        labels = {"default_start": "Usual start time", "default_minutes": "Usual length (minutes)"}
        widgets = {"default_start": forms.TimeInput(attrs={"type": "time"}, format="%H:%M")}


class EventForm(forms.ModelForm):
    """Date and times are separate fields; a type fills in its usual start and length."""

    date = forms.DateField(widget=forms.DateInput(attrs={"type": "date"}))
    start_time = forms.TimeField(required=False, label="Starts", widget=forms.TimeInput(attrs={"type": "time"}, format="%H:%M"))
    end_time = forms.TimeField(required=False, label="Ends", widget=forms.TimeInput(attrs={"type": "time"}, format="%H:%M"))

    class Meta:
        model = Event
        fields = ["event_type", "title", "location", "description", "group", "headcount"]
        labels = {"event_type": "Type", "group": "Group (optional)", "headcount": "Headcount"}
        widgets = {"description": forms.Textarea(attrs={"rows": 3})}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["title"].required = False
        self.fields["title"].help_text = "Leave empty to use the type's name."
        current_group = self.instance.group_id if self.instance.pk else None
        self.fields["group"].queryset = TempleGroup.objects.filter(Q(active=True) | Q(pk=current_group))
        self.fields["event_type"].empty_label = "No type"
        self.fields["group"].empty_label = "No group"
        if self.instance.pk:
            start = timezone.localtime(self.instance.starts_at)
            self.initial.setdefault("date", start.date())
            self.initial.setdefault("start_time", start.time().replace(second=0, microsecond=0))
            if self.instance.ends_at:
                self.initial.setdefault("end_time", timezone.localtime(self.instance.ends_at).time().replace(second=0, microsecond=0))

    def clean(self):
        cd = super().clean()
        etype = cd.get("event_type")
        if not (cd.get("title") or "").strip():
            if etype:
                cd["title"] = etype.name
            else:
                self.add_error("title", "Enter a title or pick a type.")
        day = cd.get("date")
        if day is None:
            return cd
        start_t = cd.get("start_time") or (etype.default_start if etype and etype.default_start else None)
        if start_t is None:
            start_t = DEFAULT_START
        starts = local_dt(day, start_t)
        end_t = cd.get("end_time")
        if end_t:
            ends = local_dt(day, end_t)
            if ends <= starts:
                # Ends after midnight, e.g. a night kirtan.
                ends += timedelta(days=1)
        else:
            ends = starts + timedelta(minutes=(etype.default_minutes if etype else DEFAULT_MINUTES))
        cd["starts_at"], cd["ends_at"] = starts, ends
        return cd

    def save(self, commit=True):
        event = super().save(commit=False)
        event.title = self.cleaned_data["title"]
        event.starts_at = self.cleaned_data["starts_at"]
        event.ends_at = self.cleaned_data["ends_at"]
        if commit:
            event.save()
        return event


class WalkInForm(forms.Form):
    first_name = forms.CharField(max_length=80)
    last_name = forms.CharField(max_length=80, required=False)
    mobile = forms.CharField(max_length=30, required=False, widget=forms.TextInput(attrs={"type": "tel", "autocomplete": "off"}))
    email = forms.EmailField(required=False, widget=forms.EmailInput(attrs={"autocomplete": "off"}))
    email_ok = forms.BooleanField(required=False, label="Email OK")
    text_ok = forms.BooleanField(required=False, label="Text OK")

    def clean_first_name(self):
        return self.cleaned_data["first_name"].strip()

    def clean_last_name(self):
        return (self.cleaned_data.get("last_name") or "").strip()

    def clean_mobile(self):
        return normalize_phone(self.cleaned_data.get("mobile"))

    def clean_email(self):
        return (self.cleaned_data.get("email") or "").strip().lower()
