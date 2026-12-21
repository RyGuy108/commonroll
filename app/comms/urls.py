from django.urls import path

from . import views

app_name = "comms"

urlpatterns = [
    path("", views.compose, name="compose"),
    path("sent/", views.history, name="history"),
    path("sent/<int:pk>/", views.detail, name="detail"),
]
