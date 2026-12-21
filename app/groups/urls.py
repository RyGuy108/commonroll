from django.urls import path

from . import views

app_name = "groups"

urlpatterns = [
    path("", views.group_list, name="list"),
    path("add/", views.group_edit, name="add"),
    path("join/", views.join_group, name="join"),
    path("<int:pk>/", views.group_detail, name="detail"),
    path("<int:pk>/edit/", views.group_edit, name="edit"),
    path("<int:pk>/delete/", views.group_delete, name="delete"),
    path("<int:pk>/roster.csv", views.roster_csv, name="roster_csv"),
    path("<int:pk>/members/add/", views.add_members, name="add_members"),
    path("<int:pk>/members/<int:mid>/role/", views.member_role, name="member_role"),
    path("<int:pk>/members/<int:mid>/remove/", views.member_remove, name="member_remove"),
]
