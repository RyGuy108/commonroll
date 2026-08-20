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

The plugin's CSS applies the public Operations maroon, saffron, cream, paper,
typography, cards, forms, tables, and navigation styling across authenticated
ChurchCRM pages. Its JavaScript changes exact interface labels such as **Sunday
School** to **Bhakti Vidya**, **Pastoral Care** to **Devotee Care**, and
**Finance** to **Seva Contributions**, and adds a prominent Temple Operations
shortcut. It does not rewrite person-entered content or change core locale
files, so ChurchCRM upgrades remain manageable.
