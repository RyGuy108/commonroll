# Phase 13: Member households and Vidya classes

Phase 13 expands the signed-in member experience while preserving ChurchCRM as
the private source of truth. It adds consent-based household grouping and three
separate Vidya learning tracks.

## Secure household grouping

An adult member can invite another adult member by the email on that person's
existing CRM account. A connection is visible as approved only after:

1. the requester confirms both people use separate adult accounts;
2. the invitee signs in to the matching account and accepts; and
3. a nominated devotee-care coordinator reviews and approves it.

Requests use anti-forgery tokens, normalized exact-match identities, rate limits,
append-only audit revisions, safe output escaping, and atomic duplicate-pair
prevention. Members can cancel outgoing requests or decline incoming requests.
An invitation never grants CRM roles or exposes the member directory.

This workflow creates a member household connection. It deliberately does not
self-edit ChurchCRM's legal family, child, guardian, or pickup records. Those
changes remain staff-managed because they can affect safeguarding and authority.

## Vidya learning tracks

Bhakti Vidya has been separated into:

- **Gopal Vidya**
- **Govinda Vidya**
- **Gauranga Vidya**

Each program record can hold its track, instructor, schedule, audience/age
guidance, capacity, registration URL, and approved resource URL. Nominated
program coordinators can publish member-only announcements, assignments,
schedule changes, reminders, and resources with an optional due date.

Members see an update only when a coordinator has linked their signed-in CRM
person record to a registration for that program. The mobile preview has a
dedicated Vidya tab and clearly keeps private updates locked until production
member identity is configured.

## Production gate

- Nominate devotee-care reviewers and program coordinators.
- Confirm adult-member eligibility and the staff process for child/guardian data.
- Approve the three curricula, instructors, enrollment rules, and initial class
  updates.
- Configure a production member identity provider using authorization code with
  PKCE, short-lived tokens, revocation, and account deletion.
- Test the full requester/invitee/staff flow and class visibility with fictional
  accounts before enabling it for real members.
