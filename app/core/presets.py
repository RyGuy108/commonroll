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
    ("term_org", "Your organization, in a sentence", "e.g. church, school, club, organization"),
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


# Lists each organization manages itself in Admin > Lists. Each item is
# (key, label) or (key, label, flags); flags: "default" (picked for new
# people or groups), "inactive" (people with this status count as no longer
# active: left out of email to everyone, directories and counts).
_TEMPLE_STATUSES = [
    ("member", "Member"),
    ("regular", "Regular visitor"),
    ("guest", "Guest", {"default"}),
    ("inactive", "Inactive", {"inactive"}),
]
_FAITH_STATUSES = [
    ("member", "Member"),
    ("regular", "Regular attender"),
    ("visitor", "Visitor", {"default"}),
    ("inactive", "Inactive", {"inactive"}),
]
_GENERAL_STATUSES = [
    ("supporter", "Supporter"),
    ("volunteer", "Volunteer"),
    ("contact", "Contact", {"default"}),
    ("inactive", "Inactive", {"inactive"}),
]
_STATUSES = {
    "temple": _TEMPLE_STATUSES,
    "church": _FAITH_STATUSES, "mosque": _FAITH_STATUSES, "synagogue": _FAITH_STATUSES, "faith": _FAITH_STATUSES,
    "school": [("family", "Current family"), ("alumni", "Alumni family"), ("staff", "Staff"),
               ("contact", "Contact", {"default"}), ("inactive", "Inactive", {"inactive"})],
    "social": [("client", "Client", {"default"}), ("volunteer", "Volunteer"), ("supporter", "Supporter"),
               ("inactive", "Inactive", {"inactive"})],
    "club": [("member", "Member"), ("lapsed", "Lapsed member"), ("prospect", "Prospect", {"default"}),
             ("inactive", "Inactive", {"inactive"})],
}

_TEMPLE_KINDS = [
    ("seva", "Seva team", {"default"}),
    ("class", "Class"),
    ("committee", "Committee"),
    ("youth", "Youth / children"),
    ("other", "Other"),
]
_GENERAL_KINDS = [
    ("team", "Volunteer team", {"default"}),
    ("class", "Class"),
    ("committee", "Committee"),
    ("youth", "Youth / children"),
    ("other", "Other"),
]
_KINDS = {
    "temple": _TEMPLE_KINDS,
    "church": [("ministry", "Ministry team", {"default"}), ("small", "Small group"), ("class", "Class"),
               ("committee", "Committee"), ("youth", "Youth / children"), ("other", "Other")],
    "social": [("team", "Volunteer team", {"default"}), ("program", "Program"), ("committee", "Committee"),
               ("other", "Other")],
}

_ROLES = [
    ("head", "Head of household"),
    ("spouse", "Spouse"),
    ("child", "Child"),
    ("relative", "Other relative"),
    ("other", "Other"),
]
_GENERAL_ROLES = [
    ("head", "Head of household"),
    ("spouse", "Spouse or partner"),
    ("child", "Child"),
    ("relative", "Other relative"),
    ("other", "Other"),
]

LIST_KINDS = [
    ("status", "Statuses", "What each person is to you, e.g. member or guest."),
    ("group_kind", "Kinds of group", "How groups are sorted, e.g. class or committee."),
    ("family_role", "Household roles", "Who each person is in their household."),
]


def lists_for(org_type):
    return {
        "status": _STATUSES.get(org_type, _GENERAL_STATUSES),
        "group_kind": _KINDS.get(org_type, _GENERAL_KINDS),
        "family_role": _ROLES if org_type == "temple" else _GENERAL_ROLES,
    }


# Funds offered on first-run setup; the organization edits the list there.
FUNDS = {
    "temple": ["General", "Building", "Food for Life", "Festivals"],
    "church": ["General", "Building", "Missions", "Benevolence"],
    "mosque": ["General", "Zakat", "Sadaqah", "Building"],
    "synagogue": ["General", "Building", "Tzedakah", "Education"],
    "faith": ["General", "Building", "Outreach"],
    "school": ["General", "Annual fund", "Scholarships", "Field trips"],
    "charity": ["General", "Programs", "Capital campaign"],
    "social": ["General", "Food program", "Emergency assistance"],
    "arts": ["General", "Programs", "Education", "Endowment"],
    "club": ["General", "Events"],
    "other": ["General"],
}

# (code, symbol). Amounts show as symbol + number; codes without a symbol
# show after the number.
CURRENCIES = [
    ("USD", "$"), ("CAD", "$"), ("AUD", "$"), ("NZD", "$"), ("GBP", "£"), ("EUR", "€"),
    ("INR", "₹"), ("SGD", "$"), ("ZAR", "R"), ("CHF", ""), ("JPY", "¥"), ("MXN", "$"),
]
CURRENCY_SYMBOLS = dict(CURRENCIES)

# Countries with their own statement wording come first (finance/receipts.py);
# the rest get the general wording. Stored as ISO 3166 two-letter codes.
COUNTRIES = [
    ("US", "United States"), ("CA", "Canada"), ("GB", "United Kingdom"),
    ("AU", "Australia"), ("IE", "Ireland"), ("IN", "India"), ("NZ", "New Zealand"),
    ("SG", "Singapore"), ("ZA", "South Africa"), ("ZZ", "Another country"),
]

# The currency the setup page picks when a country is chosen.
COUNTRY_CURRENCY = {
    "US": "USD", "CA": "CAD", "GB": "GBP", "AU": "AUD", "IE": "EUR", "IN": "INR", "NZ": "NZD",
    "SG": "SGD", "ZA": "ZAR",
}
