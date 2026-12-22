from accounts.roles import capabilities

from . import modules
from .models import OrgSettings
from .sections import Sections, off_keys


def org(request):
    user = getattr(request, "user", None)
    org = OrgSettings.load()
    can = capabilities(user)
    off = off_keys(org)
    return {
        "org": org,
        "terms": org.terms,
        "sections": Sections(org),
        "can": can,
        "module_nav": modules.nav(can, off),
        "person_panels": modules.person_panels(off),
    }
