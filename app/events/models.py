from django.conf import settings
from django.db import models
from django.urls import reverse


class EventType(models.Model):
    audited = True

    name = models.CharField(max_length=80, unique=True, help_text="e.g. Sunday Feast, Festival, Class.")
    default_start = models.TimeField(null=True, blank=True)
    default_minutes = models.PositiveIntegerField(default=120)

    class Meta:
        ordering = ["name"]

    def __str__(self):
        return self.name


class Event(models.Model):
    audited = True

    event_type = models.ForeignKey(EventType, null=True, blank=True, on_delete=models.SET_NULL, related_name="events")
    title = models.CharField(max_length=140)
    starts_at = models.DateTimeField(db_index=True)
    ends_at = models.DateTimeField(null=True, blank=True)
    location = models.CharField(max_length=120, blank=True)
    description = models.TextField(blank=True)
    group = models.ForeignKey(
        "temple_groups.Group",
        null=True,
        blank=True,
        on_delete=models.SET_NULL,
        help_text="For a class or team meeting: whose roster to show at check-in.",
    )
    headcount = models.PositiveIntegerField(null=True, blank=True, help_text="Total attendance if counted by hand.")
    cancelled = models.BooleanField(default=False)

    class Meta:
        ordering = ["-starts_at"]

    def __str__(self):
        from core.countries import day

        return f"{self.title} ({day(self.starts_at)})"

    def get_absolute_url(self):
        return reverse("events:detail", args=[self.pk])


class Attendance(models.Model):
    audited = True

    event = models.ForeignKey(Event, on_delete=models.CASCADE, related_name="attendance")
    person = models.ForeignKey("people.Person", on_delete=models.CASCADE, related_name="attendance")
    checked_in_at = models.DateTimeField(auto_now_add=True)
    checked_in_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL, related_name="+")
    checked_out_at = models.DateTimeField(null=True, blank=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["event", "person"], name="attendance_unique")]
        ordering = ["-checked_in_at"]

    def __str__(self):
        return f"{self.person} at {self.event}"
