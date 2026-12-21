from django.urls import path

from . import import_views, views

app_name = "people"

urlpatterns = [
    path("", views.person_list, name="list"),
    path("suggest/", views.suggest, name="suggest"),
    path("import/", import_views.upload, name="import"),
    path("import/<int:pk>/", import_views.review, name="import_review"),
    path("add/", views.person_edit, name="add_person"),
    path("<int:pk>/", views.person_detail, name="person"),
    path("<int:pk>/edit/", views.person_edit, name="edit_person"),
    path("<int:pk>/contact/", views.person_contact, name="person_contact"),
    path("<int:pk>/delete/", views.person_delete, name="delete_person"),
    path("families/", views.family_list, name="families"),
    path("families/add/", views.family_add, name="add_family"),
    path("families/<int:pk>/", views.family_detail, name="family"),
    path("families/<int:pk>/edit/", views.family_edit, name="edit_family"),
    path("notes/<str:kind>/<int:pk>/", views.add_note, name="add_note"),
    path("notes/<int:pk>/delete/", views.delete_note, name="delete_note"),
]
