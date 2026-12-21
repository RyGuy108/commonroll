from django.contrib import admin

from .models import CustomField, Family, ImportBatch, Note, Person


@admin.register(Person)
class PersonAdmin(admin.ModelAdmin):
    list_display = ["last_name", "first_name", "email", "mobile", "status", "family"]
    search_fields = ["first_name", "last_name", "email", "mobile", "spiritual_name"]
    list_filter = ["status", "email_ok", "text_ok", "photo_ok"]
    raw_id_fields = ["family"]


@admin.register(Family)
class FamilyAdmin(admin.ModelAdmin):
    list_display = ["name", "city", "home_phone", "active"]
    search_fields = ["name", "email"]


admin.site.register([CustomField, Note, ImportBatch])
