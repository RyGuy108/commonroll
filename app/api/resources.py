"""What the API serves. A Resource turns a model into JSON and, if it has a
form, takes JSON back through that form, so the API checks input exactly as
a screen would."""
from dataclasses import dataclass, field

from django import forms

from core import choices
from events.models import Event
from finance.models import Fund, Payment
from groups.models import Group
from people.forms import BirthdayMixin
from people.models import Family, Person


def plain(value):
    if hasattr(value, "isoformat"):
        return value.isoformat()
    if hasattr(value, "quantize"):
        return str(value)
    return value


@dataclass
class Resource:
    name: str
    queryset: object                 # callable -> queryset
    fields: tuple                    # model fields returned as they are
    read: str = ""                   # capability needed to read ("" = any token)
    write: str = ""                  # capability needed to create or change ("" = read-only)
    form: object = None              # ModelForm for create and change
    filters: dict = field(default_factory=dict)   # query parameter -> lookup
    search: tuple = ()               # fields matched by ?q=
    extra: object = None             # callable(obj) -> dict of computed values
    order: tuple = ("pk",)

    def serialize(self, obj):
        data = {"id": obj.pk, **{f: plain(getattr(obj, f)) for f in self.fields}}
        if self.extra:
            data.update(self.extra(obj))
        return data


class PersonForm(BirthdayMixin, forms.ModelForm):
    class Meta:
        model = Person
        fields = ["first_name", "last_name", "spiritual_name", "email", "mobile", "work_phone", "status", "family",
                  "family_role", "gender", "birth_year", "birth_month", "birth_day", "first_visit", "joined_on",
                  "email_ok", "text_ok", "photo_ok", "contact_source"]

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["status"].required = False  # a new person gets your default status

    def clean_status(self):
        value = self.cleaned_data.get("status") or choices.default_status()
        if value not in dict(choices.choices(choices.STATUS)):
            raise forms.ValidationError(f"Not one of your statuses: {', '.join(k for k, _ in choices.choices(choices.STATUS))}.")
        return value

    def clean(self):
        cd = super().clean()
        try:
            self.clean_birth()  # the same birthday checks as the screens
        except forms.ValidationError as e:
            self.add_error("birth_day", e)
        return cd

    def clean_family_role(self):
        value = self.cleaned_data.get("family_role") or ""
        if value and value not in dict(choices.choices(choices.FAMILY_ROLE)):
            raise forms.ValidationError("Not one of your household roles.")
        return value


class FamilyForm(forms.ModelForm):
    class Meta:
        model = Family
        fields = ["name", "address1", "address2", "city", "state", "zip_code", "country", "home_phone", "email", "anniversary"]


def _gift(p):
    return {"giver": p.giver_name, "total": str(p.total),
            "lines": [{"fund": line.fund.name, "amount": str(line.amount)} for line in p.lines.all()]}


BUILT_IN = [
    Resource(
        "people", lambda: Person.objects.all(),
        ("first_name", "last_name", "spiritual_name", "email", "mobile", "work_phone", "status", "family_id", "family_role",
         "gender", "birth_year", "birth_month", "birth_day", "first_visit", "joined_on", "email_ok", "text_ok", "photo_ok",
         "contact_source", "custom", "created_at", "updated_at"),
        write="edit_people", form=PersonForm,
        filters={"status": "status", "email": "email__iexact", "household": "family_id", "updated_since": "updated_at__gte"},
        search=("first_name", "last_name", "email", "spiritual_name"),
    ),
    Resource(
        "households", lambda: Family.objects.all(),
        ("name", "address1", "address2", "city", "state", "zip_code", "country", "home_phone", "email", "anniversary",
         "active", "custom", "created_at", "updated_at"),
        write="edit_people", form=FamilyForm, filters={"updated_since": "updated_at__gte"}, search=("name", "email"),
    ),
    Resource(
        "groups", lambda: Group.objects.all(), ("name", "kind", "description", "roles", "active"), search=("name",),
        extra=lambda g: {"members": [{"person": m.person_id, "role": m.role} for m in g.memberships.all()]},
    ),
    Resource(
        "events", lambda: Event.objects.all(), ("title", "starts_at", "ends_at", "location", "cancelled", "headcount"),
        filters={"from": "starts_at__date__gte", "to": "starts_at__date__lte"}, search=("title",), order=("-starts_at", "pk"),
    ),
    Resource("funds", lambda: Fund.objects.all(), ("name", "description", "deductible", "active"), read="finance",
             order=("order", "name")),
    Resource(
        "gifts", lambda: Payment.objects.select_related("person", "family").prefetch_related("lines__fund"),
        ("date", "person_id", "family_id", "method", "comment", "deposit_id"), read="finance",
        filters={"from": "date__gte", "to": "date__lte", "person": "person_id", "household": "family_id"},
        extra=_gift, order=("-date", "-pk"),
    ),
]
# Resources a section owns: when it is off they disappear.
SECTION_OF = {"funds": "giving", "gifts": "giving"}
