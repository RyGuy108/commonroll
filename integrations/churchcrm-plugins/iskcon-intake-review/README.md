# ISKCON contact-intake review and import plugin

This community plugin is the authenticated bridge between ChurchCRM and the
separate public-intake review service. It checks the current ChurchCRM user ID
against the server-managed nomination list, then creates a signed review
assertion that expires in 60 seconds.

For an approved website signup or prepared migration record, the service can
post one short-lived signed contact back to the plugin. ChurchCRM checks
normalized email and mobile phone values before any write. The coordinator
sees one of three plans:

- create a new unaffiliated person;
- link the submission to exactly one existing person without overwriting it;
- stop because multiple people conflict.

Creating a person records separate email and WhatsApp choices. Website records
retain their submission ID, submitted time, and interests. Migration records
retain their source list, stable batch ID, and source-row references. Linking
an existing person deliberately changes no existing contact data.

## Server configuration

- `ISKCON_REVIEW_SSO_KEY` or `ISKCON_REVIEW_SSO_KEY_FILE`: shared random secret
  of at least 32 bytes; production should use the mounted file form.
- `ISKCON_REVIEW_URL`: absolute HTTPS URL of the review service SSO endpoint.
- `ISKCON_REVIEW_ALLOWED_USER_IDS`: comma-separated nominated ChurchCRM
  person/user IDs.

Production ChurchCRM must also have the Phase 2/5/11 person custom fields. A
nominated coordinator needs **Add Records** permission to complete an import;
nomination alone still permits review but never a database write.

The approved-contact assertion expires after two minutes, contains one
reviewed submission, is bound to the current nominated ChurchCRM user, and is
posted rather than put in a URL. The confirmation form uses ChurchCRM's session
CSRF token and re-runs the duplicate check immediately before a write.

The plugin never sends contact data to a third party. After a successful create
or link, it returns a one-time signed receipt containing only the submission
ID, ChurchCRM person ID, outcome, reviewer ID, and expiry. The review service
stores that receipt in an append-only private log.

The DDEV-only installer links this source directory into the ignored
`src/plugins/community/` runtime directory. Production must use a reviewed,
checksummed plugin package through ChurchCRM's approved plugin installer.
