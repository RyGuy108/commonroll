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


def activate_org_time_zone():
    """Make "today" and shown times follow the organization's zone instead of the server's."""
    import zoneinfo

    from django.utils import timezone

    from .models import OrgSettings

    try:
        timezone.activate(zoneinfo.ZoneInfo(OrgSettings.load().time_zone))
    except (zoneinfo.ZoneInfoNotFoundError, ValueError):
        timezone.deactivate()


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

    @staticmethod
    def use_org_time_zone():
        activate_org_time_zone()

    def __call__(self, request):
        _local.user = getattr(request, "user", None)
        choices.start_request_cache()
        try:
            self.use_org_time_zone()
            return self.get_response(request)
        finally:
            from django.utils import timezone

            timezone.deactivate()
            _local.user = None
            _local.via = ""
            choices.end_request_cache()
