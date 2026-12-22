# Working on the CRM

- The app is in `app/` (Django 5.2, PostgreSQL in production, SQLite on a laptop). Read `app/README.md` first.
- Roles and what each may do: `app/accounts/roles.py`. Gate views with `@require("<capability>")`, templates with `{% if can.<capability> %}`.
- Every model with `audited = True` is logged automatically (`app/core/audit.py`).
- Closed deposits are locked in `app/finance/models.py`; don't work around it.
- Pages are server-rendered. One stylesheet (`app/static/crm/app.css`) and one small script (`app/static/crm/app.js`); no build step, no front-end framework.
- The CRM is for any kind of nonprofit. Words that differ between them (the organization itself, people, households, gifts, givers, the second name) come from Settings: `{{ terms.gifts }}` in templates, `OrgSettings.load().terms` in code. Don't hard-code them. Starting words, lists and funds for each type are in `app/core/presets.py`. The temple that started the project is one install with its own settings, so don't put its name, logo or words in code.
- Person statuses, kinds of group and household roles are admin-managed lists (`core.Choice`, helpers in `app/core/choices.py`). Records keep the item's key. Don't test for a particular key: use `choices.inactive_statuses()` and `choices.default_status()`.
- Check-in, gifts, pledges and email are sections an install can turn off (`app/core/sections.py`). A section that is off hides its menu items, answers 404, and switches off its capability, so gate new pages with `can.<capability>` or `sections.<key>` and register new sections there.
- `core/test_samples.py` sets up three sample organizations and opens every page; add new pages that need an object in their URL to `page_objects()` in `app/core/testing.py`.
- Dates, address labels, paper size and statement wording follow the country in Settings (`app/core/countries.py`). Write dates in templates US-style (`|date:"M j, Y"`); the `date` filter reorders them. In code use `core.countries.day()`. Canada's numbered receipts are in `app/finance/receipts.py` and the UK's Gift Aid in `app/finance/giftaid.py`; a receipt is never edited or deleted.
- Online giving (`app/finance/online.py`) is the only part open to the public: `/give/` and the Stripe webhook. Keys come from the environment, never the database. The webhook must stay signature-checked and safe to receive twice.
- Optional parts are modules that register themselves (`app/core/modules.py`, `app/docs/MODULES.md`); `memberships/` is the example. A module's section starts off (`default_on=False`). The JSON API is in `app/api/`: tokens are stored hashed, input goes through ModelForms, and nothing is deleted through it.
- Only people with Email OK get email. Text OK and Photo OK are recorded consent too.
- Run tests from `app/`: `CRM_TESTING=1 python manage.py test`. CI runs them on PostgreSQL and SQLite.
- Keep PRs normal-sized with short descriptions.
