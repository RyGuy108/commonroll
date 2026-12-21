from django.contrib import admin

from .models import Membership, TempleGroup

admin.site.register([TempleGroup, Membership])
