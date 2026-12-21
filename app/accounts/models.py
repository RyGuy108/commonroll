import hashlib
import secrets

from django.conf import settings
from django.db import models


class StaffProfile(models.Model):
    """Extra sign-in state for a staff account."""

    user = models.OneToOneField(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="staff")
    person = models.OneToOneField(
        "people.Person", null=True, blank=True, on_delete=models.SET_NULL, related_name="staff_account"
    )
    totp_secret = models.CharField(max_length=64, blank=True)
    totp_confirmed = models.BooleanField(default=False)
    totp_last_step = models.BigIntegerField(default=0)
    recovery_hashes = models.JSONField(default=list, blank=True)
    must_change_password = models.BooleanField(default=False)

    def __str__(self):
        return f"Staff profile for {self.user}"

    @staticmethod
    def _hash(code):
        return hashlib.sha256(code.replace("-", "").strip().lower().encode()).hexdigest()

    def new_recovery_codes(self, count=8):
        codes = [f"{secrets.token_hex(3)}-{secrets.token_hex(3)}" for _ in range(count)]
        self.recovery_hashes = [self._hash(c) for c in codes]
        self.save(update_fields=["recovery_hashes"])
        return codes

    def use_recovery_code(self, code):
        h = self._hash(code)
        if h in self.recovery_hashes:
            self.recovery_hashes = [x for x in self.recovery_hashes if x != h]
            self.save(update_fields=["recovery_hashes"])
            return True
        return False


def profile_for(user):
    profile, _ = StaffProfile.objects.get_or_create(user=user)
    return profile
