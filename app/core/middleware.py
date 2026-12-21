import threading

from . import choices

_local = threading.local()


def current_user():
    user = getattr(_local, "user", None)
    if user is not None and user.is_authenticated:
        return user
    return None


class CurrentUserMiddleware:
    """Keeps the signed-in user at hand so the audit log can name who made a change."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        _local.user = getattr(request, "user", None)
        choices.start_request_cache()
        try:
            return self.get_response(request)
        finally:
            _local.user = None
            choices.end_request_cache()
