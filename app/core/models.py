from django.conf import settings
from django.db import models


class TempleSettings(models.Model):
    """One row with the temple's own details, used on screens, emails and statements."""

    name = models.CharField(max_length=120, default="ISKCON of Round Rock")
    address = models.CharField(max_length=200, default="4305 Sam Bass Road", blank=True)
    city = models.CharField(max_length=80, default="Round Rock", blank=True)
    state = models.CharField(max_length=40, default="TX", blank=True)
    zip_code = models.CharField(max_length=20, default="78681", blank=True)
    phone = models.CharField(max_length=40, default="(512) 655-9642", blank=True)
    email = models.EmailField(default="iskconofroundrock@gmail.com", blank=True)
    tax_id = models.CharField("EIN", max_length=20, blank=True, help_text="Printed on giving statements.")
    fiscal_year_start_month = models.PositiveSmallIntegerField(
        default=1, help_text="1 = January. Finance reports group gifts by this year."
    )
    statement_note = models.TextField(
        blank=True,
        default=(
            "No goods or services were provided in exchange for these contributions, "
            "except where an amount is shown as not deductible."
        ),
    )
    statement_signer = models.CharField(max_length=120, blank=True)

    class Meta:
        verbose_name = "temple settings"
        verbose_name_plural = "temple settings"

    def __str__(self):
        return self.name

    @classmethod
    def load(cls):
        obj = cls.objects.first()
        if obj is None:
            obj = cls.objects.create()
        return obj

    @property
    def address_line(self):
        parts = [self.address, self.city, f"{self.state} {self.zip_code}".strip()]
        return ", ".join(p for p in parts if p)


class AuditLog(models.Model):
    """Who changed what. Written for every create, change and delete of temple data."""

    ACTIONS = [("create", "Created"), ("update", "Changed"), ("delete", "Deleted"), ("event", "Event")]

    at = models.DateTimeField(auto_now_add=True, db_index=True)
    actor = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, blank=True, on_delete=models.SET_NULL)
    action = models.CharField(max_length=10, choices=ACTIONS)
    model = models.CharField(max_length=60, db_index=True)
    object_id = models.CharField(max_length=40, blank=True)
    summary = models.CharField(max_length=255)
    changes = models.JSONField(default=dict, blank=True)

    class Meta:
        ordering = ["-at"]
        indexes = [models.Index(fields=["model", "object_id"])]

    def __str__(self):
        return f"{self.at:%Y-%m-%d %H:%M} {self.get_action_display()} {self.summary}"
