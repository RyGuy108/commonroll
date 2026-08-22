# Phase 14 — secure member app services

Phase 14 turns the Expo preview into a complete member-facing companion while
keeping nominated staff administration in ChurchCRM.

## Delivered

- A **My Temple** dashboard for household, Vidya, activity, reminder, and
  member-care features.
- Adult household invitations requiring the requesting adult's confirmation,
  the invited adult's consent, and final nominated staff review. The API never
  exposes a member directory or confirms whether an arbitrary email exists.
- Enrollment-scoped Gopal Vidya, Govinda Vidya, and Gauranga Vidya
  announcements, assignments, resources, schedule changes, and cancellations.
- A private activity timeline for linked program registrations, seva status and
  hours, contributions, and receipt references.
- In-app class, event, seva, and household reminder preferences. Email and
  WhatsApp consent remain separate CRM communication records.
- Secure profile-correction, privacy-question, and account-deletion requests.
  Deletion is a reviewed workflow because legal, safeguarding, and finance
  records may have retention duties.
- A versioned member API that returns only the signed-in member's projection.
- Provider-neutral OpenID Connect authorization code + PKCE in the app, native
  encrypted credential storage, web session-only storage, refresh, revocation,
  and local sign-out.

## Security contract

The CRM accepts only RS256 access tokens signed by the configured public key.
Tokens must have the exact HTTPS issuer and API audience, the `temple:member`
scope, a maximum 15-minute lifetime, a unique `jti`, and a staff-verified
positive `crm_person_id`. Identity is taken only from the verified token; the
device cannot choose a CRM person ID.

Member API responses are `no-store`, use exact CORS origins for web clients,
and omit internal staff notes, request details, payment credentials, and all
records belonging to other people. Mutations are rate-limited and written to
the append-only Temple Operations audit store with atomic duplicate guards.

The app never contains a staff key, consumes a staff ChurchCRM browser session,
or grants an administrative role. Preview mode uses fictional records and
disables all changes.

## Production activation checklist

1. Approve which adults may receive member accounts and how staff verify the
   account-to-ChurchCRM mapping.
2. Select an OpenID Connect provider that can issue RS256 JWT access tokens and
   a trusted `crm_person_id` claim after mapping.
3. Configure the app client without a client secret and register the native and
   web redirect URIs.
4. Place the provider's pinned RSA public key at
   `STATE_DIR/operations/member-api-public.pem`, configure issuer, audience,
   optional key ID, and exact HTTPS member-web origins, and run the production
   readiness check.
5. Use fictional staging accounts to test separation between two unrelated
   members, household mutual consent, staff approval, Vidya enrollment scope,
   token expiry/refresh/revocation, and account-request review.
6. Approve privacy wording, icon/branding, and store disclosures; then create
   internal iOS and Android builds for physical-device testing.

Until those choices are approved and configured, production member sign-in
remains disabled by design while the full fictional preview is available for
visual review.
