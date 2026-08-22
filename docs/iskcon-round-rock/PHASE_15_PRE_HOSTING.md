# Phase 15 — pre-hosting completion

Phase 15 consolidates the implemented CRM, member, app, and public-site work
into one reviewable branch and stops before any production hosting or address
changes.

## Completed development

- ChurchCRM-based private staff system with ISKCON terminology and nominated
  Operations access groups.
- Safe public contact intake, review, duplicate checks, approved import, and
  channel-consent records.
- Consent-aware audiences, separate campaign approval, suppression, sandbox
  delivery, reconciliation, and audit history.
- Programs, events, Vidya, registrations, seva shifts and hours, campaigns,
  pledges, donor-wall consent, inquiries, and published website content.
- Adult household invitations with mutual consent and staff review; children
  remain staff-managed.
- Enrollment-scoped Gopal, Govinda, and Gauranga Vidya updates.
- Member activity, reminder preferences, profile correction, privacy questions,
  and reviewed deletion requests.
- Expo member app for iOS, Android, and web with provider-neutral OIDC + PKCE,
  short-lived tokens, exact CRM mapping, native secure storage, and a fictional
  non-mutating preview until identity is configured.
- Complete responsive public-site reference with Visit, Programs, Vidya, Seva,
  Support, About, Contact, member-login routing, live PII-free CRM feeds, safe
  form destinations, approval callouts, and a development-only integration page.
- Production containers, file-mounted secrets, readiness validation, health
  checks, encrypted backup workflow, and isolated restore rehearsal.

## Deliberately not performed

- No live Wix site was edited or published.
- No domain, DNS, HTTPS, production host, mailbox, or monitoring service changed.
- No identity or payment provider was selected or configured.
- No real people, email lists, Google Sheets, WhatsApp contacts, contributions,
  or child records were imported.
- No production staff or member account was created.
- No App Store, TestFlight, or Play Store submission was made.

## Human approvals still required before hosting

1. Name at least two nominees for each access group and identify the account
   owner, website publisher, privacy contact, finance approver, and backup owner.
2. Reconcile the current Sunday schedule, darshan hours, Vidya age ranges, term
   dates, teachers, contact phone, parking, accessibility, and social links.
3. Approve privacy, retention, correction, deletion, child safety, pickup,
   emergency, allergy, accessibility, waiver, and photo wording.
4. Approve the legal donation recipient, payment methods, tax and receipt
   language, refunds, corporate matching, and donor-wall consent.
5. Approve the official logo, public photos, app icon, and store disclosures.
6. Sign in to the temple Wix workspace and construct the private Studio draft
   from `integrations/wix-site/WIX_STUDIO_BUILD.md`.

## Stop line: hosting and addresses

The next phase begins only after the temple selects its production host and
approves the final HTTPS address layout. That phase will configure secrets,
backups, monitoring, mail, identity redirect URIs, Wix origins, app endpoints,
and DNS in staging first. Production publication and real-data migration remain
separate approvals after staging acceptance.
