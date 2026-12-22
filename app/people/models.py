from django.conf import settings
from django.utils import timezone
from django.db import models
from django.db.models.functions import Lower
from django.urls import reverse

from core import choices


class Timestamped(models.Model):
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        abstract = True


def org_country():
    from core.models import OrgSettings

    return OrgSettings.load().country


class Family(Timestamped):
    """A household. People can also be on file without one."""

    audited = True

    name = models.CharField(max_length=120, help_text="How the household is addressed, e.g. Sharma family.")
    address1 = models.CharField("address", max_length=200, blank=True)
    address2 = models.CharField("address line 2", max_length=200, blank=True)
    city = models.CharField(max_length=80, blank=True)
    state = models.CharField(max_length=40, blank=True)
    zip_code = models.CharField("postal code", max_length=20, blank=True)
    country = models.CharField(max_length=60, blank=True, default=org_country)
    home_phone = models.CharField(max_length=30, blank=True)
    email = models.EmailField(blank=True, help_text="Shared household email, if any.")
    anniversary = models.DateField(null=True, blank=True)
    custom = models.JSONField(default=dict, blank=True)
    active = models.BooleanField(default=True)

    class Meta:
        verbose_name_plural = "families"
        ordering = [Lower("name")]
        indexes = [models.Index(Lower("name"), name="family_name_lower")]

    def __str__(self):
        return self.name

    def get_absolute_url(self):
        return reverse("people:family", args=[self.pk])

    @property
    def address_lines(self):
        line3 = " ".join(p for p in [f"{self.city}," if self.city else "", self.state, self.zip_code] if p).strip(", ")
        return [line for line in [self.address1, self.address2, line3] if line]


class Person(Timestamped):
    audited = True

    # Statuses and household roles are the organization's own lists
    # (core.Choice, Admin > Lists); the fields keep each item's key.
    GENDER_CHOICES = [("", "—"), ("f", "Female"), ("m", "Male"), ("x", "Another / prefer not to say")]

    family = models.ForeignKey(Family, null=True, blank=True, on_delete=models.SET_NULL, related_name="members")
    family_role = models.CharField(max_length=30, blank=True)
    first_name = models.CharField(max_length=80)
    last_name = models.CharField(max_length=80, blank=True)
    spiritual_name = models.CharField(
        max_length=120, blank=True, help_text="A second name, such as a spiritual, religious or preferred name. Named in Settings."
    )
    gender = models.CharField(max_length=1, choices=GENDER_CHOICES, blank=True)
    birth_year = models.PositiveSmallIntegerField(null=True, blank=True)
    birth_month = models.PositiveSmallIntegerField(null=True, blank=True)
    birth_day = models.PositiveSmallIntegerField(null=True, blank=True)
    email = models.EmailField(blank=True)
    mobile = models.CharField(max_length=30, blank=True)
    work_phone = models.CharField(max_length=30, blank=True)
    status = models.CharField(max_length=30, default=choices.default_status)
    first_visit = models.DateField(null=True, blank=True)
    joined_on = models.DateField("member since", null=True, blank=True)
    email_ok = models.BooleanField("Email OK", default=False, help_text="Agreed to receive email from us.")
    text_ok = models.BooleanField("Text OK", default=False, help_text="Agreed to receive texts or WhatsApp.")
    photo_ok = models.BooleanField("Photo OK", default=False, help_text="Agreed to appear in our photos.")
    contact_source = models.CharField(max_length=40, blank=True)
    custom = models.JSONField(default=dict, blank=True)
    phone_digits = models.CharField(max_length=40, blank=True, editable=False, db_index=True)

    class Meta:
        verbose_name_plural = "people"
        ordering = [Lower("last_name"), Lower("first_name")]
        indexes = [
            models.Index(Lower("last_name"), Lower("first_name"), name="person_name_lower"),
            models.Index(Lower("email"), name="person_email_lower"),
            models.Index(fields=["mobile"]),
            models.Index(fields=["status"]),
            models.Index(fields=["birth_month", "birth_day"]),
        ]

    def __str__(self):
        return self.full_name

    def save(self, *args, **kwargs):
        import re

        self.phone_digits = " ".join(re.sub(r"\D", "", p)[-10:] for p in [self.mobile, self.work_phone] if p)
        if kwargs.get("update_fields") is not None:
            kwargs["update_fields"] = set(kwargs["update_fields"]) | {"phone_digits"}
        super().save(*args, **kwargs)

    def get_absolute_url(self):
        return reverse("people:person", args=[self.pk])

    def get_status_display(self):
        return choices.label(choices.STATUS, self.status)

    def get_family_role_display(self):
        return choices.label(choices.FAMILY_ROLE, self.family_role)

    @property
    def is_inactive(self):
        return self.status in choices.inactive_statuses()

    @property
    def full_name(self):
        return " ".join(p for p in [self.first_name, self.last_name] if p)

    @property
    def display_name(self):
        if self.spiritual_name:
            return f"{self.spiritual_name} ({self.full_name})"
        return self.full_name

    @property
    def birthday(self):
        if self.birth_month and self.birth_day:
            import calendar

            return f"{calendar.month_name[self.birth_month]} {self.birth_day}"
        return ""

    def age(self, today=None):
        if not self.birth_year:
            return None
        from datetime import date

        today = today or timezone.localdate()
        years = today.year - self.birth_year
        if self.birth_month and (today.month, today.day) < (self.birth_month, self.birth_day or 1):
            years -= 1
        return years


class CustomField(models.Model):
    """An extra question the organization keeps for people or families, stored in their `custom` data."""

    audited = True

    FOR_CHOICES = [("person", "People"), ("family", "Families")]
    TYPE_CHOICES = [("text", "Text"), ("number", "Number"), ("date", "Date"), ("yesno", "Yes / no"), ("choice", "Pick one")]

    applies_to = models.CharField(max_length=10, choices=FOR_CHOICES, default="person")
    key = models.SlugField(max_length=40, help_text="Short name used in exports, e.g. home_city.")
    label = models.CharField(max_length=80)
    kind = models.CharField(max_length=10, choices=TYPE_CHOICES, default="text")
    choices = models.TextField(blank=True, help_text="For 'Pick one': one option per line.")
    order = models.PositiveSmallIntegerField(default=0)
    active = models.BooleanField(default=True)

    class Meta:
        ordering = ["applies_to", "order", "label"]
        constraints = [models.UniqueConstraint(fields=["applies_to", "key"], name="customfield_unique_key")]

    def __str__(self):
        return self.label

    @property
    def choice_list(self):
        return [c.strip() for c in self.choices.splitlines() if c.strip()]


class Note(models.Model):
    audited = True

    person = models.ForeignKey(Person, null=True, blank=True, on_delete=models.CASCADE, related_name="notes")
    family = models.ForeignKey(Family, null=True, blank=True, on_delete=models.CASCADE, related_name="notes")
    text = models.TextField()
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return self.text[:60]


class ImportBatch(models.Model):
    """A CSV upload waiting for review. Nothing is saved to people until an admin approves it."""

    STATE_CHOICES = [("review", "Waiting for review"), ("done", "Imported"), ("discarded", "Discarded")]

    uploaded_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL)
    uploaded_at = models.DateTimeField(auto_now_add=True)
    filename = models.CharField(max_length=200)
    source = models.CharField(max_length=40, blank=True)
    state = models.CharField(max_length=10, choices=STATE_CHOICES, default="review")
    rows = models.JSONField(default=list)
    result = models.JSONField(default=dict, blank=True)

    class Meta:
        ordering = ["-uploaded_at"]

    def __str__(self):
        return f"{self.filename} ({self.get_state_display()})"
