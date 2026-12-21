"""Write every temple record and staff account to backups/crm-YYYYmmdd-HHMM.json.gz."""
from pathlib import Path

from django.core.management import call_command
from django.core.management.base import BaseCommand
from django.utils import timezone

from core import backups


class Command(BaseCommand):
    help = "Save a dated, compressed copy of all temple data and staff accounts."

    def add_arguments(self, parser):
        parser.add_argument("--dir", help="Folder to write to (default: CRM_BACKUP_DIR or app/backups).")

    def handle(self, *args, **opts):
        folder = Path(opts["dir"]) if opts.get("dir") else backups.backup_dir()
        folder.mkdir(parents=True, exist_ok=True)
        path = folder / f"crm-{timezone.localtime():%Y%m%d-%H%M}.json.gz"
        call_command(
            "dumpdata",
            *backups.APPS,
            natural_foreign=True,
            natural_primary=True,
            indent=None,
            output=str(path),
            verbosity=0,
        )
        path.chmod(0o600)
        self.stdout.write(f"Wrote {path} ({path.stat().st_size:,} bytes)")
