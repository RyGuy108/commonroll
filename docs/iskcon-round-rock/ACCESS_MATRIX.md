# Staff access and nomination policy

No production account is created until a person is nominated and the access is
approved. Names, personal email addresses, and temporary passwords belong in a
private operational record, not this repository.

## Native ChurchCRM boundary

ChurchCRM offers three access modes: administrator, self-service only, and
custom staff permissions. Custom staff users can view all congregation members;
the native permission flags do not restrict them to one group. Group leaders who
must not see the full directory should not receive a custom staff account. Use
self-service only, or wait for a separate limited portal.

## Proposed profiles

| Profile | People | Groups | Events | Finance | Delete | Notes | Admin | Nomination required |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| System administrator | Full | Full | Full | Full | Yes | Yes | Yes | Primary and backup nominees |
| CRM coordinator | Add/edit and full-directory view | Manage | Manage | No | No | Yes | No | Yes |
| Finance coordinator | Full-directory view | No | No | Manage | No | No | No | Yes; finance approval required |
| Event coordinator | Add/edit and full-directory view | Manage | Manage | No | No | No | No | Yes |
| Member self-service | Own family only | No | No | No | No | No | No | Optional later phase |

## Application-specific nominations

These roles are enforced separately from the native ChurchCRM flags above.
Administrator status never grants them automatically.

| Role | Access | Sensitive action | Separation rule |
| --- | --- | --- | --- |
| Website-signup reviewer | Private website submission queue | Approve/hold and, with Add Records, import one contact | Separate nomination list |
| Communication coordinator | Consent-aware audience preview and own campaign drafts | Export own campaign only after approval and a fresh consent match | Cannot approve own campaign |
| Communication approver | Submitted message, audience metadata, and audit status | Approve or reject immutable campaign | Must be a different user from creator |

The machine-readable mapping is in `config/iskcon/access-profiles.json`.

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
