# Working on the temple CRM

- The app is in `app/` (Django 5.2, PostgreSQL in production, SQLite on a laptop). Read `app/README.md` first.
- Roles and what each may do: `app/accounts/roles.py`. Gate views with `@require("<capability>")`, templates with `{% if can.<capability> %}`.
- Every model with `audited = True` is logged automatically (`app/core/audit.py`).
- Closed deposits are locked in `app/finance/models.py`; don't work around it.
- Pages are server-rendered. One stylesheet (`app/static/crm/app.css`) and one small script (`app/static/crm/app.js`); no build step, no front-end framework.
- Wording is for a Hindu temple: never "church", "pastor", "ministry", "Sunday school".
- Only people with Email OK get email. Text OK and Photo OK are recorded consent too.
- Run tests from `app/`: `CRM_TESTING=1 python manage.py test`. CI runs them on PostgreSQL and SQLite.
- Keep PRs normal-sized with short descriptions.
