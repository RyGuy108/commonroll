from api.resources import Resource

from .models import Term


def page_objects():
    from people.models import Person

    from .models import Level

    out = {}
    for model, names in [(Level, ["memberships:level_edit"]), (Term, ["memberships:term_edit"]),
                         (Person, ["memberships:term_add"])]:
        obj = model.objects.first()
        if obj:
            out.update({name: {"pk": obj.pk} for name in names})
    return out


RESOURCE = Resource(
    "memberships", lambda: Term.objects.select_related("level"),
    ("person_id", "starts_on", "ends_on", "dues", "paid_on", "method", "note"), read="memberships",
    filters={"person": "person_id", "ends_from": "ends_on__gte", "ends_to": "ends_on__lte"},
    extra=lambda t: {"level": t.level.name, "state": t.state()}, order=("-ends_on", "-pk"),
)
