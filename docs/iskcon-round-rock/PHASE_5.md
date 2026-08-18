# Phase 5: Safe approved-contact import

## Objective

Close the website-signup loop without allowing a bulk upload or an accidental
second import to create duplicate people. A nominated coordinator must see the
ChurchCRM duplicate result and confirm one contact at a time.

## Delivered foundation

- [x] Added an **Imported** view and append-only ChurchCRM receipt log to the
  private review dashboard.
- [x] Added a two-minute signed handoff for one currently approved submission.
- [x] Bound the handoff to the same nominated ChurchCRM user who reviewed it.
- [x] Required both nomination and ChurchCRM **Add Records** permission before
  a new person can be created.
- [x] Compared normalized email and mobile-phone values with existing people
  before showing a confirmation.
- [x] Added separate plans for creating a person, linking one exact contact
  match without overwriting it, and stopping on multiple conflicting matches.
- [x] Re-ran the duplicate check immediately before the confirmed write.
- [x] Preserved source, separate email/WhatsApp consent, submission ID,
  submitted time, and interests in person custom fields for newly created
  contacts.
- [x] Excluded already-linked submissions from browser and command-line CSV
  exports.
- [x] Added CSRF, short expiry, no-store, anti-framing, reviewer binding, and
  one-time receipt replay controls.

## Coordinator workflow

The CRM and review tools remain websites; nothing is installed on each staff
computer.

1. Sign in to ChurchCRM and open **People → Website signups**.
2. Approve a pending submission.
3. Select **Check duplicates & import into ChurchCRM**.
4. Review the ChurchCRM result:
   - **No match:** create one unaffiliated Guest person.
   - **One match:** link the submission without changing that person.
   - **Multiple matches:** stop and resolve the conflict in ChurchCRM.
5. Confirm only after checking the name, email, and mobile phone.
6. Return to the **Imported** view, where the ChurchCRM person ID and time are
   retained.

The older CSV path remains available for controlled migrations from Google
Sheets, email lists, and approved WhatsApp rosters. Website contacts already
recorded by this workflow are omitted from that export.

## Duplicate and overwrite rules

- Email comparison is case-insensitive after normalization.
- U.S. ten-digit and eleven-digit phone numbers normalize to `+1...`; valid
  international `+` numbers retain their country code.
- Zero matches may create a person.
- Exactly one matched person may be linked, but no existing name, email,
  mobile phone, family, classification, or custom field is changed.
- More than one matched person always stops the workflow.
- A match that appears between preview and confirmation stops or changes the
  plan instead of creating a duplicate.
- A later hold decision never deletes a person. The dashboard keeps the import
  receipt visible so staff can make a deliberate CRM correction.

## Private records

The ignored `.local/public-intake/` directory now also contains:

| File | Purpose |
| --- | --- |
| `import-receipts.jsonl` | Append-only submission-to-ChurchCRM-person link log |

Receipts contain submission ID, ChurchCRM person ID, outcome, reviewer ID, and
time. They do not duplicate the contact's name, email address, or phone number.
The receipt log atomically rejects a reused receipt nonce or a second link for
the same submission.

## Local preview

Restart DDEV so the Phase 5 environment and custom fields are applied:

```bash
ddev restart
ddev exec php scripts/iskcon-configure-local.php
```

Use only fictional contacts. Sign in with the demonstration administrator,
open Website signups, approve a fictional item, and run the duplicate/import
preview. The resulting person should show the six ISKCON custom fields.

## Production gate

- [ ] Nominate primary and backup reviewers by ChurchCRM person/user ID.
- [ ] Give only intended importers **Add Records** permission.
- [ ] Create and verify the six named person custom fields before enabling
  import.
- [ ] Use trusted HTTPS for both hosts and a unique shared key stored in both
  secret managers.
- [ ] Package, scan, checksum, approve, and install plugin version `1.1.0`.
- [ ] Approve retention, backup, restore, correction, and deletion procedures
  for submissions, decisions, and import receipts.
- [ ] Test create, single-match link, name warning, multi-person conflict,
  preview-to-confirm race, receipt replay, session expiry, and nomination
  removal with sanitized data.
- [ ] Verify a current database backup and restore rehearsal before importing
  real contacts.

## Deferred intentionally

Phase 5 does not send email or WhatsApp messages, alter the existing public
website, create member logins, merge families, or import children. Those steps
need separate operational decisions and consent/audience safeguards.
