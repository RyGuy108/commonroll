from django.contrib import admin
from django.http import HttpResponse
from django.urls import include, path

admin.site.site_header = "CRM data admin"
admin.site.site_title = "CRM"

urlpatterns = [
    path("", include("core.urls")),
    path("accounts/", include("accounts.urls")),
    path("people/", include("people.urls")),
    path("groups/", include("groups.urls")),
    path("events/", include("events.urls")),
    path("finance/", include("finance.urls")),
    path("give/", include("finance.online_urls")),
    path("email/", include("comms.urls")),
    path("reports/", include("reports.urls")),
    path("data-admin/", admin.site.urls),
    path("api/v1/", include("api.urls")),
    path("admin/api-tokens/", include("api.admin_urls")),
    path("healthz", lambda r: HttpResponse("ok", content_type="text/plain")),
]

# Modules registered themselves when their apps loaded (core/modules.py).
from core import modules  # noqa: E402

urlpatterns += [path(m.prefix, include(m.urls)) for m in modules.all_modules() if m.urls]
