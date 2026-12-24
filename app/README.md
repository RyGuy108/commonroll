# Commonroll

People, groups, events and giving for any nonprofit. Each organization runs
its own copy and chooses its type, words, lists and sections at setup.

Built with Django and PostgreSQL. Pages are plain HTML from the server with a
few lines of JavaScript for check-in and quick edits, so there is nothing to
compile and the whole app is a few hundred kilobytes.

## What's in it

| Area | Screens |
| --- | --- |
| People and families | search by name, email or phone; person and family pages; add a whole family in one form; quick contact edit; Email OK / Text OK / Photo OK; notes; extra fields |
| Groups | teams, classes, committees or your own kinds, with roles |
| Events | event list and calendar, check-in without page reloads, walk-in quick add, attendance |
| Donations | funds, deposits, online giving through Stripe, fast payment entry split across funds, closed deposits locked, pledges, year-end statements (PDF) worded for your country; in Canada, numbered official donation receipts; in the UK, Gift Aid declarations and claim schedules |
| Email | to a group, a status or everyone; only people marked Email OK with an address, one copy each; preview shows who is skipped and why; sent history |
| Reports | printable directory, people / families / group roster CSVs, birthdays, anniversaries, attendance, consent summary; giving reports are under Donations |
| Memberships (optional) | levels with dues and term length, start and renew from a person's page, who is current, owes dues, ends soon or lapsed, CSV |
| Admin | a checklist of what is still to set up, API tokens, staff accounts and roles (including a read-only Viewer) (temporary passwords, two-factor reset), settings (name, logo, colour, country, time zone, type of organization, the words used on screens and which sections are in use), lists (statuses, kinds of group, household roles), extra fields, CSV contact import with review, audit log, latest backups |

Staff roles: **Admin**, **CRM coordinator**, **Event coordinator**, **Finance
coordinator** (see `accounts/roles.py`). Every account needs two-factor sign-in
with an authenticator app.

## Run it on a laptop

```bash
cd app
python3 -m venv .venv && . .venv/bin/activate
pip install -r requirements.txt
export CRM_DEBUG=1 CRM_REQUIRE_2FA=0
python manage.py migrate
python manage.py runserver
# after setup, optionally: python manage.py seed_demo   (made-up demo data)
# or skip setup: python manage.py demo_install --type arts   (a sample organization, ready to sign in)
```

Open http://localhost:8000. The first visit opens setup: your organization's
name, type and country, currency, fiscal year, the sections you'll use
(check-in, gifts, pledges, email), starter funds and the first admin account.
The type fills in the words and lists (Admin > Settings and Admin > Lists),
and all of them can be changed later. `seed_demo` follows the type you picked,
so run it after setup.

## Tests

```bash
CRM_TESTING=1 python manage.py test
```

CI runs them on PostgreSQL and SQLite (`.github/workflows/tests.yml`). To contribute, see `CONTRIBUTING.md` at the top of the repository.

## Run it on a server

[`docs/DEPLOY.md`](docs/DEPLOY.md) walks through it. In short:

On any small Linux server with Docker:

```bash
cd app
cat > .env <<'ENV'
CRM_SECRET_KEY=<a long random string>
DB_PASSWORD=<another long random string>
CRM_ALLOWED_HOSTS=crm.example.org
CRM_CSRF_ORIGINS=https://crm.example.org
CRM_BEHIND_PROXY=1
CRM_EMAIL_HOST=smtp.example.org
CRM_EMAIL_USER=...
CRM_EMAIL_PASSWORD=...
CRM_EMAIL_FROM=Your organization <crm@example.org>
ENV
docker compose up -d
```

Then open the site and finish setup. The setup page asks for a setup code so
nobody else can claim the first admin account before you do. The server
writes the code to its log when the page opens (`docker compose logs web`);
to choose your own, set `CRM_SETUP_CODE` in `.env`. Setup closes for good once
any staff account exists.

Put HTTPS in front of it (Caddy or the host's proxy). `CRM_BEHIND_PROXY=1` lets sign-in limits
tell visitors apart behind that proxy. The same image runs on
Railway or Render with `CRM_DATABASE_URL` pointing at their Postgres.

Settings come from the environment: see `config/settings.py`.

## Speed and limits

`python manage.py bench` opens every page on the data in your database and
lists the slowest with their query counts. Pages and exports are sent
compressed. Sign-in, two-factor codes, password resets, the setup page, the
giving page and the API are limited per address; set `CRM_RATE_LIMITS=0` if a
proxy in front already does that. `WEB_WORKERS` (3) and `WEB_THREADS` (2) set
how many requests the container handles at once.

## API and modules

Admin > API tokens makes keys for other programs to read and add records at
`/api/v1/`. Memberships and dues is the first optional module: tick it under
Sections in use. Both are described in [`docs/MODULES.md`](docs/MODULES.md),
with how to write a module of your own.

## Online giving

With a Stripe account, people can give by card on a public page at `/give/`.
Set two more variables and restart:

```
CRM_STRIPE_SECRET_KEY=<a Stripe API key>
CRM_STRIPE_WEBHOOK_SECRET=<the signing secret of your webhook endpoint>
```

Donations > Online giving shows the webhook address to register in Stripe and
whether both are set. Each paid gift lands in the open online deposit by
itself; close that deposit when Stripe pays out. Card details stay with
Stripe. Turn the page off in Admin > Settings (Sections in use).

## Backups

`python manage.py backup` writes a dated, compressed copy of every record and
staff account to `backups/crm-YYYYmmdd-HHMM.json.gz` (or the folder in
`CRM_BACKUP_DIR`, or `--dir`). `python manage.py restore <file>` loads one into
an empty, migrated database; it stops if people are already on file unless you
add `--force`. The Admin page lists the latest files.

The files hold everyone's contact details, so keep them private and off GitHub
(`backups/` is ignored). In Docker, point `CRM_BACKUP_DIR` at a mounted folder so
they outlive the container. For the server, a nightly `pg_dump` of the `crm`
database is the main backup.
