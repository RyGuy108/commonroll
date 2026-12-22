from django.urls import path

from . import admin_views, list_views, setup, views

app_name = "core"

urlpatterns = [
    path("", views.today, name="today"),
    path("setup/", setup.setup, name="setup"),
    path("logo", admin_views.logo, name="logo"),
    path("admin/", admin_views.admin_home, name="admin_home"),
    path("admin/settings/", admin_views.org_settings, name="settings"),
    path("admin/fields/", admin_views.custom_fields, name="custom_fields"),
    path("admin/fields/add/", admin_views.custom_field_edit, name="custom_field_add"),
    path("admin/fields/<int:pk>/", admin_views.custom_field_edit, name="custom_field_edit"),
    path("admin/lists/", list_views.lists_home, name="lists"),
    path("admin/lists/<slug:list_name>/", list_views.list_edit, name="list_edit"),
    path("admin/audit/", admin_views.audit_log, name="audit_log"),
]
