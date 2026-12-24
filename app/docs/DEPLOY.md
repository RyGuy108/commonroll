# Running it for your organization

You need a server that runs containers, a PostgreSQL database and HTTPS in
front. Budget half an hour.

## One small server with Docker

1. Point a name such as `crm.example.org` at the server.
2. Copy `docker-compose.yml` to the server and put a `.env` beside it:

   ```
   CRM_SECRET_KEY=<a long random string>
   DB_PASSWORD=<another long random string>
   CRM_ALLOWED_HOSTS=crm.example.org
   CRM_CSRF_ORIGINS=https://crm.example.org
   CRM_BEHIND_PROXY=1
   CRM_EMAIL_HOST=smtp.example.org
   CRM_EMAIL_USER=...
   CRM_EMAIL_PASSWORD=...
   CRM_EMAIL_FROM=Your organization <crm@example.org>
   ```

   `CRM_BEHIND_PROXY=1` tells the app that HTTPS is handled in front of it
   (step 4). Without it, sign-in limits count every visitor as one address.
   Make the random strings with `openssl rand -hex 32`: other characters in
   `DB_PASSWORD` can break the database address.

3. `docker compose up -d`. The app listens on port 8000 and migrates its
   database each time it starts.
4. Put HTTPS in front. With [Caddy](https://caddyserver.com) installed on the
   same server, this `Caddyfile` is all of it:

   ```
   crm.example.org {
       reverse_proxy localhost:8000
   }
   ```

5. Open `https://crm.example.org`. The setup page asks for a setup code:
   `docker compose logs web` shows it. Fill in your organization and your
   admin account, then set up two-factor sign-in when asked.

To use the published image instead of building, replace `build: .` in
`docker-compose.yml` with `image: ghcr.io/<owner>/<repository>:latest`.

## A platform that runs containers

On any host that builds or pulls a container and offers PostgreSQL, deploy
`app/` (or the published image) and set:

| Variable | Value |
| --- | --- |
| `CRM_SECRET_KEY` | a long random string |
| `CRM_DATABASE_URL` | `postgres://user:password@host:5432/name` from the host's Postgres |
| `CRM_ALLOWED_HOSTS` | your site's name, without `https://` |
| `CRM_CSRF_ORIGINS` | your site's address, with `https://` |
| `CRM_EMAIL_*` | your mail provider's SMTP details (see `config/settings.py`) |

The image sets `CRM_BEHIND_PROXY=1`, listens on `$PORT` (8000 if unset) and
answers `/healthz` for health checks. Mount a volume at `/data` if you want
backup files and uploads kept between deploys.

## Afterwards

- **Backups**: a nightly `pg_dump` of the database is the main one;
  `python manage.py backup` writes a portable copy (see the README).
- **Updates**: pull the new image or code and restart. Migrations run on start.
- **Trying it first**: on a laptop, `python manage.py demo_install --type arts`
  makes a sample organization with made-up data and prints a sign-in.
- **Optional**: online giving through Stripe and the API are described in the
  README and `docs/MODULES.md`.
