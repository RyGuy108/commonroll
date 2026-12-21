from django.urls import path

from . import views

app_name = "core"

urlpatterns = [
    path("", views.today, name="today"),
    path("admin/", views.admin_home, name="admin_home"),
]
