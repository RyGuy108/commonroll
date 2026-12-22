from django.urls import path

from . import views

app_name = "memberships"

urlpatterns = [
    path("", views.term_list, name="list"),
    path("levels/", views.levels, name="levels"),
    path("levels/add/", views.level_edit, name="level_add"),
    path("levels/<int:pk>/", views.level_edit, name="level_edit"),
    path("people/<int:pk>/add/", views.term_edit, name="term_add"),
    path("terms/<int:term_pk>/", views.term_edit, name="term_edit"),
    path("terms/<int:pk>/paid/", views.term_paid, name="term_paid"),
    path("terms/<int:pk>/delete/", views.term_delete, name="term_delete"),
]
