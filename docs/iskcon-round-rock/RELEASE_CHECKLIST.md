# Release checklist

Work through this before the staff UI goes live, and again for each later
release. Tick items in the pull request or the private record, not here.

## Code

- [ ] The staff UI pull requests are merged in order, starting with the
      ChurchCRM 7.8.8 upgrade.
- [ ] The full CI suite passes on `main`, including the ISKCON staff UI specs
      (accessibility at 390, 768 and 1440 px, and the roles spec).
- [ ] `npm run lint` passes locally, including the contact staging and import
      rehearsal checks.

## Staging

- [ ] Staging is set up as [STAGING.md](STAGING.md) describes, with the staff
      UI plugin on.
- [ ] The made-up import rehearsal gives 34 rows in, 22 staged, 2 held, and the
      review step shows 22 people and 0 skipped.
- [ ] The import integration test passes in DDEV.
- [ ] An admin and a volunteer test account each sign in and see what
      [ACCOUNTS.md](ACCOUNTS.md) says they should.
- [ ] A backup made on staging restores cleanly
      ([BACKUP_RESTORE.md](BACKUP_RESTORE.md)).

## People and decisions (temple leadership)

- [ ] Primary and backup administrators are nominated and approved.
- [ ] Volunteer coordinators are nominated, with a profile each.
- [ ] Production hosting, backup retention and the outgoing email provider are
      chosen.
- [ ] The launch date is agreed.

## Go-live

- [ ] Production has HTTPS, a private database and its own credentials; no
      demonstration data or test accounts.
- [ ] The staff UI plugin is on in production.
- [ ] The stock "Church Service" event type is renamed (for example to Sunday
      Feast) at `/event/types`, and the "Bible Study" group type is renamed
      (for example to Study Group) at `/admin/system/options?mode=grptypes`.
- [ ] The temple's own logo is uploaded on Church Information
      (`/admin/system/church-info`) as a PNG or JPG, up to 1200 × 400 px. Until
      then the header and sign-in pages show the plugin's lotus mark.
- [ ] Staff accounts are created and two-factor sign-in is on for each.
- [ ] A full backup is made right before the real contact import.
- [ ] The real contact import follows [CONTACT_IMPORT.md](CONTACT_IMPORT.md),
      and the counts reconcile with the review CSV.
- [ ] A backup is made right after the import, and the first restore test is
      on the calendar.

## After go-live

- [ ] Quarterly: access review and restore test.
- [ ] Each ChurchCRM release: follow [UPGRADE.md](UPGRADE.md), never the in-app
      upgrade wizard.
