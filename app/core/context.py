from accounts.roles import capabilities

from .models import OrgSettings
from .sections import Sections


def org(request):
    user = getattr(request, "user", None)
    org = OrgSettings.load()
    return {
        "org": org,
        "terms": org.terms,
        "sections": Sections(org),
        "can": capabilities(user),
    }
