from django.urls import path

from . import views

app_name = "finance"

urlpatterns = [
    path("", views.index, name="home"),
]
urlpatterns += [path("deposits/<int:pk>/", views.index, name="deposit")]
