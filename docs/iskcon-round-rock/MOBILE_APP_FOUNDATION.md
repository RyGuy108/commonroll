# Member mobile app foundation

The member app begins as a separate Expo/React Native client under
`apps/member-mobile`. It can target iOS, Android, and a web preview from one
TypeScript project. The staff CRM remains a protected browser application.

## Implemented in the foundation

- [x] Created an Expo SDK 57 project with iOS and Android application IDs.
- [x] Added branded Home, Programs, Vidya, Seva, and Account tabs.
- [x] Connected read-only screens to the existing PII-free
  `/api/v1/site-feed` contract.
- [x] Validated the feed schema before rendering remote content.
- [x] Added pull-to-refresh and an explicitly labelled preview-data fallback.
- [x] Linked live program, seva, and campaign records to the existing public
  registration forms without collecting payment credentials in the app.
- [x] Kept the member account button disabled until dedicated mobile identity
  is approved and configured.
- [x] Added internal-preview and production EAS build profiles.
- [x] Added separate Gopal Vidya, Govinda Vidya, and Gauranga Vidya discovery
  with an explicit lock around future private class updates.
- [x] Added an account preview explaining the mutual-consent and staff-review
  household workflow.

## Security boundary

The app may read only public, published Temple Operations records before
sign-in. It must never reuse a nominated staff ChurchCRM browser session, embed
the administrative CRM, accept a CRM person ID from the device, or place a
staff API key in the application bundle.

Authenticated member features require a dedicated authorization-code flow with
PKCE, short-lived access tokens, revocation, secure device storage, server-side
role checks, rate limits, audit events, and narrowly scoped member endpoints.
The app should receive only records belonging to the signed-in member.

## Address plan

```text
https://www.roundrockiskcon.com       renovated public Wix website
https://community.roundrockiskcon.com public programs and forms
https://portal.roundrockiskcon.com    member identity and portal services
https://crm.roundrockiskcon.com       nominated staff ChurchCRM
```

These addresses are examples until hosting and DNS are approved. The app uses
environment variables so development, staging, and production addresses are
not hard-coded into the release process.

## Next mobile increment

1. Approve the app name, icon, privacy wording, and initial member eligibility.
2. Select the production host and identity provider.
3. Add the dedicated member sign-in and account-deletion flow.
4. Expose the existing narrow member endpoints to the app for personal
   registrations, seva, household requests, Vidya updates, preferences, and
   contribution history.
5. Test on physical iPhone and Android devices with fictional accounts.
6. Create internal TestFlight and Android testing builds before store review.

Push notifications, in-app payments, directory browsing, messaging, and staff
administration are deliberately outside this first foundation.

## Dependency audit note

The August 20, 2026 production dependency audit reports upstream advisories in
Expo's Metro image-inspection/build chain and UUID configuration tooling. The
available automated audit action would make a breaking downgrade from Expo SDK
57 to SDK 53, so it must not be applied. The current app does not accept or
process user-supplied images; nevertheless, rerun the audit and adopt Expo's
compatible upstream resolution before a production store build.
