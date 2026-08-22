# Phase 10: Wix website integration

Phase 10 prepares the existing Wix website to use the approved public parts of
the CRM platform without exposing ChurchCRM, staff sessions, review queues, or
private contact data. This repository phase creates and tests the integration;
it does not sign in to Wix or publish the live site.

Phase 15 expands this foundation into a complete responsive Wix Studio reference
with Visit, Programs, Vidya, Seva, Support, About, Contact, and member-login
routing. See `PHASE_15_PRE_HOSTING.md`; the security boundary below is unchanged.

## Implemented

- [x] Added an explicit `?embed=wix` presentation for public Temple Operations
  and Stay Connected pages.
- [x] Added separate frame-ancestor allowlists so a public API origin is not
  automatically trusted to embed a page.
- [x] Kept all staff, member, review, and ChurchCRM routes non-embeddable.
- [x] Allowed the hosted public intake form to submit to its own production
  origin while retaining approved-Wix-origin checks for cross-origin API
  requests.
- [x] Added allowlisted source-page tracking for contact submissions. Untrusted
  URLs are replaced with the official home page and fragments are discarded.
- [x] Preserved embed mode through registrations, seva signups, pledges,
  inquiries, validation messages, and confirmation pages.
- [x] Added a responsive local website preview at port `8087` with sandboxed
  public frames and a visible not-live banner.
- [x] Added production environment, Compose, readiness, origin-subset, CSP,
  rendering, and regression coverage.
- [x] Added a Wix editor checklist and a direct-link fallback if a long embedded
  page is unreliable in Wix.

## Public and private boundary

| Surface | May appear on Wix | Contains |
| --- | --- | --- |
| Public Temple Operations | Yes, allowlisted embed or link | Published programs, events, seva, campaigns, donor-wall opt-ins, and public forms |
| Stay Connected | Yes, allowlisted embed or link | Contact preferences and explicit channel consent |
| ChurchCRM | Never | Members, families, contributions, notes, users, permissions |
| Operations staff/member routes | Never | Nominated queues and CRM-linked personal activity |
| Website review | Never | Pending submissions, decisions, duplicate checks, imports |
| Campaign approval | Never | Draft messages, approval records, and audience fingerprints |

The embed mode changes presentation only. It does not weaken validation,
origin checks, CSRF protection, rate limits, consent capture, nomination rules,
or the public-data allowlist.

## Current-site content findings

The live website needs a human content pass before the technical integration is
published:

- The Events page contains many 2023 and 2024 entries and should be replaced by
  current approved Operations records.
- The home page repeats the Sunday Feast schedule and the displayed Darshan
  time should be verified.
- The footer displays `iskconofroundrock@gmai.com`; the project-approved address
  is `iskconofroundrock@gmail.com`.
- The navigation says Bhakti Vidya serves ages 6–18 while the detailed class
  list currently ends at age 16; coordinators must approve one current range.
- Construction donation, donor-wall, tax, waiver, pickup, and photo statements
  need leadership and appropriate professional/insurer review before reuse.

These observations create review tasks only. They are not automatically copied
into published records.

## Local acceptance

Restart DDEV, seed fictional Operations records if needed, then open:

```text
http://iskcon-round-rock-crm.ddev.site:8087/
```

Test the preview at 390, 768, 1280, and 1600 CSS pixels. Complete each public
form with fictional information and verify that it appears only in the correct
nominated queue. Confirm that direct non-embed pages send
`frame-ancestors 'none'`, embed pages allow only the configured preview/Wix
origins, and staff/private routes always remain non-embeddable.

The main preview is now the proposed public website. Use
`/integration-preview` for the original sandboxed-frame acceptance checks.

## Production Wix steps requiring approval

- [ ] Select and deploy the production host and four HTTPS addresses.
- [ ] Approve privacy wording, notice version, retention, correction, and
  deletion handling.
- [ ] Approve child safety, waiver, pickup, emergency, allergy/accessibility,
  photo, donation, receipt, and donor-wall wording.
- [ ] Nominate at least two people for every required access group and enroll
  individual accounts in two-factor authentication.
- [ ] Reconcile stale/duplicate website content and approve every Operations
  record intended for publication.
- [ ] Create a Wix duplicate/preview, add the public embeds or direct links,
  correct the footer, and add accessible labels and fallbacks.
- [ ] Run fictional end-to-end form, review, import, publishing, access-removal,
  backup, restore, keyboard, screen-width, and error-state tests.
- [ ] Obtain temple leadership sign-off before publishing Wix or accepting real
  congregation information.

## Production addresses

The recommended example layout remains:

```text
https://www.roundrockiskcon.com                   public Wix site
https://community.roundrockiskcon.com/?embed=wix public programs and forms
https://join.roundrockiskcon.com/join?embed=wix  stay-connected form
https://crm.roundrockiskcon.com                   nominated staff only
```

The campaign approval host remains private to nominated coordinators and
approvers. It is not linked from Wix.

## What follows

Phase 11 is controlled migration of approved email-list, Google Sheets, and
WhatsApp contacts. Phase 12 connects selected email and WhatsApp providers with
unsubscribe, suppression, webhook, retry, and reconciliation controls. Phase 13
covers production launch, training, monitoring, incident rehearsal, updates,
and recurring access audits.

The member mobile app may proceed in parallel without changing these migration
phases. Its initial public screens consume the same PII-free site feed; private
member features remain gated on a dedicated mobile identity flow. See
`MOBILE_APP_FOUNDATION.md`.
