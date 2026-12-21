# Working on the temple CRM

- The app is in `app/` (Django 5.2, PostgreSQL in production, SQLite on a laptop). Read `app/README.md` first.
- Roles and what each may do: `app/accounts/roles.py`. Gate views with `@require("<capability>")`, templates with `{% if can.<capability> %}`.
- Every model with `audited = True` is logged automatically (`app/core/audit.py`).
- Closed deposits are locked in `app/finance/models.py`; don't work around it.
- Pages are server-rendered. One stylesheet (`app/static/crm/app.css`) and one small script (`app/static/crm/app.js`); no build step, no front-end framework.
- The CRM is for any kind of nonprofit. Words that differ between them (the organization itself, people, households, gifts, givers, the second name) come from Settings: `{{ terms.gifts }}` in templates, `TempleSettings.load().terms` in code. Don't hard-code them. Starting words for each type are in `app/core/presets.py`; the temple's are the defaults.
- Person statuses, kinds of group and household roles are admin-managed lists (`core.Choice`, helpers in `app/core/choices.py`). Records keep the item's key. Don't test for a particular key: use `choices.inactive_statuses()` and `choices.default_status()`.
- Only people with Email OK get email. Text OK and Photo OK are recorded consent too.
- Run tests from `app/`: `CRM_TESTING=1 python manage.py test`. CI runs them on PostgreSQL and SQLite.
- Keep PRs normal-sized with short descriptions.
