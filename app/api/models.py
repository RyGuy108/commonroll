import hashlib
import secrets

from django.conf import settings
from django.db import models


def digest(key):
    return hashlib.sha256(key.encode()).hexdigest()


class ApiToken(models.Model):
    """A key another program uses to read or change records. Only its hash is kept; the key is shown once."""

    audited = True

    name = models.CharField(max_length=80, help_text="What uses it, e.g. Website sign-up form.")
    prefix = models.CharField(max_length=12, editable=False)
    digest = models.CharField(max_length=64, unique=True, editable=False)
    roles = models.JSONField(default=list, help_text="The token can do what staff with these roles can do.")
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.SET_NULL, related_name="+")
    created_at = models.DateTimeField(auto_now_add=True)
    last_used_at = models.DateTimeField(null=True, blank=True)
    revoked_at = models.DateTimeField(null=True, blank=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return f"API token {self.name}"

    @classmethod
    def issue(cls, name, roles, user=None):
        """Make a token and return (token, key). The key can't be read again."""
        key = "crm_" + secrets.token_urlsafe(32)
        return cls.objects.create(name=name, roles=list(roles), prefix=key[:10], digest=digest(key), created_by=user), key

    @classmethod
    def find(cls, key):
        if not key or not key.startswith("crm_"):
            return None
        return cls.objects.filter(digest=digest(key), revoked_at__isnull=True).first()
