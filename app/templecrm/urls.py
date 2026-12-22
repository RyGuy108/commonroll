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
    path("healthz", lambda r: HttpResponse("ok", content_type="text/plain")),
]
