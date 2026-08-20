# Phase 6: Consent-aware communication audiences

## Objective

Turn approved ChurchCRM contact records into usable email and WhatsApp
audiences without sending messages, weakening consent, or giving every
administrator access to private exports.

## Delivered foundation

- [x] Added a separate **Communication audiences** ChurchCRM plugin and People
  menu item for nominated coordinators.
- [x] Kept communication nomination separate from administrator and
  website-signup reviewer status.
- [x] Built independent email and WhatsApp eligibility from the matching
  recorded consent field.
- [x] Required `Confirmed` consent; blank, unknown, and declined values are
  excluded rather than inferred from an older list.
- [x] Honored ChurchCRM's configured **Do Not Email** person property for every
  email audience.
- [x] Excluded people in deactivated families.
- [x] Added optional temple-events, news, classes, volunteering,
  children/youth, and Bhakti Vriksha interest filters.
- [x] Applied a conservative shared-contact rule: every active person linked
  to an email address or phone number must have confirmed consent before that
  contact point is eligible.
- [x] Merged fully eligible shared contact points into one recipient.
- [x] Added a 200-row browser preview. Phase 7 now requires campaign approval
  before the private CSV and retains spreadsheet-formula injection protection.
- [x] Added no-store, anti-framing, no-referrer, content-type, and restrictive
  content-security headers.
- [x] Logged coordinator ID, channel, interest, and recipient count for each
  export without logging recipient contact data.
- [x] Added automated audience-rule and authenticated integration coverage.

## Coordinator workflow

The CRM remains a website. A coordinator can use it from an approved computer
without installing a desktop application.

1. Sign in to ChurchCRM.
2. Open **People → Communication audiences**.
3. Select **Email** or **WhatsApp**.
4. Optionally select the communication's recorded interest.
5. Check the included and excluded counts, then review the preview.
6. Continue into the Phase 7 campaign workflow for separate message approval.
7. Keep the CSV private, use only an approved sending process, and delete the
   working copy when finished.

The later approved CSV is preparation data, not proof that a message was sent.
Sending, delivery, unsubscribe handling, and provider suppression lists remain
outside this phase.

## Eligibility rules

| Rule | Email | WhatsApp |
| --- | --- | --- |
| Required person field | Email Consent = Confirmed | WhatsApp Consent = Confirmed |
| Required contact | Valid normalized email | Valid normalized mobile phone |
| ChurchCRM suppression | Do Not Email is excluded | Not applicable |
| Inactive family | Excluded | Excluded |
| Shared contact | Every active linked person must confirm email | Every active linked person must confirm WhatsApp |
| Interest filter | At least one fully consented linked person has the interest | Same |

An email address or phone number is counted as one recipient even when several
fully consented household members share it. People without a family are
treated as active because ChurchCRM does not give an unaffiliated person a
family deactivation state.

## Local preview

Restart DDEV so the new nomination setting and local plugin are applied:

```bash
ddev restart
ddev exec php scripts/iskcon-configure-local.php
```

Sign in with the demonstration administrator and open **People → Communication
audiences**. Use only fictional contacts for testing. The local nominated user
list is `1`; production values must be set outside source control.

## Production gate

- [ ] Nominate a primary and backup communications coordinator by ChurchCRM
  person/user ID; do not nominate users solely because they are administrators.
- [ ] Confirm both nominees can read the four required person custom fields.
- [ ] Nominate the separate Phase 7 message approvers and decide which sending
  services are allowed.
- [ ] Reconcile provider-level unsubscribe/suppression records before any send.
- [ ] Establish a secure temporary-export storage and deletion procedure.
- [ ] Document consent correction, withdrawal, and retention procedures.
- [ ] Package, scan, checksum, approve, and install plugin version `1.0.0`.
- [ ] Test nomination removal, shared-contact conflicts, Do Not Email,
  deactivated families, interest filters, and export logging with sanitized
  production-like data.
- [ ] Verify a current database backup and restore rehearsal.

## Deferred intentionally

Phase 6 does not send email or WhatsApp messages, integrate Meta/Twilio or an
email marketing provider, update the public website, create member accounts,
or build a mobile app. Phase 7 adds message approval; a later sending phase
must still add provider suppressions, unsubscribe/withdrawal handling,
delivery logs, and credential management before direct sends are safe.
