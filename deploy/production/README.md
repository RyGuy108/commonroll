# Production deployment foundation

This directory provides a provider-neutral production stack for a single Linux
server. It does not deploy anything by itself and contains no live credentials.

The stack runs five private containers:

- MariaDB, with no host or internet-facing port.
- ChurchCRM, reachable only at loopback port `8080` by default.
- Public intake and nominated-staff review, at loopback port `8081`.
- Communication campaign approval, at loopback port `8082`.
- Temple Operations public/member/staff service, at loopback port `8083`.

A host reverse proxy terminates trusted HTTPS and forwards the four names to
those loopback ports. `Caddyfile` is a reference; another maintained proxy is
acceptable if it preserves the original client address, verifies certificates,
and sends the same HTTPS forwarding headers.

## Server prerequisites

- A maintained Linux server with Docker Engine and Docker Compose v2.
- Four DNS names pointing to the server.
- Caddy or an equivalent HTTPS reverse proxy on the host.
- `age`, `age-keygen`, `curl`, `openssl`, and `sha256sum`.
- A dedicated restricted operating-system account for this deployment.

Do not copy the DDEV database, DDEV keys, `.local/` data, or demonstration
credentials to the server.

## One-time preparation

Use narrow paths owned by the deployment account. These examples may be changed
to fit the selected server:

```bash
./scripts/iskcon-production-prepare-directories.sh \
  /srv/iskcon-round-rock-crm/state \
  /srv/iskcon-round-rock-crm/backups

./scripts/iskcon-production-generate-secrets.sh \
  /etc/iskcon-round-rock-crm/secrets
```

Copy `.env.production.example` to a private path outside the repository, set its
mode to `0600`, replace all example names and nominee IDs, and insert the public
`age` recipient printed by the secret-generation command. Keep the secret
directory, state directory, backup directory, and environment file at mode
`0700`/`0600` as appropriate.

Validate before building or starting anything:

```bash
php scripts/iskcon-production-readiness.php \
  --env-file /etc/iskcon-round-rock-crm/.env.production

docker compose \
  --env-file /etc/iskcon-round-rock-crm/.env.production \
  -f deploy/production/compose.yaml config
```

The readiness check rejects demonstration domains, weak or repeated secrets,
insecure website or embed origins, embed origins outside the API allowlist,
single-person role lists, overlapping campaign roles, broad storage paths,
public file permissions, and unpinned `latest` images. It never prints secret
values.

## Build and staging start

```bash
docker compose \
  --env-file /etc/iskcon-round-rock-crm/.env.production \
  -f deploy/production/compose.yaml build

docker compose \
  --env-file /etc/iskcon-round-rock-crm/.env.production \
  -f deploy/production/compose.yaml up -d database crm intake campaigns operations

./scripts/iskcon-production-healthcheck.sh \
  /etc/iskcon-round-rock-crm/.env.production --local
```

The application containers use read-only root filesystems. Private uploads,
plugin installations, intake records, campaign events, Temple Operations audit
events, and logs live only in the prepared state directory. The CRM and
Operations containers mount the same private Operations directory so the native
CRM workspace and public service use one append-only source of truth. Shared
HMAC keys and database passwords are mounted as secret files.

## HTTPS and DNS

Copy `Caddyfile` to the host proxy configuration and supply `ACME_EMAIL`, the
four domain variables, and loopback port variables through the proxy service's
restricted environment. Open only ports 80 and 443 in the server firewall;
never open the database or loopback application ports.

After DNS and certificates are active, run the health check without `--local`.
It verifies certificate trust as well as all four application responses.

## Wix website integration

`ISKCON_INTAKE_EMBED_ORIGINS` and `ISKCON_OPERATIONS_EMBED_ORIGINS` must be
explicit HTTPS subsets of their related allowed-origin settings. A public page
is frameable only when its URL contains `?embed=wix`; private CRM, review,
member, staff, and campaign-approval pages remain non-embeddable.

Use `integrations/wix-site/README.md` for the Wix preview and editor checklist.
Do not connect the live site until the Phase 10 content, privacy, accessibility,
fictional-data, backup, restore, and nominee acceptance gates are approved.

## ChurchCRM and plugin setup

Complete the ChurchCRM first-run setup over the trusted CRM address. Immediately
replace the bootstrap password, create individual nominee accounts, enroll
two-factor authentication, and apply the approved access matrix.

The image does not silently preinstall custom plugins. For each plugin under
`integrations/churchcrm-plugins/`:

1. Run `php scripts/plugin-scan.php` against the plugin directory.
2. Package the version declared in `plugin.json`, calculate its SHA-256, and place it at an approved
   HTTPS download address.
3. Review its declared risk and permissions with the nominees.
4. Install by URL and checksum through ChurchCRM, then enable it deliberately.
5. Confirm the on-disk checksum and remove the package from the download host
   when the approved distribution procedure says to do so.

The mounted community-plugin directory retains approved installations across
container replacement and keeps the direct-execution deny file in place.

## Encrypted backups and restore rehearsals

Create an encrypted backup only after the readiness and health checks pass:

```bash
./scripts/iskcon-production-backup.sh \
  /etc/iskcon-round-rock-crm/.env.production
```

The script briefly pauses the four web containers, creates a transaction-safe
database dump and a private-state archive, checksums them, resumes service, and
encrypts the bundle to the configured `age` recipient. Plaintext work files are
private and removed on exit. Old backups are reported but never deleted
automatically.

Test a selected backup without touching production:

```bash
./scripts/iskcon-production-restore-rehearsal.sh \
  /etc/iskcon-round-rock-crm/.env.production \
  /srv/iskcon-round-rock-crm/backups/iskcon-round-rock-crm-TIMESTAMP.tar.gz.age
```

The rehearsal decrypts and verifies the bundle, imports the SQL only into the
Compose `restore-database` service backed by temporary memory, checks required
ChurchCRM tables, validates state-archive paths, and removes that isolated
container. It never writes into the production database or state directory.

Store a second encrypted copy outside this server. Run backups daily, test a
restore at least quarterly and before migrations/upgrades, and delete expired
archives only through the temple's approved retention procedure.

## Monitoring and operations

- Run `iskcon-production-healthcheck.sh` every five minutes from an external
  monitor and alert after two consecutive failures.
- Alert on sustained HTTP error rates above 1% for five minutes and p99 latency
  above two seconds.
- Keep proxy and ChurchCRM logs private; never log request bodies, secrets,
  exported contact lists, or raw website submissions.
- Review failed sign-ons, repeated replays, and access-removal events.
- Apply supported ChurchCRM, PHP, MariaDB, base-image, and host security updates
  first in staging, after a verified backup, with a rollback plan.
- Re-run readiness, local health, live health, a sanitized end-to-end workflow,
  and a restore rehearsal before production approval.

See `docs/iskcon-round-rock/PHASE_8.md` for the organizational gate and the work
that follows this technical phase.
