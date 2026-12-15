# Backup and restore runbook

Back up before every import, upgrade or bulk change, and on a regular
schedule. A backup counts only once a restore from it has worked.

## Make a backup

1. Sign in as an admin and open the backup page
   (`/admin/system/backup`).
2. Choose **Full Backup** (database and uploaded photos). **Database Only** is
   fine right before an import.
3. Press **Generate & Download Backup** and save the file.
4. Encrypt it before it leaves the computer (for example with 7-Zip and a
   strong password kept in the temple's password manager).
5. Keep two copies: one on-site and one off-site. Name each with the date,
   for example `crm-backup-2027-01-04.tar.gz.7z`.

For automatic copies, turn on the External Backup plugin on the same page and
point it at the temple's WebDAV storage. Choose the retention with the temple
leadership; see the open hosting decisions in [PHASE_2.md](PHASE_2.md).

## Restore

Restoring replaces everything in the CRM with the backup's contents. Do it on
staging first.

1. Make a fresh backup of the current state, in case you need to go back.
2. Open the restore page (`/admin/system/restore`).
3. Upload the decrypted backup file and wait for the success message.
4. Sign in again and check:
   - the people, family and donation counts on the dashboards match the
     numbers you noted when the backup was made;
   - a few known records open, with their photos;
   - an admin and a volunteer can both sign in.

## Restore test (each quarter)

1. Take the latest off-site backup.
2. Restore it on staging ([STAGING.md](STAGING.md)), never on the live CRM.
3. Run the checks under **Restore** above.
4. Write the date, the backup file name and the result in the private record.
5. Wipe the staging copy afterwards, because it holds real member data.
