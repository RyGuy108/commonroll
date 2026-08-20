# Phase 9: ISKCON Temple Operations

This phase adds the operational features identified from the current ISKCON of
Round Rock website without turning the CRM into a replacement marketing site.
The public Wix pages can remain the visual website; Temple Operations becomes
the controlled source for current schedules, registrations, seva, inquiries,
and approved campaign information.

## Implemented

- [x] Added an upgrade-safe ChurchCRM community plugin instead of changing core
  ChurchCRM tables, routes, locale catalogs, or menu code.
- [x] Added exact-label ISKCON terminology for navigation/headings, including
  Bhakti Vidya, Devotee Care, Temple Events, and Seva Contributions.
- [x] Added nomination-based administrator, program, volunteer, care, finance,
  and website-publisher access groups, separate from the core admin flag.
- [x] Added events/festivals with recurrence, capacity, parking, and prasadam
  planning.
- [x] Added classes/programs with term, age guidance, capacity, waitlist, and
  registration/attendance states.
- [x] Added guardian, emergency-contact, allergy/accessibility, pickup, waiver,
  and photo-consent fields.
- [x] Added seva shifts and signup states, skills, check-in, completion, and
  hours.
- [x] Added inquiry assignment, status, follow-up date, and private notes.
- [x] Added seva campaigns and contribution references for PayPal, Zelle,
  Venmo, check, corporate match, and other methods without collecting payment
  credentials.
- [x] Added receipt references and explicit donor-wall consent/threshold rules.
- [x] Added a website publishing queue and a PII-free JSON site feed.
- [x] Added a member portal for activity linked to the signed-in CRM person.
- [x] Added dashboard reporting for current operational queues.
- [x] Applied the maroon, saffron, cream, typography, card, form, table, and
  navigation design to the authenticated ChurchCRM interface.
- [x] Moved the role-scoped staff and member workspaces into the ChurchCRM shell
  while retaining the separate public Operations page and site feed.
- [x] Added a unified Seva Contributions section linking public campaigns and
  pledge references to ChurchCRM payments, deposits, funds, statements, and
  reports.
- [x] Added an optional website-derived starter set; every record starts as a
  draft and must be checked before publication.
- [x] Added production container, HTTPS hostname, secret, health, backup, and
  readiness coverage.

## Data and security boundary

Operational data uses a private append-only event log. A status or assignment
change writes a new revision; it does not erase the previous revision. Public
forms use a same-origin CSRF token, an origin allowlist, a honeypot, and a
privacy-preserving rate-limit key. Browser-submitted records cannot link
themselves to a CRM person.

The public feed exposes only published operational fields and explicit donor
wall entries. It never exposes registrations, guardian details, inquiries,
volunteer identities, emails, phone numbers, internal notes, or receipt
references.

## Access groups

| Group | Intended nominees | Capabilities |
| --- | --- | --- |
| Operations administrators | Primary and backup platform owners | All Temple Operations modules and draft templates |
| Program coordinators | Bhakti Vidya/event leads | Events, classes, registrations, waitlists, attendance |
| Volunteer coordinators | Seva leads | Shifts, assignments, check-in, completion, hours |
| Devotee-care coordinators | Trusted inquiry follow-up team | Visitor/devotee inquiries, assignments, private notes |
| Finance coordinators | Approved treasurer team | Campaigns, pledges, received status, receipt references |
| Website publishers | Approved communications/web team | Announcements and publish/archive status |
| Members | Eligible signed-in CRM users | Their own CRM-linked activity only |

Use individual accounts and nominate at least two people for every production
staff group. Remove a user ID from the relevant list when access is withdrawn;
existing Temple Operations sessions expire after one hour.

## Decisions before public launch

- [ ] Reconcile the conflicting age ranges, times, and stale dates currently on
  the website before publishing any starter draft.
- [ ] Approve the actual child/program waiver, emergency, pickup, and photo
  language with temple leadership and appropriate counsel/insurer.
- [ ] Decide which fields are required for adult-only programs versus minors.
- [ ] Approve the official event, Bhakti Vidya, course, Bharatanatyam, parking,
  shuttle, and prasadam ownership process.
- [ ] Approve the donation acknowledgment/receipt process and confirm that the
  CRM record is not being treated as a tax receipt by itself.
- [ ] Approve donor-wall wording and whether names should be displayed at all.
- [ ] Select the production Operations hostname and nominate every access group.
- [ ] Complete a fictional-data acceptance test for every role and public form.
- [ ] Connect the read-only site feed or direct form links to Wix only after the
  staging security and accessibility review passes.

## Future mobile app

No redesign is required to add a mobile app later. The public site feed already
provides a versioned read API, and the operational data/service boundary is
separate from ChurchCRM. A future app phase should add a dedicated mobile
identity flow and narrowly scoped authenticated APIs rather than reusing staff
browser sessions.
