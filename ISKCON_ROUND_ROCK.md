# ISKCON Round Rock CRM

This repository is the phased foundation for ISKCON Round Rock's internal
congregation-management and website-intake system. It is based on the stable
ChurchCRM 7.6.1 release and keeps the official ChurchCRM repository configured
as `upstream`.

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

The Phase 3 public intake preview runs separately at:

```text
https://iskcon-round-rock-crm.ddev.site:8082
```

The Phase 7 private communication-approval area runs separately at:

```text
https://iskcon-round-rock-crm.ddev.site:8084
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

The private `origin` remote is
`https://github.com/RyGuy108/iskcon-round-rock-crm`. Repository access remains
separate from nomination-based production CRM access.

## Phase documentation

See [Phase 1 implementation](docs/iskcon-round-rock/PHASE_1.md) for the setup,
security, configuration, data-import, and production-readiness checklist.

See [Phase 2 implementation](docs/iskcon-round-rock/PHASE_2.md) for the temple
configuration, nominations, and contact-onboarding checklist.

See [Phase 3 implementation](docs/iskcon-round-rock/PHASE_3.md) for the public
website intake API, private review queue, and production launch gate.

See [Phase 4 implementation](docs/iskcon-round-rock/PHASE_4.md) for nominated
coordinator access, submission decisions, and approved-only export.

See [Phase 5 implementation](docs/iskcon-round-rock/PHASE_5.md) for safe
one-contact-at-a-time duplicate checking and approved-contact import.

See [Phase 6 implementation](docs/iskcon-round-rock/PHASE_6.md) for nominated,
consent-aware email and WhatsApp audience preparation.

See [Phase 7 implementation](docs/iskcon-round-rock/PHASE_7.md) for immutable
message drafts, separate approval, audit history, and fresh-consent export
checks.

See [Phase 8 implementation](docs/iskcon-round-rock/PHASE_8.md) for the
provider-neutral production stack, file-mounted secrets, health checks,
encrypted backups, isolated restore rehearsal, and live-deployment gate.

See [Phase 9 implementation](docs/iskcon-round-rock/PHASE_9_TEMPLE_OPERATIONS.md)
for temple programs, Vidya, seva, campaigns, public publishing, and the
nomination-gated Operations workspace.

See [Phase 10 implementation](docs/iskcon-round-rock/PHASE_10_WIX_INTEGRATION.md)
for the Wix boundary, public feeds and forms, safe embedding, and live-site
acceptance gate.

See [Phase 11 implementation](docs/iskcon-round-rock/PHASE_11_CONTACT_MIGRATION.md)
for controlled email-list, Google Sheets, and consented WhatsApp migration.

See [Phase 12 implementation](docs/iskcon-round-rock/PHASE_12_COMMUNICATION_SAFETY.md)
for provider delivery, unsubscribe, suppression, webhook, retry, and
reconciliation safeguards.

See [Phase 13 implementation](docs/iskcon-round-rock/PHASE_13_MEMBER_HOUSEHOLDS_AND_VIDYA.md)
for mutually approved adult household links and enrollment-scoped Gopal,
Govinda, and Gauranga Vidya updates.

See [Phase 14 implementation](docs/iskcon-round-rock/PHASE_14_MEMBER_APP.md) for
the secure iOS, Android, and web member experience.

See [Phase 15 implementation](docs/iskcon-round-rock/PHASE_15_PRE_HOSTING.md) for
the consolidated pre-hosting status, renovated public-site reference, approval
requirements, and explicit stop before hosting and address changes.
