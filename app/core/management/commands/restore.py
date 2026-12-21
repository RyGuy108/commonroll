"""Load a backup made by `manage.py backup` into an empty database."""
from pathlib import Path

from django.core.management import call_command
from django.core.management.base import BaseCommand, CommandError
from django.db import transaction


class Command(BaseCommand):
    help = "Load a backup file into an empty database (run migrate first)."

    def add_arguments(self, parser):
        parser.add_argument("file")
        parser.add_argument("--force", action="store_true", help="Load even though people are already on file.")

    def handle(self, *args, **opts):
        from people.models import Person

        path = Path(opts["file"])
        if not path.is_file():
            raise CommandError(f"No such file: {path}")
        if not path.name.endswith((".json", ".json.gz")):
            raise CommandError("Expected a .json.gz file made by `manage.py backup`.")
        if Person.objects.exists() and not opts["force"]:
            raise CommandError(
                "This database already has people in it. Restore into an empty database, "
                "or add --force to load over what's there."
            )
        with transaction.atomic():
            call_command("loaddata", str(path), verbosity=0)
        self.stdout.write(f"Restored {path.name}: {Person.objects.count():,} people.")
