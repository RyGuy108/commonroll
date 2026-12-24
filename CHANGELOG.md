# Changelog

## Unreleased

- Dropdowns look the same in every browser, with the arrow clear of the edge
  and a single focus ring.
- The email page shows only the list that goes with the audience you pick.
- The pledges page no longer scrolls sideways on a phone.

## 0.1.0

The first release. Commonroll is a people, groups, events and giving system
that a nonprofit runs for itself.

### What's in it

- **Setup for any nonprofit.** A setup page asks for the organization's name,
  type, country, currency, time zone and first admin account. Eleven types
  (temple, church, food bank, school, arts group, club and others) each start
  with their own words, lists and funds, and all of them can be changed later
  in Settings. An admin checklist shows what is still left to set up.
- **People and households**, with extra fields, admin-managed lists and
  recorded consent for email, text and photos.
- **Groups and events**, with check-in.
- **Giving**: gifts, pledges, deposits that lock when closed, funds and
  year-end statements.
- **Country rules**: United States statements, Canada's numbered official
  donation receipts, and UK Gift Aid declarations and claims. Dates, paper
  size and address labels follow the country.
- **Online giving** through Stripe Checkout on a public `/give/` page.
- **Email** to people who have agreed to it.
- **Reports and exports** to CSV.
- **Sections you can switch off**: check-in, gifts, pledges, online giving
  and email.
- **Roles**: an account opens nothing until it is given a role. Viewer is
  read-only.
- **Your own look**: logo, colour and time zone for each organization.
- **JSON API** at `/api/v1/` with tokens an admin creates and revokes.
- **Modules**: optional parts that register themselves. Memberships (levels,
  terms and dues) is included and starts switched off.
- **Phones**: a bottom bar with a More menu that reaches every page.
- **Running it**: Docker image and compose file, backups, an audit log of
  every change, sign-in codes, and rate limits on sign-in, setup, giving and
  the API.

### Not in this release

- Translations. The app is in English only.
- A hosted demo.

### Known limits

- Online giving is tested against a simulated Stripe. Make one test payment
  with your own Stripe test keys before you take real gifts.
- The Canadian receipts and UK Gift Aid schedule follow the published rules
  but have not been reviewed by a treasurer in either country. Have yours
  check them before you rely on them.
- Rate limits are counted in each server process, so with several processes
  the real limit is higher than the number in the settings.
- Pages are fetched ahead of a click only in Chrome and Edge.

### Upgrading from the earlier temple-only version

Back up the database first. The Django project package was renamed, so
change `templecrm.wsgi` to `config.wsgi` and `templecrm.settings` to
`config.settings` wherever your server names them, then run
`python manage.py migrate`. Your people, gifts, words and logo are kept.
