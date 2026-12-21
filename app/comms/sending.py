"""Who gets an email from the CRM, and sending it one person at a time.

Only people marked Email OK with an address ever receive mail. Each person
gets their own message (To: just them), so no one sees anyone else's address.
"""
from django.conf import settings
from django.core import mail

from core import choices
from core.models import TempleSettings
from groups.models import TempleGroup
from people.models import Person

from .models import EmailMessage, EmailRecipient

FOOTER = (
    "You are getting this because you agreed to receive email from {name}. "
    "To stop, reply to this email and ask."
)


def audience_people(kind, group=None, status=None):
    """The people an audience covers, before consent is checked."""
    qs = Person.objects.only("id", "first_name", "last_name", "email", "email_ok", "status")
    if kind == "group" and group is not None:
        return qs.filter(memberships__group=group).distinct(), f"{group.name} group"
    if kind == "status" and status:
        label = choices.label(choices.STATUS, status)
        return qs.filter(status=status), f"Status: {label}"
    return qs.exclude(status__in=choices.inactive_statuses()), "Everyone (not inactive)"


def split_audience(people):
    """Return (recipients, skipped) where skipped is a list of (person, reason)."""
    recipients, skipped, seen = [], [], {}
    for p in people:
        address = (p.email or "").strip().lower()
        if not address:
            skipped.append((p, "No email address"))
        elif not p.email_ok:
            skipped.append((p, "Not marked Email OK"))
        elif p.is_inactive:
            skipped.append((p, "Marked inactive"))
        elif address in seen:
            skipped.append((p, f"Same address as {seen[address].full_name}"))
        else:
            seen[address] = p
            recipients.append(p)
    return recipients, skipped


def body_with_footer(body, temple=None):
    temple = temple or TempleSettings.load()
    return f"{body.rstrip()}\n\n--\n{FOOTER.format(name=temple.name)}\n"


def send(subject, body, audience_label, recipients, sender):
    """Send one email per recipient and log every attempt."""
    temple = TempleSettings.load()
    text = body_with_footer(body, temple)
    reply_to = [temple.email] if temple.email else None
    message = EmailMessage.objects.create(subject=subject, body=body, audience=audience_label[:200], sent_by=sender)
    rows = []
    connection = mail.get_connection()
    try:
        connection.open()
    except Exception as exc:
        error = f"Could not reach the mail server: {exc}"[:200]
        for p in recipients:
            rows.append(EmailRecipient(message=message, person=p, address=p.email.strip().lower(), status="failed", error=error))
        connection = None
    if connection is not None:
        try:
            for p in recipients:
                address = p.email.strip().lower()
                msg = mail.EmailMessage(
                    subject, text, settings.DEFAULT_FROM_EMAIL, [address], reply_to=reply_to, connection=connection
                )
                try:
                    msg.send()
                    rows.append(EmailRecipient(message=message, person=p, address=address, status="sent"))
                except Exception as exc:  # one bad address must not stop the rest
                    rows.append(EmailRecipient(message=message, person=p, address=address, status="failed", error=str(exc)[:200]))
        finally:
            connection.close()
    EmailRecipient.objects.bulk_create(rows)
    return message
