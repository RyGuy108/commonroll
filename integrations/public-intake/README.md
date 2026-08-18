# ISKCON Round Rock public intake

This dependency-free PHP service is the public boundary between website signup
forms and the private ChurchCRM workflow. It is intentionally separate from
ChurchCRM authentication and storage.

## Routes

| Method | Route | Purpose |
| --- | --- | --- |
| `GET` | `/` or `/join` | Responsive signup form |
| `GET` | `/api/v1/health` | Non-sensitive health response |
| `POST` | `/api/v1/submissions` | Website intake JSON or HTML form submission |

## Environment variables

| Variable | Required in production | Purpose |
| --- | --- | --- |
| `ISKCON_INTAKE_ENV` | Yes | Set to `production` to enforce production checks |
| `ISKCON_INTAKE_HASH_KEY` | Yes | Secret used for contact fingerprints and rate-limit identifiers |
| `ISKCON_INTAKE_ALLOWED_ORIGINS` | Yes | Comma-separated browser origin allowlist |
| `ISKCON_INTAKE_STORAGE_PATH` | Recommended | Private JSONL queue path outside the web root |
| `ISKCON_INTAKE_RATE_LIMIT_PATH` | Recommended | Private rate-limit state path outside the web root |

Production refuses to start intake requests when the hash key is shorter than
32 characters. Do not commit the key or either private data file.

## Local commands

```bash
ddev restart
ddev exec php test/iskcon/public-intake-test.php
ddev exec curl -fsS http://127.0.0.1:8081/api/v1/health
```

See `docs/iskcon-round-rock/PHASE_3.md` for the coordinator workflow and
production gate.
