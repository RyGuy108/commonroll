from django.conf import settings
from django.db import models

from .presets import COUNTRIES, CURRENCIES, CURRENCY_SYMBOLS, LIST_KINDS, ORG_TYPES, TERMS

_T = TERMS["other"]


def _term(label, key):
    return models.CharField(label, max_length=40, default=_T[key])


class Terms:
    """The organization's own words, for templates (`{{ terms.gifts }}`) and code."""

    def __init__(self, s):
        self.org = s.term_org
        self.person, self.people = s.term_person, s.term_people
        self.household, self.households = s.term_household, s.term_households
        self.gift, self.gifts = s.term_gift, s.term_gifts
        self.giver, self.givers = s.term_giver, s.term_givers
        self.spiritual_name = s.spiritual_name_enabled
        self.spiritual_label = s.spiritual_name_label or "Spiritual name"
        self.spiritual_help = s.spiritual_name_help


def default_time_zone():
    from django.conf import settings

    return settings.TIME_ZONE


def time_zone_choices():
    import zoneinfo

    return [(z, z.replace("_", " ")) for z in sorted(zoneinfo.available_timezones())
            if "/" in z and not z.startswith(("Etc/", "SystemV/", "posix/", "right/", "US/", "Canada/", "Brazil/", "Mexico/", "Chile/"))] + [("UTC", "UTC")]


class OrgSettings(models.Model):
    """One row with the organization's own details and words, used on screens, emails and statements."""

    org_type = models.CharField("type of organization", max_length=20, choices=ORG_TYPES, default="other")
    name = models.CharField(max_length=120, default="Our organization")
    address = models.CharField(max_length=200, blank=True)
    city = models.CharField(max_length=80, blank=True)
    state = models.CharField(max_length=40, blank=True)
    zip_code = models.CharField(max_length=20, blank=True)
    country = models.CharField(
        max_length=2, choices=COUNTRIES, default="US",
        help_text="Sets the wording of giving statements and how dates and addresses are written.",
    )
    phone = models.CharField(max_length=40, blank=True)
    email = models.EmailField(blank=True)
    currency = models.CharField(max_length=3, choices=[(c, c) for c, _ in CURRENCIES], default="USD")
    tax_id = models.CharField(
        "tax or registration number", max_length=30, blank=True,
        help_text="Printed on giving statements: an EIN in the US, a charity number elsewhere.",
    )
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

    term_org = _term("your organization, in a sentence", "term_org")
    term_person = _term("one person", "term_person")
    term_people = _term("people", "term_people")
    term_household = _term("one household", "term_household")
    term_households = _term("households", "term_households")
    term_gift = _term("one gift", "term_gift")
    term_gifts = _term("gifts", "term_gifts")
    term_giver = _term("one giver", "term_giver")
    term_givers = _term("givers", "term_givers")
    spiritual_name_enabled = models.BooleanField(
        "keep a second name", default=False,
        help_text="An extra name field on each person, such as a spiritual, religious or preferred name.",
    )
    spiritual_name_label = models.CharField("second name is called", max_length=40, default="Spiritual name")
    spiritual_name_help = models.CharField("hint under the second name", max_length=120, blank=True, default=_T["spiritual_name_help"])

    time_zone = models.CharField(
        max_length=64, default=default_time_zone,
        help_text="Today's date, event times and check-in follow this zone.",
    )
    accent_color = models.CharField(
        "colour", max_length=7, default="#7b1e2b",
        help_text="Used for buttons, links and the menu. Pick one dark enough for white text to read on it.",
    )
    sections_off = models.JSONField(default=list, blank=True, editable=False)
    sections_on = models.JSONField(default=list, blank=True, editable=False)  # sections that start off, e.g. modules
    logo_version = models.PositiveIntegerField(default=0, editable=False)
    setup_code = models.CharField(max_length=40, blank=True, editable=False)

    class Meta:
        verbose_name = "organization settings"
        verbose_name_plural = "organization settings"

    def __str__(self):
        return self.name

    @classmethod
    def load(cls):
        from . import choices

        cached = choices.request_cached("_org")
        if cached is not None:
            return cached
        obj = cls.objects.first()
        if obj is None:
            obj = cls.objects.create()
        return choices.request_cache_put("_org", obj)

    def save(self, *args, **kwargs):
        from . import choices

        super().save(*args, **kwargs)
        choices.request_cache_forget("_org")

    @property
    def currency_symbol(self):
        return CURRENCY_SYMBOLS.get(self.currency, "")

    @property
    def terms(self):
        return Terms(self)

    @property
    def accent_shades(self):
        """(colour, darker for hover, pale for backgrounds) as CSS colours."""
        from .colors import shades

        return shades(self.accent_color)

    @property
    def logo_url(self):
        """The organization's own logo if it uploaded one, else the plain mark that ships with the CRM."""
        if self.logo_version:
            from django.urls import reverse

            return f"{reverse('core:logo')}?v={self.logo_version}"
        from django.urls import reverse

        return f"{reverse('core:logo')}?v=d{self.accent_color.lstrip('#')}"

    def apply_preset_terms(self, org_type=None):
        for key, value in TERMS.get(org_type or self.org_type, TERMS["other"]).items():
            setattr(self, key, value)

    @property
    def address_line(self):
        parts = [self.address, self.city, f"{self.state} {self.zip_code}".strip()]
        return ", ".join(p for p in parts if p)


class OrgLogo(models.Model):
    """The uploaded logo, kept apart from the settings row so it is only read when it is shown."""

    data = models.BinaryField()
    content_type = models.CharField(max_length=40)

    def __str__(self):
        return f"Logo ({self.content_type})"


class Choice(models.Model):
    """One item of a list the organization manages: a person status, a kind of group or a household role.

    Records keep the item's key, so a label can be renamed at any time and an
    item that is in use is turned off rather than deleted.
    """

    audited = True

    list = models.CharField(max_length=20, choices=[(k, label) for k, label, _ in LIST_KINDS])
    key = models.SlugField(max_length=30)
    label = models.CharField(max_length=60)
    order = models.PositiveSmallIntegerField(default=0)
    active = models.BooleanField("in use", default=True)
    is_default = models.BooleanField("default", default=False)
    means_inactive = models.BooleanField(
        "means no longer active", default=False,
        help_text="People with this status are left out of email to everyone, directories and counts.",
    )

    class Meta:
        ordering = ["list", "order", "pk"]
        constraints = [models.UniqueConstraint(fields=["list", "key"], name="choice_unique_key")]

    def __str__(self):
        return self.label


class AuditLog(models.Model):
    """Who changed what. Written for every create, change and delete of the organization's records."""

    ACTIONS = [("create", "Created"), ("update", "Changed"), ("delete", "Deleted"), ("event", "Event")]

    at = models.DateTimeField(auto_now_add=True, db_index=True)
    actor = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, blank=True, on_delete=models.SET_NULL)
    action = models.CharField(max_length=10, choices=ACTIONS)
    model = models.CharField(max_length=60, db_index=True)
    object_id = models.CharField(max_length=40, blank=True)
    summary = models.CharField(max_length=255)
    changes = models.JSONField(default=dict, blank=True)
    via = models.CharField(max_length=80, blank=True, help_text="Set when the change didn't come from a screen, e.g. an API token.")

    class Meta:
        ordering = ["-at"]
        indexes = [models.Index(fields=["model", "object_id"])]

    def __str__(self):
        return f"{self.at:%Y-%m-%d %H:%M} {self.get_action_display()} {self.summary}"
