from django.contrib import admin

from .models import StaffProfile


@admin.register(StaffProfile)
class StaffProfileAdmin(admin.ModelAdmin):
    list_display = ["user", "totp_confirmed"]
    exclude = ["totp_secret", "recovery_hashes"]
