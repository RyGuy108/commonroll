import re

from django.db.models import Q

from .models import Family, Person


def people_matching(q):
    """Every word must match a name, email, phone or the family name."""
    qs = Person.objects.select_related("family")
    for word in q.split():
        d = re.sub(r"\D", "", word)
        cond = (
            Q(first_name__icontains=word)
            | Q(last_name__icontains=word)
            | Q(spiritual_name__icontains=word)
            | Q(email__icontains=word)
            | Q(family__name__icontains=word)
        )
        if len(d) >= 3:
            cond |= Q(phone_digits__contains=d)
        qs = qs.filter(cond)
    return qs


def families_matching(q):
    qs = Family.objects.all()
    for word in q.split():
        qs = qs.filter(
            Q(name__icontains=word)
            | Q(email__icontains=word)
            | Q(members__first_name__icontains=word)
            | Q(members__last_name__icontains=word)
        )
    return qs.distinct()
