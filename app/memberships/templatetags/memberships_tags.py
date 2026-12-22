from django import template

from memberships.views import person_terms

register = template.Library()


@register.simple_tag
def membership_terms(person):
    return person_terms(person)["terms"]
