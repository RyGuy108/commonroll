from django.db import models
from django.db.models.functions import Lower
from django.urls import reverse


class TempleGroup(models.Model):
    """A seva team, class, committee or any other list of people."""

    audited = True

    KIND_CHOICES = [
        ("seva", "Seva team"),
        ("class", "Class"),
        ("committee", "Committee"),
        ("youth", "Youth / children"),
        ("other", "Other"),
    ]

    name = models.CharField(max_length=120)
    kind = models.CharField(max_length=12, choices=KIND_CHOICES, default="seva")
    description = models.TextField(blank=True)
    roles = models.CharField(
        max_length=200, default="Member", help_text="Roles people can hold, separated by commas. The first is the default."
    )
    active = models.BooleanField(default=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = [Lower("name")]

    def __str__(self):
        return self.name

    def get_absolute_url(self):
        return reverse("groups:detail", args=[self.pk])

    @property
    def role_list(self):
        roles = [r.strip() for r in self.roles.split(",") if r.strip()]
        return roles or ["Member"]


class Membership(models.Model):
    audited = True

    group = models.ForeignKey(TempleGroup, on_delete=models.CASCADE, related_name="memberships")
    person = models.ForeignKey("people.Person", on_delete=models.CASCADE, related_name="memberships")
    role = models.CharField(max_length=40, default="Member")
    joined_on = models.DateField(auto_now_add=True)

    class Meta:
        constraints = [models.UniqueConstraint(fields=["group", "person"], name="membership_unique")]
        ordering = ["group", "person"]

    def __str__(self):
        return f"{self.person} in {self.group} ({self.role})"
