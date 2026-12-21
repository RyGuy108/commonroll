from django.conf import settings
from django.db import models


class EmailMessage(models.Model):
    """An email sent from the CRM. Only people marked Email OK receive one."""

    subject = models.CharField(max_length=200)
    body = models.TextField()
    audience = models.CharField(max_length=200, help_text="Who it was for, e.g. Kirtan team.")
    sent_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL)
    sent_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-sent_at"]

    def __str__(self):
        return self.subject


class EmailRecipient(models.Model):
    STATUS_CHOICES = [("sent", "Sent"), ("failed", "Failed")]

    message = models.ForeignKey(EmailMessage, on_delete=models.CASCADE, related_name="recipients")
    person = models.ForeignKey("people.Person", null=True, on_delete=models.SET_NULL, related_name="emails")
    address = models.EmailField()
    status = models.CharField(max_length=10, choices=STATUS_CHOICES, default="sent")
    error = models.CharField(max_length=200, blank=True)
