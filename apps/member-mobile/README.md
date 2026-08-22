# ISKCON Round Rock member app

This Expo app is the member-facing mobile surface for ISKCON of Round Rock. It
targets iOS, Android, and web from one TypeScript project. Nominated staff use
the protected browser-based CRM; staff controls never enter the app bundle.

## Implemented member experience

- public Home, Programs, Vidya, and Seva discovery using the PII-free Temple
  Operations feed;
- secure, provider-neutral OpenID Connect authorization-code sign-in with PKCE;
- native token storage through the operating system's encrypted credential
  store and session-only storage in the web preview;
- a private **My Temple** hub for household, activity, reminders, and support;
- mutual-consent adult household invitations followed by nominated staff
  review, with no public member directory;
- registration, seva-hour, contribution, and receipt-reference history;
- enrollment-scoped Gopal Vidya, Govinda Vidya, and Gauranga Vidya updates;
- member-app reminder preferences; and
- reviewed profile-correction, privacy-question, and account-deletion requests.

When identity is not configured, the private screens show explicitly labelled
fictional preview data and every modifying action remains disabled.

## Local setup

Copy `.env.example` to `.env.local` and adjust the URLs for the simulator,
device, or production environment. Then:

```bash
npm install
npm start
```

Use `npm run ios`, `npm run android`, or `npm run web` to open a target. A
physical phone cannot normally resolve the local DDEV hostname; use a reachable
LAN or HTTPS staging address in that case.

## Identity-provider contract

The provider must issue short-lived RS256 access tokens (15 minutes maximum)
with the `temple:member` scope and the configured audience. It must add the
immutable `crm_person_id` claim only after staff have verified the account-to-CRM
mapping. Tokens also require `iss`, `sub`, `name`, `email`, `iat`, `nbf` (or
`iat`), `exp`, and `jti`. The app is a public OAuth client and must never receive
a client secret.

## Verification

```bash
npm run typecheck
npm run lint
npm run export:web
```

## Release boundary

Before distribution, select the identity provider, approve member eligibility
and account-mapping rules, configure real HTTPS addresses and redirect URIs,
install the matching API public key, approve privacy wording and temple artwork,
and complete physical-device and store-review testing. See
`docs/iskcon-round-rock/MOBILE_APP_FOUNDATION.md` and
`docs/iskcon-round-rock/PHASE_14_MEMBER_APP.md`.

The dependency audit still reports upstream Expo build-chain advisories. Do not
apply the suggested breaking SDK downgrade; adopt Expo's compatible upstream
resolution before a production store build.
