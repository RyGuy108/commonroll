from accounts.roles import capabilities

from .models import TempleSettings


def temple(request):
    user = getattr(request, "user", None)
    org = TempleSettings.load()
    return {
        "temple": org,
        "terms": org.terms,
        "can": capabilities(user),
    }
