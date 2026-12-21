# ISKCON of Round Rock CRM

The temple's own people, groups, events and donations system. It replaces the
ChurchCRM fork that used to live in this repository.

Built with Django and PostgreSQL. Pages are plain HTML from the server with a
few lines of JavaScript for check-in and quick edits, so there is nothing to
compile and the whole app is a few hundred kilobytes.

## What's in it

| Area | Screens |
| --- | --- |
| People and families | search by name, email or phone; person and family pages; add a whole family in one form; quick contact edit; Email OK / Text OK / Photo OK; notes; extra fields |
| Groups | seva teams, classes, committees, with roles |
| Events | event list and calendar, check-in without page reloads, walk-in quick add, attendance |
| Donations | funds, deposits, fast payment entry split across funds, closed deposits locked, pledges, year-end statements (PDF) |
| Email | to a group or a filtered list, only people marked Email OK |
| Reports | directory and CSV exports, birthdays, attendance, giving by fund and date |
| Admin | staff accounts and roles, temple settings, extra fields, CSV import with review, audit log |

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
python manage.py createsuperuser
python manage.py seed_demo        # optional: made-up demo data
python manage.py runserver
```

Open http://localhost:8000.

## Tests

```bash
CRM_TESTING=1 python manage.py test
```

CI runs them on PostgreSQL and SQLite (`.github/workflows/temple-crm.yml`).

## Run it for the temple

On any small Linux server with Docker:

```bash
cd app
cat > .env <<'ENV'
CRM_SECRET_KEY=<a long random string>
DB_PASSWORD=<another long random string>
CRM_ALLOWED_HOSTS=crm.example.org
CRM_CSRF_ORIGINS=https://crm.example.org
CRM_EMAIL_HOST=smtp.example.org
CRM_EMAIL_USER=...
CRM_EMAIL_PASSWORD=...
CRM_EMAIL_FROM=ISKCON of Round Rock <crm@example.org>
ENV
docker compose up -d
docker compose exec web python manage.py createsuperuser
```

Put HTTPS in front of it (Caddy or the host's proxy). The same image runs on
Railway or Render with `CRM_DATABASE_URL` pointing at their Postgres.

Settings come from the environment: see `templecrm/settings.py`.

## Backups

`python manage.py backup` writes a dated, compressed copy of every record to
`backups/`; `python manage.py restore <file>` loads one into an empty database.
For the server, a nightly `pg_dump` of the `crm` database is the main backup.
