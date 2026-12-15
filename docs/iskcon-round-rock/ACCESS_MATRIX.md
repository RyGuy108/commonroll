# Staff access and nomination policy

No production account is created until a person is nominated and the access is
approved. Names, personal email addresses, and temporary passwords belong in a
private operational record, not this repository.

## Native ChurchCRM boundary

ChurchCRM 7.8 offers two staff access modes: administrator and custom staff
permissions. Custom staff users can view all congregation members; the native
permission flags do not restrict them to one group. Group leaders who must not
see the full directory should not receive a custom staff account.

Members do not get staff accounts. Since ChurchCRM 7.8.3 they sign in to the
separate Member Portal (`/portal/login`) with a code or link sent to their email
address, and see only their own family. The older "self-service only" account
mode was removed in 7.8.5.

## Proposed profiles

| Profile | People | Groups | Events | Finance | Delete | Notes | Admin | Nomination required |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| System administrator | Full | Full | Full | Full | Yes | Yes | Yes | Primary and backup nominees |
| CRM coordinator | Add/edit and full-directory view | Manage | Manage | No | No | Yes | No | Yes |
| Finance coordinator | Full-directory view | No | No | Manage | No | No | No | Yes; finance approval required |
| Event coordinator | Add/edit and full-directory view | Manage | Manage | No | No | No | No | Yes |
| Member Portal (not a staff account) | Own family only | No | No | No | No | No | No | Optional later phase |

The machine-readable mapping is in `config/iskcon/access-profiles.json`.

The temple uses two kinds of staff account: **admin** (the System
administrator profile) and **volunteer** (any coordinator profile). With the
ISKCON staff UI plugin on, volunteers do not see ChurchCRM's project links or
release notices, and admin pages, contact import included, are closed to them.
Creating, changing and removing accounts is in [ACCOUNTS.md](ACCOUNTS.md).

## Nomination workflow

1. A temple leader nominates the person and requested profile.
2. A second authorized leader approves system-administrator or finance access.
3. The CRM administrator confirms that the nominee understands the directory
   visibility described above.
4. The nominee receives an individual account linked to their person record.
5. The initial password must be changed at first login.
6. Two-factor authentication is enrolled before production access is considered
   active.
7. Access is reviewed quarterly and removed immediately after a role change.

Use [ACCESS_NOMINATION_TEMPLATE.csv](ACCESS_NOMINATION_TEMPLATE.csv) as the
column guide, but store the completed copy under `.local/` or another approved
private system.
