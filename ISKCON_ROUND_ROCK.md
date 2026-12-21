# ISKCON Round Rock CRM

This repository is the Phase 1 foundation for ISKCON Round Rock's internal
congregation-management system. It is based on the stable ChurchCRM 7.8.8
release and keeps the official ChurchCRM repository configured as `upstream`.

## What Phase 1 provides

- A private, browser-based CRM for authorized temple staff.
- People, families, groups, events, attendance, donations, and reports.
- An isolated local development environment populated only with demonstration
  data.
- A documented path toward a hosted production system at a private address such
  as `https://crm.roundrockiskcon.com`.
- An upgrade-safe customization policy: use community plugins and external APIs;
  do not modify ChurchCRM core business logic for temple-specific features.

The public Wix website at `https://www.roundrockiskcon.com` remains separate
during Phase 1. Public registrations and member-facing pages will be connected
in later phases.

## Local development

Clone without old file contents. The full history is about 3 GB, almost all
of it upstream's old Playwright screenshots and videos (1.6 GB) and old
translation files (1.4 GB). A partial clone keeps every commit but downloads
file contents only when you check them out, about 60 MB:

```bash
git clone --filter=blob:none https://github.com/RyGuy108/iskcon-round-rock-crm.git
```

ChurchCRM runs locally in containers managed by DDEV. After installing a
supported Docker provider and DDEV:

```bash
colima start
ddev start
ddev setup-churchcrm
ddev configure-iskcon
ddev launch
```

`ddev configure-iskcon` applies the public, non-secret temple identity and
contact-tracking custom fields to a refreshed local demonstration database.

The local site is available at:

```text
https://iskcon-round-rock-crm.ddev.site
```

The development database contains sample data. Never place real congregation,
contact, donation, or pastoral data in the local development environment.

Phase 2 contact exports belong under `.local/contact-imports/`; that entire
directory is ignored by Git. Read
[Contact staging and import](docs/iskcon-round-rock/CONTACT_IMPORT.md) before
handling an export.

The first time HTTPS is configured on a Mac, run `mkcert -install` in Terminal
and enter the Mac administrator password when prompted. Until that one-time step
is completed, the local CRM is also available over HTTP at
`http://iskcon-round-rock-crm.ddev.site`.

When work is finished, stop the project with `ddev stop`. Colima can remain
running for other container projects or be stopped with `colima stop`.

## Repository relationship

```text
upstream  ChurchCRM/CRM (official releases and security updates)
main      ISKCON Round Rock stable integration branch
feature/* Short-lived feature or configuration branches
```

The repository currently has no `origin` remote. Add an empty private GitHub
repository as `origin` only after the organization has decided who will own the
source code and who should be granted access.

The local repository is currently owned by the user. Pushing it to the user's
GitHub account requires a valid authenticated `gh` session before an `origin`
remote can be created.

## Phase 1 documentation

See [Phase 1 implementation](docs/iskcon-round-rock/PHASE_1.md) for the setup,
security, configuration, data-import, and production-readiness checklist.

See [Phase 2 implementation](docs/iskcon-round-rock/PHASE_2.md) for the temple
configuration, nominations, and contact-onboarding checklist.

## Running the CRM

- [Staff accounts](docs/iskcon-round-rock/ACCOUNTS.md)
- [Backup and restore](docs/iskcon-round-rock/BACKUP_RESTORE.md)
- [Upgrades](docs/iskcon-round-rock/UPGRADE.md)
- [Staging and import rehearsal](docs/iskcon-round-rock/STAGING.md)
- [Release checklist](docs/iskcon-round-rock/RELEASE_CHECKLIST.md)
