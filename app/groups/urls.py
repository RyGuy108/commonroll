from django.urls import path

from . import views

app_name = "groups"

urlpatterns = [
    path("", views.index, name="list"),
]
urlpatterns += [path("<int:pk>/", views.index, name="detail")]
