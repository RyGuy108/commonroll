# ISKCON Round Rock public intake

This dependency-free PHP service is the public boundary between website signup
forms and the private ChurchCRM workflow. It is intentionally separate from
ChurchCRM authentication and storage.

## Routes

| Method | Route | Purpose |
| --- | --- | --- |
| `GET` | `/` or `/join` | Responsive signup form; `?embed=wix` enables the allowlisted website presentation |
| `GET` | `/api/v1/health` | Non-sensitive health response |
| `POST` | `/api/v1/submissions` | Website intake JSON or HTML form submission |
| `POST` | `/admin/sso` | One-time nominated-staff sign-on from ChurchCRM |
| `GET` | `/admin/review` | Private submission review dashboard |
| `POST` | `/admin/review/decision` | Append an approve or hold decision |
| `GET` | `/admin/review/export.csv` | Download approved submissions only |
| `POST` | `/admin/review/import` | Send one approved contact to ChurchCRM for duplicate preview |
| `POST` | `/admin/review/import-result` | Verify and record a one-time ChurchCRM import receipt |

## Environment variables

| Variable | Required in production | Purpose |
| --- | --- | --- |
| `ISKCON_INTAKE_ENV` | Yes | Set to `production` to enforce production checks |
| `ISKCON_INTAKE_HASH_KEY` or `ISKCON_INTAKE_HASH_KEY_FILE` | Yes | Secret or mounted secret-file path used for contact fingerprints and rate-limit identifiers |
| `ISKCON_INTAKE_ALLOWED_ORIGINS` | Yes | Comma-separated browser origin allowlist |
| `ISKCON_INTAKE_EMBED_ORIGINS` | Yes | Subset of approved origins permitted to frame an explicit `?embed=wix` page |
| `ISKCON_INTAKE_PUBLIC_ORIGIN` | Yes | Canonical HTTPS origin of the hosted form, used for same-origin submissions without trusting the request Host header |
| `ISKCON_INTAKE_STORAGE_PATH` | Recommended | Private JSONL queue path outside the web root |
| `ISKCON_INTAKE_RATE_LIMIT_PATH` | Recommended | Private rate-limit state path outside the web root |
| `ISKCON_REVIEW_SSO_KEY` or `ISKCON_REVIEW_SSO_KEY_FILE` | Yes | Shared random key or mounted secret-file path for short-lived ChurchCRM assertions |
| `ISKCON_REVIEW_DECISIONS_PATH` | Recommended | Private append-only review decision log |
| `ISKCON_REVIEW_NONCE_PATH` | Recommended | Private replay-protection state |
| `ISKCON_REVIEW_CRM_URL` | Yes | Trusted ChurchCRM launch URL shown on access messages |
| `ISKCON_REVIEW_CRM_IMPORT_URL` | Yes | Trusted ChurchCRM approved-contact preview URL |
| `ISKCON_IMPORT_RECEIPTS_PATH` | Recommended | Private append-only ChurchCRM link log |

Production refuses to start intake requests when the hash key or review key is
shorter than 32 characters. If a `_FILE` variable is used, do not also set its
direct variable. Do not commit keys or private data files.

## Local commands

```bash
ddev restart
ddev exec php test/iskcon/public-intake-test.php
ddev exec curl -fsS http://127.0.0.1:8081/api/v1/health
```

See `docs/iskcon-round-rock/PHASE_3.md` for the intake boundary and
`docs/iskcon-round-rock/PHASE_4.md` for the nomination-gated review workflow.
See `docs/iskcon-round-rock/PHASE_5.md` for the safe ChurchCRM import flow.
See `docs/iskcon-round-rock/PHASE_10_WIX_INTEGRATION.md` for the Wix embed,
source tracking, content review, and live-site approval gate.
