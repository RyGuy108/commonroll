"""Time every page of the CRM on the data in this database.

    python manage.py bench            # the 15 slowest pages
    python manage.py bench --all

Each page is opened in-process as an admin: one warm-up, then the median of
five. That is server time only (no network), with the number of queries.
Run it on a copy of real data or after `demo_install --families 3000` to
see how the CRM behaves at size, before and after a change.
"""
import statistics
import time

from django.core.management.base import BaseCommand, CommandError
from django.db import connection
from django.test import Client
from django.test.utils import CaptureQueriesContext


class Command(BaseCommand):
    help = "Time every page (server time and queries)."

    def add_arguments(self, parser):
        parser.add_argument("--all", action="store_true", help="List every page, not just the slowest.")
        parser.add_argument("--runs", type=int, default=5)

    def handle(self, *args, **opts):
        from django.conf import settings
        from django.contrib.auth.models import User

        from django.db.models import Q

        from accounts.roles import ADMIN
        from core.testing import all_pages

        user = User.objects.filter(is_active=True).filter(Q(is_superuser=True) | Q(groups__name=ADMIN)).first()
        if user is None:
            raise CommandError("No admin account yet. Finish setup or run demo_install first.")
        settings.ALLOWED_HOSTS = [*settings.ALLOWED_HOSTS, "testserver"]
        client = Client()
        client.force_login(user)
        session = client.session
        session["two_factor_ok"] = session["password_ok"] = True
        session.save()
        rows = []
        for name, url in all_pages():
            if client.get(url).status_code != 200:
                continue
            times = []
            for _ in range(opts["runs"]):
                start = time.perf_counter()
                client.get(url)
                times.append((time.perf_counter() - start) * 1000)
            with CaptureQueriesContext(connection) as queries:
                client.get(url)
            rows.append((statistics.median(times), len(queries), name, url))
        rows.sort(reverse=True)
        self.stdout.write(f"{len(rows)} pages · median {statistics.median(r[0] for r in rows):.1f} ms · "
                          f"slowest {rows[0][0]:.0f} ms · all together {sum(r[0] for r in rows):.0f} ms")
        for ms, n, name, url in rows if opts["all"] else rows[:15]:
            self.stdout.write(f"{ms:8.1f} ms  {n:3d} queries  {name}  {url}")
