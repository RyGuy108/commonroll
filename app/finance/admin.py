from django.contrib import admin

from .models import Deposit, Fund, Payment, PaymentLine, Pledge


class LineInline(admin.TabularInline):
    model = PaymentLine
    extra = 0


@admin.register(Payment)
class PaymentAdmin(admin.ModelAdmin):
    list_display = ["date", "giver_name", "method", "deposit"]
    inlines = [LineInline]
    raw_id_fields = ["family", "person", "deposit"]


admin.site.register([Fund, Deposit, Pledge])
