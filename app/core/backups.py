"""Where backup files live and which apps go in them."""
import os
from pathlib import Path

from django.conf import settings

# Every app of the CRM plus staff accounts and roles. Sessions, content types,
# permissions and the Django admin log are rebuilt by migrate, so they're left out.
APPS = ["auth.user", "auth.group", "core", "accounts", "people", "temple_groups", "events", "finance", "comms", "api", "memberships"]


def backup_dir():
    return Path(os.environ.get("CRM_BACKUP_DIR") or (Path(settings.BASE_DIR) / "backups"))


def latest(limit=10):
    folder = backup_dir()
    if not folder.is_dir():
        return None
    files = sorted(folder.glob("crm-*.json.gz"), key=lambda p: p.stat().st_mtime, reverse=True)[:limit]
    return [{"name": f.name, "size": f.stat().st_size, "modified": f.stat().st_mtime} for f in files]
