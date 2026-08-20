# Phase 7: Communication campaign approval

## Objective

Put a two-person control between consent-aware audience preparation and any
private contact export. A coordinator writes the exact message and selects the
audience, while a separately nominated person approves or rejects it. This
phase still does not send email or WhatsApp messages.

## Delivered foundation

- [x] Renamed the ChurchCRM navigation entry to **Communication campaigns**.
- [x] Kept coordinator and approver nomination separate from ChurchCRM
  administrator status and website-signup review access.
- [x] Added an external, private approval website so the community plugin does
  not create custom ChurchCRM tables or write files outside its directory.
- [x] Stored the exact plain-text title and message, channel, interest,
  recipient count, and one-way audience fingerprint—but no recipient names,
  email addresses, or phone numbers—in the approval audit log.
- [x] Made a submitted message immutable.
- [x] Required a different ChurchCRM user to approve or reject the campaign;
  the creator cannot decide their own campaign even if they hold both roles.
- [x] Disabled the older direct audience CSV route.
- [x] Limited an approved export to the original coordinator.
- [x] Rebuilt the live ChurchCRM audience immediately before export and stopped
  if any contact, consent, Do Not Email flag, family status, or interest changed.
- [x] Added short-lived signed browser handoffs, one-time nonce replay
  protection, 30-minute role sessions, CSRF protection, restrictive response
  headers, and append-only audit events.
- [x] Logged successful exports by campaign, approval event, coordinator,
  approver, channel, interest, and recipient count without contact data.
- [x] Added pure workflow tests and a fictional end-to-end coordinator/
  approver integration test.

## How staff use it

The CRM and approval area remain websites. Nothing is installed on each staff
computer.

### Coordinator

1. Sign in to ChurchCRM.
2. Open **People → Communication campaigns**.
3. Select **Prepare new campaign**.
4. Choose Email or WhatsApp and, when appropriate, an interest.
5. Review the eligible/excluded counts and contact preview.
6. Enter the exact plain-text title and message.
7. Create the draft, review it, and select **Submit for approval**.
8. After a separate approver approves it, open the campaign and select
   **Run fresh consent check & export CSV**.
9. Keep the CSV private, use only an approved sending process, and remove the
   working copy under the temple's retention procedure.

### Approver

1. Sign in to their own ChurchCRM account.
2. Open **People → Communication campaigns**.
3. Open the submitted campaign.
4. Review the exact message, channel, interest, creator, and recipient count.
5. Approve or reject it and record a short decision note.

Approval authorizes only the exact snapshot. It is not proof of sending, does
not override consent, and does not remain valid when the ChurchCRM audience
changes.

## State and audit model

Campaigns move through one forward-only sequence:

```text
Draft → Submitted → Approved
                  ↘ Rejected
```

The ignored `.local/communication-campaigns/` directory contains:

| File | Purpose |
| --- | --- |
| `events.jsonl` | Append-only draft, submit, approve, and reject events |
| `nonces.json` | Hashed, expiring handoff replay records |

The event log contains the message and audience metadata because an approver
must know exactly what was authorized. It does not contain recipient contact
data. Production backups and retention must therefore treat the log as private
operational data even though it is less sensitive than the congregation
directory.

All event timestamps are recorded in UTC and displayed with a `UTC` label.

## Local preview

Restart DDEV so the second private website and role settings are applied:

```bash
ddev restart
ddev exec php scripts/iskcon-configure-local.php
```

Local addresses:

```text
ChurchCRM:          https://iskcon-round-rock-crm.ddev.site
Campaign approval: https://iskcon-round-rock-crm.ddev.site:8084
```

The demonstration coordinator is ChurchCRM user ID `1`; the separate
demonstration approver is user ID `3`. Use only fictional contact and message
data. Production nominations and secrets must be set outside source control.

## Production gate

- [ ] Nominate primary and backup coordinators by ChurchCRM person/user ID.
- [ ] Nominate at least two approvers who are operationally independent from
  the people drafting campaigns.
- [ ] Confirm administrator status alone grants neither campaign role.
- [ ] Use separate individual accounts with two-factor authentication; never
  share coordinator or approver credentials.
- [ ] Host both private websites over trusted HTTPS and use one unique random
  shared key of at least 32 characters from the production secret manager.
- [ ] Protect, back up, restore-test, retain, and eventually dispose of the
  campaign audit log under an approved policy.
- [ ] Package, scan, checksum, approve, and install community plugin version
  `1.1.0`.
- [ ] Test nomination removal, session expiry, CSRF, handoff replay,
  self-approval denial, rejection, post-approval consent withdrawal,
  Do Not Email changes, deactivated families, and audit logging with sanitized
  production-like data.
- [ ] Select approved email and WhatsApp providers and reconcile their
  suppression/unsubscribe records before any real send.
- [ ] Verify a current database and campaign-audit backup and a successful
  restore rehearsal.

## Deferred intentionally

Phase 7 does not send messages, connect provider credentials, update delivery
status, process provider webhooks, add member logins, change the public Wix
website, or build a mobile app. A sending phase must add provider-level
suppression reconciliation, unsubscribe/withdrawal handling, credential
rotation, rate limits, delivery receipts, and failure recovery without
bypassing this approval gate.
