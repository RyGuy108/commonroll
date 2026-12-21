from django.urls import path

from . import views

app_name = "reports"

urlpatterns = [
    path("", views.home, name="home"),
    path("directory/", views.directory, name="directory"),
    path("people.csv", views.people_csv, name="people_csv"),
    path("families.csv", views.families_csv, name="families_csv"),
    path("birthdays/", views.birthdays, name="birthdays"),
    path("anniversaries/", views.anniversaries, name="anniversaries"),
    path("attendance/", views.attendance, name="attendance"),
    path("consent/", views.consent, name="consent"),
    path("group-rosters.csv", views.group_rosters_csv, name="group_rosters_csv"),
]
