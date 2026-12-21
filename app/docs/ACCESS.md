# Staff access and nomination policy

No production account is created until a person is nominated and the access is
approved. Names, personal email addresses and temporary passwords belong in a
private record, not this repository. Members of the temple do not get staff
accounts.

## Roles

| Role | People and families | Notes | Groups and events | Check-in | Email | Donations | Delete | Admin |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Admin | Add, edit | Yes | Manage | Yes | Yes | Manage, reopen deposits | Yes | Yes |
| CRM coordinator | Add, edit | Yes | Manage | Yes | Yes | No | No | No |
| Event coordinator | Add, edit | No | Manage | Yes | Yes | No | No | No |
| Finance coordinator | View | No | View | No | No | Manage | No | No |

Every staff account can see the directory. Donations, giving history and
statements are only visible to Admin and Finance coordinator. The rules are in
`accounts/roles.py`; a person can hold more than one role.

## Nomination workflow

1. A temple leader nominates the person and the role.
2. A second leader approves Admin or Finance coordinator access.
3. The admin confirms the nominee understands that staff can see the whole directory.
4. The admin creates the account under Admin > Staff accounts with a temporary password.
5. The nominee changes the password at first sign-in (the app requires it).
6. The nominee turns on two-factor sign-in at first sign-in (the app requires it).
7. Access is reviewed every quarter and removed as soon as someone's role changes.

Use [ACCESS_NOMINATION_TEMPLATE.csv](ACCESS_NOMINATION_TEMPLATE.csv) as the
column guide, and keep the filled-in copy outside this repository.
