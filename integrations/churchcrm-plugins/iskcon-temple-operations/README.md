# ISKCON Temple Operations plugin

This upgrade-safe community plugin adds two native CRM workspaces:

- **My temple** for any eligible signed-in member account.
- **Temple Operations** for people explicitly nominated into one or more
  operational access groups.

The staff workspace renders programs, registrations, attendance, seva,
inquiries, campaigns, website publishing, and operational reports inside the
authenticated ChurchCRM shell. It shares the private append-only Operations
store with the public service. It does not write ChurchCRM financial tables or
process payments.

The contribution section bridges the two appropriate records instead of
duplicating accounting: public seva campaigns and pledge references remain in
Operations, while received payments, deposits, funds, statements, and finance
reports remain in ChurchCRM Finance.

Version 1.2 also exposes a versioned private member API for the iOS, Android,
and web member app. It accepts only short-lived RS256 bearer tokens with the
configured issuer, audience, `temple:member` scope, and staff-verified
`crm_person_id`. The API returns only that person's household, enrolled-class
updates, linked activity, reminder preferences, and request statuses. Staff
notes and another person's records never enter the response.

## Access groups

Configure comma-separated positive ChurchCRM person/user IDs:

- `ISKCON_OPERATIONS_ADMIN_USER_IDS`
- `ISKCON_OPERATIONS_PROGRAM_USER_IDS`
- `ISKCON_OPERATIONS_VOLUNTEER_USER_IDS`
- `ISKCON_OPERATIONS_CARE_USER_IDS`
- `ISKCON_OPERATIONS_FINANCE_USER_IDS`
- `ISKCON_OPERATIONS_PUBLISHER_USER_IDS`

An operations administrator receives every operational role. These nominations
are deliberately separate from ChurchCRM's built-in administrator flag.

Also configure a unique 32-byte-or-longer `ISKCON_OPERATIONS_SSO_KEY` (or the
`_FILE` form), safe `ISKCON_OPERATIONS_STAFF_URL` and
`ISKCON_OPERATIONS_MEMBER_URL` addresses, and a shared private
`ISKCON_OPERATIONS_STORAGE_PATH`. Production accepts HTTPS addresses only. The
CRM and public Operations containers mount the same private Operations state
directory; append-only writes use an exclusive lock.

Mobile access remains disabled until all of the following are configured:

- `ISKCON_MEMBER_API_ISSUER`
- `ISKCON_MEMBER_API_AUDIENCE`
- `ISKCON_MEMBER_API_PUBLIC_KEY_FILE`
- optional pinned `ISKCON_MEMBER_API_KEY_ID`
- exact browser origins in `ISKCON_MEMBER_API_ALLOWED_ORIGINS`

The public key must be an RSA key of at least 2,048 bits. Production issuer and
browser origins must use HTTPS. Native clients normally omit the browser Origin
header, but still require the same signed access token.

The plugin's CSS applies the public Operations maroon, saffron, cream, paper,
typography, cards, forms, tables, and navigation styling across authenticated
ChurchCRM pages. Its JavaScript changes exact interface labels such as **Sunday
School** to **Bhakti Vidya**, **Pastoral Care** to **Devotee Care**, and
**Finance** to **Seva Contributions**, and adds a prominent Temple Operations
shortcut. It does not rewrite person-entered content or change core locale
files, so ChurchCRM upgrades remain manageable.
