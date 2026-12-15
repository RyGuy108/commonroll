# Upgrade runbook

This CRM is a fork of ChurchCRM with temple changes in core files (the staff
UI plugin's header and notification changes among them). ChurchCRM's in-app
**System Upgrade Wizard** downloads the plain upstream release and would
overwrite those changes, so **do not use it**, even when the update menu offers
it to an admin.

## Upgrade a ChurchCRM release

1. Create a branch from `main`, for example `feature/upgrade-churchcrm-7.9.0`.
2. Merge the upstream release tag into it:

   ```bash
   git remote add upstream https://github.com/ChurchCRM/CRM.git  # once per clone
   git fetch upstream --tags
   git merge 7.9.0
   ```

3. Resolve conflicts, keeping the temple changes. The files most likely to
   conflict are `src/Include/Header.php`,
   `src/ChurchCRM/Service/NotificationService.php` and the staff UI plugin
   under `src/plugins/core/iskcon-staff-ui/`.
4. Run `npm run lint` and the PHP tests locally, then open a draft pull
   request. The full CI suite must pass, including the ISKCON staff UI specs.
5. Read the upstream release notes for database changes and new settings.

## Roll it out

1. Deploy the branch to staging ([STAGING.md](STAGING.md)) with a restored
   copy of the latest backup, and click through the release checklist
   ([RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md)).
2. Merge the pull request.
3. Make a full backup of the live CRM ([BACKUP_RESTORE.md](BACKUP_RESTORE.md)).
4. Deploy `main`, then open the CRM once as an admin so the database upgrade
   runs.
5. Check that an admin and a volunteer can sign in and that the dashboard
   counts match the backup's.

## Roll back

If the live CRM misbehaves after the upgrade:

1. Deploy the previous `main` commit.
2. Restore the backup from step 3 of **Roll it out**.
3. Note what went wrong in the pull request before trying again.
