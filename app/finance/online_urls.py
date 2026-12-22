from django.urls import path

from . import online

app_name = "give"

urlpatterns = [
    path("", online.give, name="give"),
    path("thanks/", online.thanks, name="thanks"),
    path("stripe/", online.webhook, name="webhook"),
]
