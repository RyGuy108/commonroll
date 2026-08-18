# Phase 2: Temple configuration and contact onboarding

## Objective

Configure the local CRM for ISKCON of Round Rock, define nomination-based
access, and prepare a privacy-conscious path for contacts from email lists,
Google Sheets, and WhatsApp.

## Delivered foundation

- [x] Verified the public temple address, phone, and email.
- [x] Added a versioned, non-secret temple configuration.
- [x] Applied the temple identity and Central time zone to the local CRM.
- [x] Disabled public self-registration in the internal CRM baseline.
- [x] Added contact-source, email-consent, and WhatsApp-consent custom fields.
- [x] Documented nomination-based access profiles and ChurchCRM's directory
  visibility limitation.
- [x] Added a private, ignored staging area convention.
- [x] Added a CSV staging, normalization, consent-review, and deduplication tool.
- [x] Added sanitized automated tests for the staging tool.

## Pending organizational inputs

- [ ] Nominate the primary and backup system administrators.
- [ ] Nominate the CRM, finance, and event coordinators as needed.
- [ ] Approve the fiscal-year start month.
- [ ] Approve initial donation funds and reporting categories.
- [ ] Export representative files from each confirmed contact source.
- [ ] Decide whether children, donations, and historical events are in the first
  production migration.
- [ ] Select production hosting, backup retention, and outbound email provider.

## Completion gate

Phase 2 is complete after nominees approve the access matrix, sanitized examples
from all three source types pass staging, review counts reconcile, and a
sanitized ChurchCRM import succeeds without unmapped required fields.
