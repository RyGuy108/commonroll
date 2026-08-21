# Phase 4: Nomination-gated website-signup review

## Objective

Give nominated coordinators a private, browser-based workflow for reviewing
website signups before they enter contact staging. Reuse the coordinator's
ChurchCRM login, keep regular users outside the workflow, preserve an audit
trail, and prevent unapproved submissions from being exported.

## Delivered foundation

- [x] Added an upgrade-safe ChurchCRM community plugin source package.
- [x] Added a **Contact intake** menu item only for nominated user IDs (renamed
  in Phase 11 when migration contacts joined the same queue).
- [x] Added a one-time, signed, 60-second handoff from ChurchCRM to the review
  service without sharing passwords or contact data.
- [x] Added a private review dashboard with pending, approved, on-hold, and all
  views.
- [x] Added explicit approve and hold decisions with optional coordinator notes.
- [x] Kept decisions in an append-only audit log instead of rewriting the
  original submission queue.
- [x] Added replay protection, a separate review session cookie, 30-minute
  review sessions, CSRF protection, no-store responses, and anti-framing
  headers.
- [x] Added an authenticated download containing approved submissions only.
- [x] Changed the command-line export so its default output also contains only
  submissions whose latest decision is approved.

## What coordinators use

The CRM and review workflow are both websites. Nothing is installed separately
on each staff computer. A nominated coordinator:

1. signs in to the private ChurchCRM website;
2. opens **People → Contact intake**;
3. reviews the visitor's contact choices and duplicate warning;
4. selects **Approve for export** or **Place on hold**;
5. downloads the approved CSV or runs the private export command;
6. runs the approved file through Phase 2 contact staging before any ChurchCRM
   import.

Phase 5 adds the preferred one-contact-at-a-time duplicate preview and import
inside this workflow. The CSV path remains the controlled fallback and the path
for initial Google Sheets, email-list, and approved WhatsApp migrations.

The browser may move from the CRM host to the separate review host, but the
signed handoff makes that feel like one staff workflow. Regular ChurchCRM users,
non-nominated administrators, and visitors cannot open the review dashboard.

## Local preview

Restart DDEV once so the new environment settings and local plugin link are
loaded:

```bash
ddev restart
```

The demonstration database's ChurchCRM user ID `1` is nominated locally. Log in
with the existing demonstration administrator account and open:

```text
http://iskcon-round-rock-crm.ddev.site/plugins/iskcon-intake-review/launch
```

To create a fictional item for review, submit the public form at:

```text
http://iskcon-round-rock-crm.ddev.site:8081
```

Never enter real congregation information into the local demonstration system.
The trusted local HTTPS addresses remain available after installing DDEV's
local certificate authority; the HTTP addresses above avoid a certificate
warning in a fresh development browser. Production review access requires
trusted HTTPS.

## Nomination model

Production reviewers are configured as a comma-separated list of ChurchCRM
person/user IDs in `ISKCON_REVIEW_ALLOWED_USER_IDS`. Administrator status alone
does not grant review access. This deliberately follows the temple nomination
decision instead of assuming every system administrator should see website
submissions.

Removing an ID prevents the next handoff immediately. An already-open review
session lasts no more than 30 minutes, so urgent removal should also revoke the
user's ChurchCRM login and invalidate intake sessions at the hosting layer.

## Private records

The ignored `.local/public-intake/` directory contains the local demonstration
records:

| File | Purpose |
| --- | --- |
| `submissions.jsonl` | Original append-only website submissions |
| `review-decisions.jsonl` | Append-only coordinator decision history |
| `review-nonces.json` | Short-lived one-time sign-on replay protection |
| `rate-limits.json` | Hashed public-form rate-limit state |

The dashboard calculates each submission's current status from its latest
decision. A later hold therefore supersedes an earlier approval without erasing
the earlier audit entry.

## Approved-only export

The dashboard's **Download approved CSV** action is authenticated and never
includes pending or held submissions. The command-line equivalent is:

```bash
ddev exec php scripts/iskcon-public-intake-export.php
```

It writes the approved rows to:

```text
.local/contact-imports/incoming/website-signups.csv
```

The CSV is still an intermediate private file. Review it and run Phase 2 contact
staging before importing once into ChurchCRM.

## Phase 4 security boundary

At the end of Phase 4, the ChurchCRM plugin read only the current logged-in
user's numeric ID and server-managed environment settings. The review sign-on
assertion still contains only the user ID, issuer, audience, timestamps, and a
random one-time identifier, and it is posted rather than placed in a URL.

Phase 5 deliberately extends the same plugin with database read/write
permissions for the separate, confirmed contact-import path. Its narrower
approved-contact assertion, duplicate preview, and write controls are described
in `PHASE_5.md`; the ordinary review sign-on remains free of contact data.

The intake service remains the only component that reads the submission and
decision files. Review responses are marked `no-store`, review pages cannot be
framed, and the public intake session uses a distinct cookie name so it cannot
collide with the ChurchCRM session during local development.

## Production gate

Do not expose the review workflow to real coordinators until all of these are
complete:

- [ ] Nominate primary and backup reviewers and record their ChurchCRM IDs.
- [ ] Generate a unique `ISKCON_REVIEW_SSO_KEY` of at least 32 random bytes and
  store the same secret in the CRM and intake-service secret managers.
- [ ] Set the production `ISKCON_REVIEW_URL` to the trusted HTTPS intake host.
- [ ] Package, scan, checksum, review, and install the community plugin through
  ChurchCRM's approved plugin process; the DDEV symlink is local-only.
- [ ] Approve retention, correction, deletion, backup, and restore procedures
  for submissions and decision logs.
- [ ] Put the review and public endpoints behind production logging, monitoring,
  backup, and incident-response controls that do not log form bodies.
- [ ] Test nomination removal, assertion replay rejection, session expiry,
  approve-to-hold changes, approved-only export, staging, and one-time import.

## Phase 4 completion criteria

The development foundation is complete when automated and browser checks pass.
The operational phase is complete only after the production gate is approved
and a nominated coordinator performs a sanitized end-to-end rehearsal.
