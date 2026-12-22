from django.urls import path

from . import admin_views

app_name = "api_admin"

urlpatterns = [
    path("", admin_views.tokens, name="tokens"),
    path("<int:pk>/revoke/", admin_views.revoke, name="revoke"),
]
