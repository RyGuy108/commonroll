from django.contrib import admin

from .models import EmailMessage, EmailRecipient

admin.site.register([EmailMessage, EmailRecipient])
