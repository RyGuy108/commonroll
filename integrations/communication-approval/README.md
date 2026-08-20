# ISKCON communication approval service

This small private web service holds immutable message drafts and append-only
approval events for the ChurchCRM communication-campaign plugin. It stores no
recipient names, email addresses, or phone numbers. ChurchCRM retains contact
data and performs a fresh consent and audience-fingerprint check at export.

## Roles and workflow

1. A nominated coordinator builds a live ChurchCRM audience and creates the
   exact plain-text campaign draft.
2. The service stores the title, message, channel, interest, recipient count,
   and a one-way audience fingerprint.
3. The coordinator submits the immutable draft.
4. A separately nominated approver approves or rejects it. The creator can
   never decide their own campaign.
5. After approval, only the creator can ask ChurchCRM for the CSV. ChurchCRM
   refuses the export if the live audience differs from the approved snapshot.

The service uses short-lived HMAC-signed browser handoffs, one-time nonces,
30-minute role sessions, CSRF protection on state changes, security headers,
and private append-only JSONL storage under the ignored `.local/` directory.
It does not send email or WhatsApp messages and has no provider credentials.

Production must use trusted HTTPS URLs, a unique secret of at least 32 random
characters stored outside Git, independently nominated coordinator and
approver accounts, protected backups, and an approved retention policy.
Set the secret through `ISKCON_CAMPAIGN_SSO_KEY_FILE` in production; the direct
`ISKCON_CAMPAIGN_SSO_KEY` variable remains available for local development, but
both forms must never be configured together.
