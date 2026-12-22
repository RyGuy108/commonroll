# Contributing

Thanks for helping. This is a CRM that small nonprofits run for themselves,
so the bar for a change is that a volunteer treasurer or office manager can
use it without training.

## Getting set up

```bash
cd app
python3 -m venv .venv && . .venv/bin/activate
pip install -r requirements.txt
export CRM_DEBUG=1 CRM_REQUIRE_2FA=0
python manage.py migrate
python manage.py demo_install --type arts     # a sample organization with made-up data
python manage.py runserver
```

Run the tests before you push: `CRM_TESTING=1 python manage.py test`. CI runs
them on PostgreSQL and SQLite, and checks that no migration is missing.

## What a good change looks like

- **It works for every kind of organization.** No organization's name, words
  or logo in code. Words that differ come from Settings (`{{ terms.gifts }}`),
  lists from Admin > Lists, country differences from `core/countries.py`.
- **It comes with tests.** `core/test_samples.py` opens every page for three
  sample organizations; a new page that needs an object in its URL goes in
  `page_objects()` in `core/testing.py`.
- **It respects the records.** Models that hold an organization's data set
  `audited = True`. Closed deposits and issued receipts are never edited.
  Only people marked Email OK get email.
- **It stays small.** Pages are plain HTML from the server with one
  stylesheet and one script. There is no front-end build.
- **Optional features are modules** that an organization switches on. See
  `app/docs/MODULES.md`.

`AGENTS.md` has the same rules in the short form the maintainers work from.

## Pull requests

Keep them a size someone can review in one sitting, with a short description
of what changed for the person using the screen and how you checked it.
Report bugs and ideas with the issue forms. For anything that could expose
people's data, see `SECURITY.md` instead of opening an issue.
