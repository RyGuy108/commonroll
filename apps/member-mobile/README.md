# ISKCON Round Rock member app

This Expo app is the member-facing mobile surface for ISKCON of Round Rock. It
is intentionally separate from the nominated staff ChurchCRM interface.

The first foundation includes:

- branded Home, Programs, Vidya, Seva, and Account tabs;
- read-only consumption of the PII-free Temple Operations site feed;
- links to the existing secure registration, seva, pledge, and website flows;
- a visibly labelled preview-data fallback when the local or production feed
  is unavailable; and
- iOS, Android, and web project configuration for future EAS builds.

It does not yet authenticate members, expose private CRM records, store payment
credentials, or send push notifications.

The Vidya tab previews Gopal Vidya, Govinda Vidya, and Gauranga Vidya. Private
teacher announcements, assignments, schedule changes, and household actions are
shown as locked previews until the dedicated production member sign-in is built.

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

## Verification

```bash
npm run typecheck
npm run lint
npm run export:web
```

## Release boundary

Before distributing a build, replace the starter icon assets with approved
temple artwork, configure the production HTTPS URLs, establish mobile member
identity and account deletion, approve privacy wording, and configure the Expo
project/store credentials. See
`docs/iskcon-round-rock/MOBILE_APP_FOUNDATION.md` in the repository root.
