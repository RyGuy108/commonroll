# Phase 11 — controlled contact migration

Phase 11 prepares the temple's existing Google Sheets, email-list, and approved
WhatsApp contact rosters for safe entry into ChurchCRM. It does **not** scrape
accounts, read WhatsApp chats, or assume that group membership is permission to
send messages.

## Delivered

- [x] A read-only migration preview is the default.
- [x] Exact email/phone duplicates are merged during staging.
- [x] Every source file is represented by a SHA-256 fingerprint and row count
  in a private, contact-free batch manifest.
- [x] Stable batch and contact IDs make reruns safe.
- [x] Any held record stops the whole commit before the review queue changes.
- [x] Non-held records enter the nominated-staff **Contact intake** queue; none
  enter ChurchCRM automatically.
- [x] The final import still handles only one approved contact at a time and
  rechecks current ChurchCRM email/phone duplicates immediately before writing.
- [x] Unknown or declined communication consent is preserved rather than
  converted into permission.
- [x] New ChurchCRM people retain contact sources, consent, migration batch ID,
  and source-row references in person custom fields.
- [x] Existing people can be linked without overwriting their current record.

No real contact data has been imported as part of development.

The command below currently targets the private DDEV rehearsal environment.
Real contacts should not be queued until production hosting is selected and a
deployment-specific, backed-up migration run has been approved.

## Private working area

Create the following ignored directories on the approved operator computer:

```text
.local/contact-imports/
├── incoming/                         original working CSV exports
└── review/
    ├── migration-batches.jsonl       append-only batch ledger
    └── migration-manifest.json       latest contact-free manifest
```

Real exports must never be committed to Git. Keep the authoritative originals
in an approved temple-controlled private location as well.

## Accepted inputs

The staging tool accepts common versions of these columns:

| Information | Accepted examples |
| --- | --- |
| Name | `First Name` + `Last Name`, `Full Name`, `Name` |
| Email | `Email`, `Email Address` |
| Mobile | `Mobile Phone`, `Phone`, `WhatsApp Number` |
| Email choice | `Email Consent`, `Subscription Status` |
| WhatsApp choice | `WhatsApp Consent`, `Messaging Consent` |
| Location | `Address`, `City`, `State`, `Zip`, `Country` |

Use [CONTACT_MIGRATION_TEMPLATE.csv](CONTACT_MIGRATION_TEMPLATE.csv) when an
existing list needs to be rearranged before migration.

## Operator workflow

1. Export the approved Google Sheet and email platform lists as CSV.
2. For WhatsApp, prepare a contact/consent roster. Do not export chat history.
3. Put working copies under `.local/contact-imports/incoming/`.
   Use at most one file for each source type in a batch so source-row references
   remain unambiguous.
4. Preview the batch (this changes nothing):

   ```bash
   ddev exec php scripts/iskcon-contact-migration.php \
     --input=google-sheets:.local/contact-imports/incoming/congregation.csv \
     --input=email-list:.local/contact-imports/incoming/newsletter.csv \
     --input=whatsapp:.local/contact-imports/incoming/whatsapp-roster.csv
   ```

5. If the preview reports held contacts, correct the source files and preview
   again. The commit is deliberately unavailable while any hold remains.
6. Back up the target CRM and intake state.
7. Confirm ChurchCRM has the Phase 11 person fields **Migration Batch ID** and
   **Migration Source Rows**, in addition to the Phase 2/5 contact fields.
8. Repeat the checked command with `--commit`.
9. A nominated reviewer signs in to ChurchCRM and opens **People → Contact
   intake**.
10. For every queued record, the reviewer checks the provenance and consent,
   then chooses **Approve for import** or **Place on hold**.
11. An approved record receives one final duplicate preview:
    - no match: create an unaffiliated Guest person;
    - one exact email/phone match: link without overwriting;
    - multiple matches: stop and resolve the CRM conflict first.

## Consent rules

- `Confirmed` permits only the named channel.
- `Declined` prohibits that channel.
- `Unknown` is not permission; a later explicit opt-in is required.
- WhatsApp group membership alone remains `Unknown`.
- A generic Google Sheets `Consent` value is ambiguous and remains under human
  review until its meaning is confirmed.

## Reruns and recovery

The same source-file contents produce the same batch and submission IDs. A
second commit reports those contacts as already queued instead of adding them
again. If a run is interrupted after some queue writes, rerunning the same
command adds only the missing records and then records the batch manifest.

The migration ledger and queue are append-only. Do not edit either by hand.
Restore them together from the pre-migration backup if an operator-level
rollback is required.

## Remaining temple decisions

- [ ] Nominate a primary and backup contact reviewer.
- [ ] Confirm which current list is authoritative for each channel.
- [ ] Document what every legacy consent/status column actually means.
- [ ] Choose production hosting and complete the production deployment.
- [ ] Supply the real CSV exports through an approved private transfer.
- [ ] Schedule a backed-up migration rehearsal with fictional or sanitized
  records before the real batch.
