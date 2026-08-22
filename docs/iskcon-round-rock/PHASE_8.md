# Phase 8: Production foundation and recovery

Phase 8 turns the local Phase 1–7 work into a deployable, provider-neutral
production foundation. It does not purchase hosting, change DNS, create real
accounts, import real contacts, or connect the live Wix website.

## Implemented in the repository

- [x] Added reproducible production images for ChurchCRM, public intake/review,
  and communication approval.
- [x] Added a private MariaDB network with no published database port.
- [x] Restricted all application HTTP ports to server loopback so only a host
  TLS reverse proxy can expose them.
- [x] Isolated the CRM, intake, and campaign web services on separate container
  networks; only the CRM can reach the private database network.
- [x] Added read-only application filesystems and separate private state mounts.
- [x] Added file-mounted database and HMAC secrets with direct-environment
  fallback retained only for local development.
- [x] Added safe CRM, intake, and campaign health endpoints/checks.
- [x] Added a production-readiness validator for domains, secrets, storage,
  HTTPS origins, image tags, and nomination separation.
- [x] Added encrypted, checksummed backup creation with no automatic deletion.
- [x] Added an isolated restore rehearsal that cannot select the production
  database or overwrite production state.
- [x] Added a reference Caddy HTTPS configuration and an operations runbook.
- [x] Added automated tests for secret-file loading and readiness policy.

## Security boundary

The three externally named websites remain separate:

| Address | Audience | Data boundary |
| --- | --- | --- |
| CRM host | Nominated staff | Full ChurchCRM directory and authorized modules |
| Intake host | Public form plus nominated review | Website submissions and review audit records |
| Campaign host | Nominated coordinators/approvers | Message and audience fingerprints, not recipient contact data |

All browser traffic must use trusted HTTPS. MariaDB is reachable only from the
private container network. The host firewall exposes only the reverse proxy.
Administrator status alone does not grant website-review, campaign-coordinator,
or campaign-approver access.

## Human decisions required before deployment

- [ ] Nominate primary and backup system administrators.
- [ ] Nominate primary and backup website reviewers.
- [ ] Nominate at least two communication coordinators and two different
  communication approvers.
- [ ] Approve the access matrix and confirm every nominee uses an individual
  account with two-factor authentication.
- [ ] Select the production host, responsible server administrator, and three
  DNS names.
- [ ] Approve backup retention, an off-server encrypted copy, restore-test
  frequency, log retention, incident ownership, and emergency access removal.
- [ ] Approve the website privacy wording, submission retention, correction,
  and deletion process.
- [ ] Approve the custom plugin packages, risks, checksums, and distribution
  location before installation.

## Staging acceptance gate

Do not use real congregation data until all of these pass:

- [ ] Production readiness and Compose configuration validation.
- [ ] Container build with pinned, reviewed base-image versions.
- [ ] Local and public HTTPS health checks.
- [ ] ChurchCRM bootstrap password replacement and two-factor enrollment.
- [ ] Nomination removal and session-expiry tests.
- [ ] Website submission, review, duplicate preview, and one-time import using
  fictional production-like records.
- [ ] Campaign draft, separate approval/rejection, self-approval denial,
  consent-change denial, and approved export using fictional recipients.
- [ ] Encrypted backup copied off-server and a successful isolated restore
  rehearsal with the result recorded by the responsible administrator.
- [ ] Server and application logs reviewed to confirm no secrets, form bodies,
  contact exports, 500 errors, or unexpected warnings were recorded.

## What follows Phase 8

1. **Phase 9 — Temple Operations:** manage programs, registrations, seva,
   inquiries, campaigns, publishing, and member activity in an ISKCON-focused
   workspace integrated into ChurchCRM.
2. **Phase 10 — Wix website integration:** prepare the existing site, approve
   privacy wording, link or embed the hosted intake form, verify allowed origins,
   and test desktop/mobile accessibility without exposing ChurchCRM.
3. **Phase 11 — controlled data migration:** obtain current email-list, Google
   Sheets, and WhatsApp exports; map consent; stage and deduplicate sanitized
   samples; approve counts; back up; then import real contacts in controlled
   batches.
4. **Phase 12 — communication safety:** provider-neutral suppressions,
   withdrawal handling, idempotency, private delivery state, and sandbox-only
   lifecycle checks. Real providers remain disabled pending selection.
5. **Phase 13 — member households and Vidya:** mutual-consent adult household
   grouping, staff review, separate Gopal/Govinda/Gauranga Vidya programs, and
   registration-scoped class updates in the member portal and app preview.
6. **Phase 14 — production activation:** select providers and hosting, configure
   mobile member identity, finish controlled migration, train nominees, conduct
   user acceptance and an incident drill, then complete production sign-off.

A mobile app remains optional. The current separated services and APIs preserve
that option without requiring any Phase 8 infrastructure change.
