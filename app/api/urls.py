from django.urls import path

from . import views

app_name = "api"

urlpatterns = [
    path("", views.index, name="index"),
    path("<slug:name>/", views.collection, name="collection"),
    path("<slug:name>/<int:pk>/", views.item, name="item"),
]
