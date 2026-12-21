from django.urls import path

from . import admin_views, views

app_name = "core"

urlpatterns = [
    path("", views.today, name="today"),
    path("admin/", admin_views.admin_home, name="admin_home"),
    path("admin/settings/", admin_views.temple_settings, name="temple_settings"),
    path("admin/fields/", admin_views.custom_fields, name="custom_fields"),
    path("admin/fields/add/", admin_views.custom_field_edit, name="custom_field_add"),
    path("admin/fields/<int:pk>/", admin_views.custom_field_edit, name="custom_field_edit"),
    path("admin/audit/", admin_views.audit_log, name="audit_log"),
]
