from django.urls import path

from . import views

app_name = "events"

urlpatterns = [
    path("", views.event_list, name="list"),
    path("calendar/", views.calendar_view, name="calendar"),
    path("add/", views.event_edit, name="add"),
    path("types/", views.type_list, name="types"),
    path("types/<int:pk>/", views.type_edit, name="type_edit"),
    path("types/<int:pk>/delete/", views.type_delete, name="type_delete"),
    # Both check-in pages share a name so the sidebar marks Check-in for either.
    path("check-in/", views.checkin_today, name="checkin"),
    path("check-in/start/", views.checkin_start, name="checkin_start"),
    path("<int:pk>/", views.event_detail, name="detail"),
    path("<int:pk>/edit/", views.event_edit, name="edit"),
    path("<int:pk>/cancel/", views.event_cancel, name="cancel"),
    path("<int:pk>/attendance.csv", views.attendance_csv, name="attendance_csv"),
    path("<int:pk>/attendance/<int:aid>/remove/", views.attendance_remove, name="attendance_remove"),
    path("<int:pk>/check-in/", views.checkin_page, name="checkin"),
    path("<int:pk>/check-in/search/", views.checkin_search, name="checkin_search"),
    path("<int:pk>/check-in/board/", views.checkin_board, name="checkin_board"),
    path("<int:pk>/check-in/add/", views.checkin_add, name="checkin_add"),
    path("<int:pk>/check-in/undo/", views.checkin_undo, name="checkin_undo"),
    path("<int:pk>/check-in/walk-in/", views.walkin, name="walkin"),
]
