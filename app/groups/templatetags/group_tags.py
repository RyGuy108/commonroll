from django import template

from groups.models import TempleGroup

register = template.Library()


@register.simple_tag
def groups_to_join(person):
    """Active groups this person isn't in yet, for the Add to group picker on their page."""
    return list(TempleGroup.objects.filter(active=True).exclude(memberships__person=person).only("id", "name"))
