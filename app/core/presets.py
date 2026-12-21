"""Starting points for each kind of organization.

A preset only fills in settings and lists when an organization picks its
type (on first-run setup, or with "Use the words for this type" in
Settings). After that everything is the organization's own to change, so
code never branches on the type itself.
"""

ORG_TYPES = [
    ("temple", "Hindu temple"),
    ("church", "Church"),
    ("mosque", "Mosque"),
    ("synagogue", "Synagogue"),
    ("faith", "Other faith community"),
    ("school", "School or PTA"),
    ("charity", "Charity or foundation"),
    ("social", "Social services or food bank"),
    ("arts", "Arts or culture"),
    ("club", "Club or association"),
    ("other", "Other nonprofit"),
]

# Words used on screens, emails and statements. Each is stored on the
# organization's settings and can be changed one by one.
TERM_FIELDS = [
    ("term_org", "Your organization, in a sentence", "e.g. temple, church, school, organization"),
    ("term_person", "One person", "e.g. Person, Member, Client"),
    ("term_people", "People", "e.g. People, Members, Clients"),
    ("term_household", "One household", "e.g. Family, Household"),
    ("term_households", "Households", "e.g. Families, Households"),
    ("term_gift", "One gift", "e.g. Donation, Contribution, Gift"),
    ("term_gifts", "Gifts", "e.g. Donations, Contributions, Gifts"),
    ("term_giver", "One giver", "e.g. Donor, Giver, Supporter"),
    ("term_givers", "Givers", "e.g. Donors, Givers, Supporters"),
]

_BASE = {
    "term_org": "organization",
    "term_person": "Person",
    "term_people": "People",
    "term_household": "Household",
    "term_households": "Households",
    "term_gift": "Donation",
    "term_gifts": "Donations",
    "term_giver": "Donor",
    "term_givers": "Donors",
    "spiritual_name_enabled": False,
    "spiritual_name_label": "Spiritual name",
    "spiritual_name_help": "",
}

_FAMILY = {"term_household": "Family", "term_households": "Families"}
_CONTRIB = {"term_gift": "Contribution", "term_gifts": "Contributions", "term_giver": "Giver", "term_givers": "Givers"}

TERMS = {
    "temple": {
        **_BASE, **_FAMILY,
        "term_org": "temple",
        "spiritual_name_enabled": True,
        "spiritual_name_help": "Initiated or devotional name, e.g. Radha Devi Dasi.",
    },
    "church": {**_BASE, **_FAMILY, **_CONTRIB, "term_org": "church"},
    "mosque": {**_BASE, **_FAMILY, "term_org": "mosque"},
    "synagogue": {
        **_BASE, "term_org": "synagogue",
        "spiritual_name_enabled": True, "spiritual_name_label": "Hebrew name",
    },
    "faith": {**_BASE, **_FAMILY, "term_org": "community"},
    "school": {**_BASE, **_FAMILY, "term_org": "school"},
    "charity": {**_BASE},
    "social": {**_BASE, "term_person": "Client", "term_people": "Clients"},
    "arts": {**_BASE, "term_giver": "Patron", "term_givers": "Patrons"},
    "club": {**_BASE, **_CONTRIB, "term_org": "club", "term_person": "Member", "term_people": "Members"},
    "other": {**_BASE},
}


def terms_for(org_type):
    return dict(TERMS.get(org_type) or TERMS["other"])
