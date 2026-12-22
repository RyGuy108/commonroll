# Commonroll

Commonroll is a people, groups, events and giving system that a nonprofit runs for itself:
a temple, a church, a food bank, a school, an arts group or a club. Each
organization runs its own copy and owns its data.

## What it does

- **People and households** with search, notes, consent for email, text and
  photos, imports from a spreadsheet, and your own extra fields.
- **Groups** with roles and rosters, **events** with a fast check-in screen.
- **Giving**: funds, deposits, quick gift entry, pledges, giving reports and
  year-end statements worded for your country. Canada gets numbered official
  donation receipts and the United Kingdom gets Gift Aid declarations and
  claim schedules. Online giving through Stripe is optional.
- **Email** to a group or a status, only to people who agreed to it.
- **Your words and lists**: call people Members or Clients, gifts Donations
  or Contributions; edit statuses, kinds of group and household roles.
- **Sections you can switch off**, optional **modules** such as memberships
  and dues, and a JSON **API** for your website.
- **Your look and place**: logo, colour, country and time zone.
- **Staff accounts** with roles, including a read-only Viewer, two-factor sign-in and an audit log of every
  change.

## Try it in two minutes

```bash
cd app
python3 -m venv .venv && . .venv/bin/activate
pip install -r requirements.txt
export CRM_DEBUG=1 CRM_REQUIRE_2FA=0
python manage.py migrate
python manage.py demo_install --type arts     # or temple, church, social, school, club…
python manage.py runserver
```

`demo_install` makes a sample organization with made-up people and gifts and
prints a sign-in. Open <http://localhost:8000>.

## Where next

- [Run it for your organization](DEPLOY.md): one small server with Docker, or
  any platform that runs containers.
- [The API and writing a module](MODULES.md).
- The README in `app/` lists every setting and the day-to-day commands for
  backups and updates.
