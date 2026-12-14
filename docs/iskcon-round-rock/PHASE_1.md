# Phase 1: Internal CRM foundation

## Objective

Establish a secure, maintainable ChurchCRM installation for authorized ISKCON
Round Rock staff. Phase 1 does not replace the public Wix website and does not
introduce a mobile application.

## Target operating model

| Environment | Address | Data | Purpose |
| --- | --- | --- | --- |
| Local development | `https://iskcon-round-rock-crm.ddev.site` | Demonstration data only | Development and testing |
| Production | Proposed: `https://crm.roundrockiskcon.com` | Real temple data | Authorized staff use |
| Public website | `https://www.roundrockiskcon.com` | Public content only | Visitors and congregation |

ChurchCRM is a web application. Staff access the production installation through
a browser; it is not installed separately on every staff computer.

## Phase 1 workstreams

### 1. Local baseline

- [x] Start from stable ChurchCRM 7.6.1; upgraded to 7.8.8 in December 2026.
- [x] Preserve the official repository as the `upstream` Git remote.
- [x] Create a local `main` branch for temple work.
- [x] Give the DDEV project an ISKCON Round Rock-specific name and URL.
- [x] Start the DDEV environment.
- [x] Import a clean demonstration database.
- [x] Build frontend assets.
- [x] Verify that valid sample credentials authenticate and invalid credentials are rejected.
- [ ] Verify the forced password-change flow during a clean production installation.
- [ ] Run the existing automated smoke tests.

The demonstration seed intentionally behaves differently from a clean
production installation in some onboarding details. The production installation
must be tested independently before real users are invited.

### 2. Temple configuration

Configure these values through ChurchCRM's administration screens after the
local environment is verified:

- Display name: ISKCON of Round Rock.
- Address: 4305 Sam Bass Road, Round Rock, Texas 78681.
- Time zone: America/Chicago.
- Default country: United States.
- Default state: Texas.
- Default city: Round Rock.
- Supported language and locale preferences.
- Fiscal-year starting month.
- Donation funds and reporting categories.
- Outbound email sender and reply-to addresses.

Do not commit SMTP passwords, API keys, database passwords, or production
configuration files to Git.

### 3. Access and permissions

Create an individual account for each staff member. Shared administrator
accounts should not be used after initial setup.

Suggested access profiles:

| Profile | Intended access |
| --- | --- |
| System administrator | Configuration, users, upgrades, and all records |
| CRM coordinator | People, families, groups, events, and reports; no system administration |
| Finance | Donations, pledges, deposits, and finance reports |
| Event coordinator | Events, attendance, groups, and basic contact information |
| Group leader | Only the minimum people/group access required for assigned duties |

The exact ChurchCRM permission flags must be verified with temple leadership
before real accounts are created. Administrative and finance access should be
granted to the fewest people possible. Enable two-factor authentication for all
privileged users.

### 4. Data inventory and import

Before importing anything, identify every current source of member information:

- Spreadsheets and CSV files.
- Wix contacts and form submissions.
- Email distribution lists.
- WhatsApp or other messaging groups.
- Donation platforms and accounting exports.
- Event-registration forms.
- Paper records maintained by temple teams.

Create a field-mapping document before import. At minimum, define how these
concepts map into ChurchCRM:

- Individual person.
- Household or family.
- Member, visitor, donor, volunteer, and child classifications.
- Bhakti Vriksha, education, youth, and seva groups.
- Contact and communication consent.
- Duplicate-person detection rules.

Use a sanitized copy for test imports. Preserve the original exports as
read-only source files, and reconcile record counts before approving a
production import.

### 5. Production readiness

Production hosting must provide:

- HTTPS only.
- A supported PHP and MariaDB/MySQL environment.
- A private database that is not exposed directly to the internet.
- Daily encrypted database backups and regular restore tests.
- Separate production credentials from development credentials.
- Restricted server administration access.
- Application and server logging with an agreed retention period.
- A documented update process for ChurchCRM security releases.
- A rollback plan before every application or database upgrade.
- An incident owner and a process for removing staff access promptly.

Do not deploy the repository's demonstration credentials or sample database to
production.

## Customization boundary

Temple-specific capabilities must be implemented using one of these mechanisms:

1. ChurchCRM settings and supported configuration.
2. A community plugin under `src/plugins/community/`.
3. ChurchCRM's documented API through a separate integration service.

Direct changes to core ChurchCRM pages, models, or authentication code require
an explicit architectural review because they create upgrade and security
maintenance obligations.

## Phase 1 completion criteria

Phase 1 is complete when:

- The local CRM starts consistently from documented commands.
- The initial login and password-change flow work.
- Core people, family, group, event, attendance, and finance workflows have been
  tested with sample data.
- Temple configuration decisions are approved.
- Staff access profiles are approved.
- Existing data sources are inventoried and mapped.
- A production hosting and backup plan is approved.
- A test import succeeds and record counts are reconciled.
