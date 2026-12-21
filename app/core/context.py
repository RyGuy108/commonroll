from accounts.roles import capabilities

from .models import TempleSettings


def temple(request):
    user = getattr(request, "user", None)
    return {
        "temple": TempleSettings.load() if user and user.is_authenticated else None,
        "can": capabilities(user),
    }
