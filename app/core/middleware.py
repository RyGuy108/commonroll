import threading

from . import choices

_local = threading.local()


def current_user():
    user = getattr(_local, "user", None)
    if user is not None and user.is_authenticated:
        return user
    return None


def current_via():
    return getattr(_local, "via", "")


def set_via(text):
    """Say where the changes of this request come from when it isn't a signed-in person, e.g. 'API: website form'."""
    _local.via = text[:80]


class NoNulBytesMiddleware:
    """Answers 400 to a NUL byte in the address. No real request has one, and PostgreSQL refuses to search for it."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        query = request.META.get("QUERY_STRING", "")
        if "%00" in query or "\x00" in query or "\x00" in request.path:
            from django.http import HttpResponseBadRequest

            return HttpResponseBadRequest("Bad request.", content_type="text/plain")
        return self.get_response(request)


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
            _local.via = ""
            choices.end_request_cache()
