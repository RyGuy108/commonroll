# Phase 3: Public website intake foundation

## Objective

Give the existing public website a safe path for visitor signups without making
the staff CRM public or writing unreviewed records directly into ChurchCRM.
The same versioned JSON contract can be retained when the public website is
refreshed and when a mobile client is considered later.

## Delivered foundation

- [x] Added a responsive public "Stay connected" form.
- [x] Added `POST /api/v1/submissions` and `GET /api/v1/health`.
- [x] Kept the public service on a separate local port from the staff CRM.
- [x] Added strict name, email, phone, interest, and consent validation.
- [x] Captured email and WhatsApp consent independently with a versioned notice.
- [x] Stored submissions in a private, ignored, append-only review queue.
- [x] Added duplicate fingerprints and possible-duplicate review flags.
- [x] Added a honeypot, request-size limit, origin allowlist, CSRF protection,
  security headers, and hashed rate limiting.
- [x] Added a repeatable export into the Phase 2 contact-staging workflow.
- [x] Added automated tests for validation, consent, storage, duplicate review,
  rate limiting, export, and ChurchCRM staging compatibility.

## Operating boundary

The public service does **not**:

- expose the ChurchCRM database or staff pages;
- create a ChurchCRM person automatically;
- create a member login;
- assume that providing an address means consenting to messages;
- send email or WhatsApp messages;
- modify the live Wix website.

Every submission starts with `pending_review`. Phase 4 provides the
nomination-gated dashboard where an authorized coordinator resolves duplicate
and consent questions. Only approved submissions can then be exported into the
Phase 2 staging process before any ChurchCRM import.

## Local preview

Start or restart DDEV:

```bash
ddev restart
```

The two local surfaces are:

| Surface | Local address |
| --- | --- |
| Staff CRM | `https://iskcon-round-rock-crm.ddev.site` |
| Public intake preview | `https://iskcon-round-rock-crm.ddev.site:8082` |

Run `mkcert -install` once if the Mac does not yet trust DDEV's local HTTPS
certificate. `ddev describe` also shows a direct local HTTP port for debugging.

Use fictional information only in the local preview.

## Review and staging workflow

Local submissions are stored at:

```text
.local/public-intake/submissions.jsonl
```

After reviewing submissions in the Phase 4 dashboard, export approved website
submissions:

```bash
ddev exec php scripts/iskcon-public-intake-export.php
```

This creates a private working file at:

```text
.local/contact-imports/incoming/website-signups.csv
```

Review that CSV, then run it through the same deduplication and consent checks
as the other contact sources:

```bash
ddev exec php scripts/iskcon-contact-stage.php \
  --input=website:.local/contact-imports/incoming/website-signups.csv
```

The export is repeatable and never deletes or rewrites queue entries. Review
decisions live in a separate append-only audit log. The coordinator must still
avoid importing the same approved export twice because ChurchCRM's native CSV
import creates new people rather than deduplicating against existing records.

## API contract

The initial request body accepts:

```json
{
  "firstName": "Example",
  "lastName": "Person",
  "email": "example.person@example.com",
  "mobilePhone": "+15125550199",
  "emailConsent": true,
  "whatsAppConsent": false,
  "privacyAcknowledged": true,
  "interests": ["events", "volunteering"],
  "notes": "Fictional example only",
  "sourcePage": "https://www.roundrockiskcon.com"
}
```

Valid submissions receive HTTP `202 Accepted`. Invalid submissions receive
HTTP `422` with field-specific errors. Production browser requests must come
from an allowed website origin. A future mobile app can retain the request
schema but must use an authenticated mobile/API gateway rather than pretending
to be an allowed browser origin.

## Production configuration gate

Do not link the live Wix website to this service until all of these are done:

- [ ] Select a production host and private storage/backup location.
- [ ] Provision a trusted HTTPS address such as
  `https://join.roundrockiskcon.com`.
- [ ] Set `ISKCON_INTAKE_ENV=production`.
- [ ] Generate a unique `ISKCON_INTAKE_HASH_KEY` with at least 32 characters
  and store it in the production secret manager.
- [ ] Set `ISKCON_INTAKE_ALLOWED_ORIGINS=https://www.roundrockiskcon.com`.
- [ ] Set `ISKCON_INTAKE_STORAGE_PATH` and
  `ISKCON_INTAKE_RATE_LIMIT_PATH` outside the public web root.
- [ ] Approve the privacy wording, data-retention period, and deletion process.
- [ ] Select a production bot-protection/WAF provider if the built-in controls
  are insufficient after testing.
- [ ] Configure the trusted reverse proxy to preserve the client address in
  `REMOTE_ADDR`; never trust a browser-supplied forwarding header directly.
- [ ] Nominate the coordinators who may review website submissions.
- [ ] Test backup restoration and the full review/export/import workflow.

## Existing website integration

The lowest-risk first integration is a **Stay connected** button on the Wix
site that opens the separately hosted form. Embedding it in an iframe can be
considered after production hosting and responsive testing; the service already
limits framing to the official website domains.

The current public site should also receive a content review before launch. Its
home page currently contains duplicated schedule content and displays a typo in
the contact email address, while the CRM's verified address is
`iskconofroundrock@gmail.com`.

## Phase 3 completion criteria

Phase 3 is complete when production hosting, privacy wording, reviewer access,
retention, bot protection, and backups are approved; a production-like test
submission passes the review and ChurchCRM import workflow; and the live Wix
site links to the trusted HTTPS form.
