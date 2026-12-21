from django.contrib import admin

from .models import Attendance, Event, EventType

admin.site.register([EventType, Event, Attendance])
