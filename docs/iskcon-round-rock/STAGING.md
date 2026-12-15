# Staging guide

Staging is a private copy of the CRM for trying an import, an upgrade or a
restore before it touches the live system. Until production hosting is chosen,
staging is the DDEV environment on the administrator's computer.

## Set it up (DDEV)

```bash
colima start
ddev start
ddev setup-churchcrm      # fresh database with demonstration data
ddev configure-iskcon     # temple identity and contact custom fields
ddev launch
```

Then, as the demo admin:

1. Open the plugins page (`/plugins/management`) and turn on **ISKCON staff UI**.
2. Create one admin and one volunteer test account with made-up names
   ([ACCOUNTS.md](ACCOUNTS.md)).

## Rehearse a contact import (made-up data)

1. Copy the rehearsal files into the private staging area (the tool only reads
   from there), then stage them:

   ```bash
   mkdir -p .local/contact-imports/incoming
   cp test/iskcon/fixtures/rehearsal/*.csv .local/contact-imports/incoming/
   ddev exec php scripts/iskcon-contact-stage.php \
     --input=google-sheets:.local/contact-imports/incoming/google-sheets.csv \
     --input=email-list:.local/contact-imports/incoming/email-list.csv \
     --input=whatsapp:.local/contact-imports/incoming/whatsapp-roster.csv
   ```

   The count summary should show 34 rows in, 22 staged and 2 held.
2. Open the CSV import page (`/admin/import/csv`), upload
   `.local/contact-imports/staged/churchcrm-ready.csv`, and check that every
   column maps, including **Email OK** and **Text OK**.
3. Press **Review Import**. The review should show 22 people, 0 skipped, and
   11 people with Email OK and 10 with Text OK.
4. Press **Import Data** and spot-check a few people.
5. Run the import integration test, which repeats this against the API:

   ```bash
   ddev exec php test/iskcon/contact-import-integration-test.php
   ```

## Rehearse with real data

Only on this staging copy, only after the Phase 2 approvals, and only from
exports kept under `.local/contact-imports/` (ignored by Git). Wipe the staging
database afterwards with `ddev delete --omit-snapshot` and start again from
**Set it up**.

## Hosted staging later

When production hosting is chosen, make staging a second site on the same
host, with its own database and credentials, not reachable from the public
internet, and with outgoing email turned off so a rehearsal never messages
anyone.
