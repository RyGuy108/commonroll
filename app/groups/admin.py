from django.contrib import admin

from .models import Membership, Group

admin.site.register([Group, Membership])
