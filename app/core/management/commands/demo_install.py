"""Set up a sample organization with made-up data in one step, for trying the CRM out.

    python manage.py demo_install --type arts

Only works on an empty database (no staff account yet), so it can't touch a
real install. Prints the sign-in it made.
"""
import secrets

from django.core.management import call_command
from django.core.management.base import BaseCommand, CommandError

from core.presets import ORG_TYPES

NAMES = {
    "temple": "Riverton Hindu Temple", "church": "Grace Community Church", "mosque": "Riverton Islamic Center",
    "synagogue": "Temple Beth Shalom", "faith": "Riverton Fellowship", "school": "Maple Grove PTA",
    "charity": "Riverton Community Foundation", "social": "Eastside Food Pantry", "arts": "Lakeside Arts Collective",
    "club": "Riverton Cycling Club", "other": "Friends of Oakdale Park",
}


class Command(BaseCommand):
    help = "Make a sample organization with made-up data on an empty database."

    def add_arguments(self, parser):
        parser.add_argument("--type", default="other", choices=[k for k, _ in ORG_TYPES])
        parser.add_argument("--country", default="US")
        parser.add_argument("--families", type=int, default=150)
        parser.add_argument("--password", default="")

    def handle(self, *args, **opts):
        from core import sections
        from core.countries import profile  # noqa: F401  (checks the country exists in presets below)
        from core.presets import COUNTRIES, COUNTRY_CURRENCY
        from core.setup import apply_setup, setup_open

        if not setup_open():
            raise CommandError("This database already has a staff account. The demo is only for an empty one.")
        if opts["country"] not in dict(COUNTRIES):
            raise CommandError(f"Unknown country {opts['country']}. Use one of {', '.join(dict(COUNTRIES))}.")
        password = opts["password"] or secrets.token_urlsafe(12)
        on = [s.key for s in sections.all_sections() if s.default_on]
        if opts["type"] in {"arts", "club"} and "memberships" in sections.SECTIONS:
            on.append("memberships")
        apply_setup({
            "name": NAMES[opts["type"]], "org_type": opts["type"], "country": opts["country"],
            "currency": COUNTRY_CURRENCY.get(opts["country"], "USD"), "fiscal_year_start_month": 1, "time_zone": "",
            "sections_on": on, "funds": [], "first_name": "Demo", "last_name": "Admin", "email": "demo@example.org",
            "username": "demo", "password": password,
        })
        call_command("seed_demo", families=opts["families"], stdout=self.stdout)
        self.stdout.write(self.style.SUCCESS(f"{NAMES[opts['type']]} is ready. Sign in as demo / {password}"))
