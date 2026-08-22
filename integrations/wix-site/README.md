# Wix Studio public website kit

This directory contains the complete pre-hosting reference build for the new
ISKCON of Round Rock public website. The reference is intentionally served
locally so leaders can approve design, copy, program structure, privacy
boundaries, and CRM connections before anyone changes the live Wix site.

It does not publish to Wix, change DNS, accept real donations, create real
member accounts, or expose the private CRM.

## Local website

After `ddev restart`, open:

```text
http://iskcon-round-rock-crm.ddev.site:8087/
```

The reference includes these production pages:

```text
/
/visit
/programs
/vidya
/seva
/support
/about
/contact-us
```

`/integration-preview` is development-only. It validates the two sandboxed
public frames and must not be added to the live Wix navigation.

## Content ownership

The final Wix Studio site owns presentation and evergreen public copy. Temple
Operations owns time-sensitive operational records:

| Content | System of record |
| --- | --- |
| About, visit guidance, philosophy, permanent contact details | Wix Studio |
| Published programs, events, and festivals | Temple Operations |
| Open seva shifts | Temple Operations |
| Approved support campaigns and donor-wall opt-ins | Temple Operations |
| Contact and channel-consent requests | Public intake and nominated review |
| Member family, activity, Vidya updates, and preferences | Member API |
| People, families, contributions, notes, permissions, and reports | Private ChurchCRM |

Do not copy events, shifts, or campaigns into a second Wix collection. The
public JSON feed prevents stale duplicate calendars and donation campaigns.

## Wix Studio build sequence

1. Create a new private Wix Studio site in the existing temple workspace.
2. Apply the colors, typography, spacing, pages, and responsive behavior in
   `WIX_STUDIO_BUILD.md` using this local reference as the acceptance target.
3. Reuse approved temple photography from the current Wix Media Manager. Do not
   copy old event dates, donation claims, schedules, or contact-form data.
4. Give content volunteers the narrowest collaborator role required; do not
   make ordinary editors co-owners or billing managers.
5. Connect the public feed and direct form links in a duplicated preview only.
6. Apply `LEGACY_REDIRECTS.csv` when the new page slugs are ready.
7. Test keyboard use and the mobile, tablet, laptop, and large-desktop layouts.
8. Stop before publishing or moving the domain. Hosting, addresses, identity,
   payment, real data, and leadership sign-off are separate production gates.

## Production integration placeholders

These values are examples only until hosting and addresses are selected:

```text
https://community.roundrockiskcon.com/api/v1/site-feed
https://community.roundrockiskcon.com/register?offering=...
https://community.roundrockiskcon.com/volunteer?shift=...
https://community.roundrockiskcon.com/pledge?campaign=...
https://join.roundrockiskcon.com/join?source=...
https://portal.roundrockiskcon.com
```

Never link the public website to the private staff CRM, review queue, campaign
approval area, or staff Operations workspace.

## Required approval before live use

- Current Sunday program and darshan hours
- Parking, accessibility, allergy, and visitor guidance
- Gopal, Govinda, and Gauranga Vidya ages, terms, teachers, safety, and pickup
- Privacy notice, retention, correction, deletion, and child safeguards
- Legal recipient, tax, payment, refund, receipt, and donor-wall wording
- Current social links, phone number, photos, and named content owners
- At least two nominees for each operational access group and two-factor login
- Hosting, HTTPS addresses, backups, recovery, monitoring, email, and identity

Use `docs/iskcon-round-rock/PHASE_15_PRE_HOSTING.md` for the full handoff.
