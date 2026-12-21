from django.urls import path

from . import views

app_name = "events"

urlpatterns = [
    path("", views.index, name="list"),
]
urlpatterns += [path("check-in/", views.index, name="checkin")]
urlpatterns += [path("<int:pk>/", views.index, name="detail")]
