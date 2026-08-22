# ISKCON Temple Operations

Temple Operations is the public and operational data layer shared with the
native ChurchCRM workspace. It keeps the private member directory in ChurchCRM
while giving nominated teams a focused ISKCON workspace for:

- festivals, recurring events, capacity, parking, and prasadam planning;
- separate Gopal Vidya, Govinda Vidya, and Gauranga Vidya tracks with instructor,
  schedule, age guidance, waitlist, attendance, resources, and class updates;
- child/guardian emergency, allergy, pickup, waiver, and photo-consent records;
- seva shifts, skills, assignment, check-in, completion, and hours;
- visitor/devotee inquiries, assignment, follow-up dates, and private notes;
- seva campaigns, multi-method pledge/contribution references, receipts, and
  opt-in donor-wall recognition;
- website announcements and a read-only JSON feed;
- a member view of CRM-linked registrations, seva, contributions, and private
  updates for the member's linked Vidya classes;
- adult household invitations with mutual member consent and nominated staff
  approval, without self-editing safeguarding-sensitive CRM family records;
- operational summary reporting.

It does not process payments, send messages, or directly edit ChurchCRM data.
All writes are appended to a private audit log; updates produce new revisions.
Nominated staff normally use the native **Temple Operations** page inside
ChurchCRM. The standalone `/staff` and `/member` routes remain available for
service isolation, troubleshooting, and backward-compatible sign-on.

## Routes

| Method | Route | Audience | Purpose |
| --- | --- | --- | --- |
| `GET` | `/` | Public | Published programs, seva, campaigns, and inquiry form; `?embed=wix` enables the allowlisted website presentation |
| `GET` | `/register` | Public | Event/program registration with guardian safety fields |
| `GET` | `/volunteer` | Public | Seva-shift signup |
| `GET` | `/pledge` | Public | Pledge/reference form; no payment credentials |
| `POST` | `/submit` | Public | Origin-, CSRF-, honeypot-, and rate-limited form intake |
| `GET` | `/api/v1/site-feed` | Public | PII-free Wix/future-app publishing feed |
| `POST` | `/staff/sso` | CRM handoff | One-time nominated staff sign-on |
| `GET` | `/staff` | Nominated staff | Role-scoped operations dashboard |
| `POST` | `/staff/records` | Nominated staff | Create a role-scoped record |
| `POST` | `/staff/records/update` | Nominated staff | Append a status/follow-up revision |
| `POST` | `/member/sso` | CRM handoff | One-time member sign-on |
| `GET` | `/member` | Signed-in member | CRM-person-linked activity |
| `POST` | `/member/family/invitations` | Signed-in member | Invite an existing adult member account into a household group |
| `POST` | `/member/family/respond` | Signed-in member | Accept, decline, or cancel a household request |
| `GET` | `/health` | Monitor | Non-sensitive health response |

## Private configuration

Production uses `ISKCON_OPERATIONS_SSO_KEY_FILE` and private paths under
`/var/lib/iskcon/operations`. `ISKCON_OPERATIONS_ALLOWED_ORIGINS` must contain
the approved HTTPS website origins. `ISKCON_OPERATIONS_EMBED_ORIGINS` is a
separate subset allowed to frame explicit `?embed=wix` public pages. Public
forms also require the canonical `ISKCON_OPERATIONS_PUBLIC_ORIGIN`; this avoids
trusting a browser-controlled Host header. Public records never accept a CRM
person ID from the browser; a nominated coordinator links the record later.

Local DDEV runs the service at
`http://iskcon-round-rock-crm.ddev.site:8085`. The related community plugin is
installed by the DDEV post-start hook.

Run the focused test with:

```bash
ddev exec php test/iskcon/temple-operations-test.php
ddev exec php scripts/iskcon-temple-operations-seed.php
```

See `docs/iskcon-round-rock/PHASE_9_TEMPLE_OPERATIONS.md` for scope and the
human decisions required before real public use.
See `docs/iskcon-round-rock/PHASE_10_WIX_INTEGRATION.md` for the public website
integration and launch gate.
See `docs/iskcon-round-rock/PHASE_13_MEMBER_HOUSEHOLDS_AND_VIDYA.md` for the
household security model and Vidya member-update workflow.
