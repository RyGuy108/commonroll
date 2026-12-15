# Staff accounts runbook

The CRM has two kinds of staff account: **admin** and **volunteer**. A
volunteer gets one of the coordinator profiles in
[ACCESS_MATRIX.md](ACCESS_MATRIX.md). Members never get a staff account; they
use the Member Portal.

Keep names, personal email addresses and temporary passwords in the private
operational record, never in this repository.

## Before you create an account

1. The person is nominated and approved as [ACCESS_MATRIX.md](ACCESS_MATRIX.md)
   describes. Admin and finance access need a second leader's approval.
2. The person has a person record in the CRM. Create it first if needed.
3. They understand that any staff account can see the whole directory.

## Create the account

1. Sign in as an admin and open the new-user page
   (`/admin/system/users/new`).
2. Pick the person record the account belongs to.
3. Set the access to match the profile in
   `config/iskcon/access-profiles.json`:

   | Profile | Access mode | Turn on |
   | --- | --- | --- |
   | System administrator | Admin | Everything |
   | CRM coordinator | Custom | Add, Edit, Notes, Manage Groups, Add Event |
   | Event coordinator | Custom | Add, Edit, Manage Groups, Add Event |
   | Finance coordinator | Custom | Finance only |

   Leave **Delete records** off for every volunteer.
4. Save, and give the person their temporary password through the private
   channel the temple uses, never by email together with the user name.
5. At first sign-in they change the password, then turn on two-factor
   sign-in from the user menu (**Manage Two-Factor Authentication**). The
   account counts as active only after that.

## What a volunteer sees

With the ISKCON staff UI plugin on:

- Volunteers open on the Today page and see the sections their access allows.
- They do not see ChurchCRM's own project links, release notices or update
  menu. Admins still see them.
- Admin pages, including contact import, send them to the access-denied page
  (the admin dashboard address takes them to their own home page). So do
  finance pages, unless they are a finance coordinator.

The Cypress spec `cypress/e2e/ui/plugins/iskcon-staff-ui.roles.spec.js`
checks these rules with made-up test accounts on every CI run.

## Change or remove access

- **Role change:** edit the user (`/admin/system/users/<person id>/edit`) the
  same day, and record the change in the private record.
- **Leaving:** delete the user account the same day. The person record stays.
- **Lost phone:** an admin can turn off two-factor sign-in on the user's page
  (**Disable 2FA**); the person turns it back on at their next sign-in.
- **Quarterly:** list every user on the users page (`/admin/system/users`) and compare it with the
  private record. Remove anyone who no longer needs access.
