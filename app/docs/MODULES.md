# Modules and the API

## The API

Admin > API tokens makes a key for another program, such as your website's
sign-up form. A token can do what staff with its roles can do; with no role
it can only read people, households, groups and events. Only a fingerprint of
the key is stored, so copy it when it is shown.

```
curl -H "Authorization: Bearer crm_..." https://crm.example.org/api/v1/
curl -H "Authorization: Bearer crm_..." "https://crm.example.org/api/v1/people/?q=rao&per_page=20"
curl -H "Authorization: Bearer crm_..." -H "Content-Type: application/json" \
     -d '{"first_name": "Chloe", "last_name": "Kim", "email": "chloe@example.org", "email_ok": true}' \
     https://crm.example.org/api/v1/people/
```

`/api/v1/` lists the resources the token can use, with their filters and the
fields it may set. Lists are paged (`page`, `per_page` up to 200) and return
`count`, `page`, `pages` and `results`. Create with `POST` and change with
`PATCH` (only the fields you send change). Input goes through the same checks
as the screens, and mistakes come back as `{"error": ..., "fields": {...}}`.
Nothing is deleted through the API. Changes show in the audit log as
"API: <token name>". Resources of a section that is turned off answer 404.

Built in: `people` and `households` (read and write), `groups`, `events`,
`funds` and `gifts` (read only; funds and gifts need the Finance role).

## Writing a module

A module is a Django app that registers itself. `memberships/` is the one to
copy. In its `apps.py`:

```python
class VolunteerHoursConfig(AppConfig):
    name = "volunteer_hours"

    def ready(self):
        from accounts.roles import ADMIN, CRM
        from core import modules
        from core.sections import Section

        modules.register(
            modules.Module(
                key="volunteer_hours", label="Volunteer hours",
                urls="volunteer_hours.urls", prefix="volunteer-hours/",
                nav=[("Volunteer hours", "volunteer_hours:list", "volunteer_hours")],
                person_panels=["volunteer_hours/_person_panel.html"],
            ),
            section=Section("volunteer_hours", "Volunteer hours", "Log and report hours.",
                            urls=(("volunteer_hours", ""),), capability="volunteer_hours", default_on=False),
            capabilities={"volunteer_hours": {ADMIN, CRM}},
        )
```

What that gives you:

- **A switch.** The section appears under Sections in use in Settings and on
  the setup page. `default_on=False` keeps it off until an organization ticks
  it; while off, its pages answer 404 and its menu item and panels are gone.
- **A capability.** Gate views with `@require("volunteer_hours")` and templates
  with `{% if can.volunteer_hours %}`.
- **URLs, a menu item and panels** on each person's page (a panel template
  gets `p`, the person).
- **API resources**: pass `api=[Resource(...)]` (see `memberships/api.py`).
- **Test coverage for free**: give `page_objects` a function returning
  `{url name: kwargs}` for pages that need an object in their URL, and
  `core/test_samples.py` opens every page of your module.

Use the organization's words (`{{ terms.people }}`), mark models
`audited = True` so changes are logged, and keep dates US-style in templates
(`|date:"M j, Y"`); the CRM reorders them for the country.

To install a module that isn't built in, put it on the Python path and set
`CRM_EXTRA_APPS=volunteer_hours` (comma-separated for several), then run
`python manage.py migrate`. Add its app label to `core/backups.py` if its
records should be in backups.
