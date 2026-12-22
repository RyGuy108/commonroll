"""Fill an empty database with made-up people, households, groups, events and gifts.

For laptops, demos and speed checks only. It follows the organization's own
type, lists, funds and sections, so a food bank gets clients and volunteer
teams and a temple gets seva teams. Refuses to run if people exist, unless
--force is given. Never run it on a real database.
"""
import random
from datetime import timedelta
from decimal import Decimal

from django.contrib.auth.models import Group as Role, User
from django.core.management.base import BaseCommand, CommandError
from django.db import transaction
from django.utils import timezone

FIRST = ("Aarav Aditi Amara Ananya Arjun Ben Carlos Chloe Daniel Devika Elena Emily Fatima Grace Hana Ishaan James "
         "Kavya Kofi Leila Liam Lucia Maya Meera Noah Olivia Omar Priya Rohan Sofia Tomas Wei Yusuf Zoe").split()
LAST = ("Agarwal Ahmed Brown Chen Das Desai Garcia Gupta Haddad Iyer Johnson Kim Kumar Lopez Mehta Mensah Nair Nguyen "
        "Okafor Patel Rao Reddy Rossi Shah Sharma Singh Smith Tanaka Varma Williams").split()
CITIES = ["Riverton", "Oakdale", "Fairview", "Lakeside", "Maple Grove"]
STREETS = ["Oak", "Elm", "Main", "Cedar", "Park"]

# (group names, weekly event, yearly event) for each type of organization.
DEMO = {
    "temple": (["Kirtan team", "Kitchen seva", "Deity worship", "Bhagavad Gita class", "Sunday school",
                "Festival committee", "Book distribution", "Greeters"], "Sunday Feast", "Janmashtami"),
    "church": (["Worship team", "Hospitality", "Bible study", "Sunday school", "Missions committee", "Greeters"],
               "Sunday service", "Christmas Eve"),
    "mosque": (["Welcome team", "Quran class", "Weekend school", "Outreach committee", "Kitchen volunteers"],
               "Jumu'ah", "Eid celebration"),
    "synagogue": (["Torah study", "Hebrew school", "Social action committee", "Kiddush volunteers"],
                  "Shabbat service", "Community seder"),
    "school": (["PTA board", "Room parents", "Fundraising committee", "Library volunteers"], "Family night", "Spring fair"),
    "social": (["Tuesday pantry shift", "Saturday pantry shift", "Drivers", "Intake desk", "Board"],
               "Pantry day", "Holiday basket drive"),
    "arts": (["Front of house", "Education committee", "Board", "Gallery guides"], "Open studio", "Season opening"),
    "club": (["Board", "Membership committee", "Events team"], "Monthly meeting", "Annual dinner"),
    "other": (["Volunteer team", "Board", "Events committee", "Newsletter"], "Monthly meet-up", "Annual gathering"),
}
DEMO["faith"] = DEMO["charity"] = DEMO["other"]


class Command(BaseCommand):
    help = "Add made-up demo data (never on a real database)."

    def add_arguments(self, parser):
        parser.add_argument("--families", type=int, default=600)
        parser.add_argument("--force", action="store_true")
        parser.add_argument("--seed", type=int, default=108)

    @transaction.atomic
    def handle(self, *args, **opts):
        from core import choices, sections
        from core.models import OrgSettings
        from core.presets import FUNDS
        from events.models import Attendance, Event, EventType
        from finance.models import Deposit, Fund, Payment, PaymentLine, Pledge
        from groups.models import Group, Membership
        from people.models import Family, Person

        if Person.objects.exists() and not opts["force"]:
            raise CommandError("People already exist. Use --force to add demo data anyway.")
        rnd = random.Random(opts["seed"])
        org = OrgSettings.load()
        if not choices.items(choices.STATUS):
            choices.install_preset(org.org_type)
        statuses = [c.key for c in choices.items(choices.STATUS) if c.active and not c.means_inactive]
        roles = [c.key for c in choices.items(choices.FAMILY_ROLE) if c.active] or [""]
        adult_roles, child_role = roles[:2] or roles, (roles[2] if len(roles) > 2 else roles[-1])
        household = org.terms.household.lower()

        people = []
        for i in range(opts["families"]):
            last = rnd.choice(LAST)
            fam = Family.objects.create(
                name=f"{last} {household}", address1=f"{rnd.randint(100, 9999)} {rnd.choice(STREETS)} St",
                city=rnd.choice(CITIES), state="TX", zip_code=str(rnd.randint(78600, 78799)), country=org.country,
            )
            for n, role in enumerate(adult_roles + [child_role] * rnd.randint(0, 3)):
                if n == 1 and rnd.random() < 0.2:
                    continue
                first, adult = rnd.choice(FIRST), n < len(adult_roles)
                people.append(Person(
                    family=fam, family_role=role, first_name=first, last_name=last,
                    email=f"{first.lower()}.{last.lower()}{i}@example.com" if adult else "",
                    mobile=f"(512) 555-{rnd.randint(0, 9999):04d}" if adult else "",
                    status=rnd.choice(statuses),
                    email_ok=rnd.random() < 0.6, text_ok=rnd.random() < 0.4, photo_ok=rnd.random() < 0.5,
                    birth_month=rnd.randint(1, 12), birth_day=rnd.randint(1, 28),
                    birth_year=rnd.randint(1955, 2020) if rnd.random() < 0.7 else None,
                ))
        for p in people:
            p.phone_digits = "".join(c for c in p.mobile if c.isdigit())
        Person.objects.bulk_create(people, batch_size=500)
        people = list(Person.objects.all())
        some = lambda n: rnd.sample(people, min(n, len(people)))  # noqa: E731

        names, weekly, yearly = DEMO.get(org.org_type, DEMO["other"])
        kinds = [c.key for c in choices.items(choices.GROUP_KIND) if c.active] or [choices.default_group_kind()]
        groups = [Group.objects.create(name=n, kind=kinds[i % len(kinds)] if i else choices.default_group_kind(),
                                       roles="Member, Leader") for i, n in enumerate(names)]
        Membership.objects.bulk_create(
            [Membership(group=g, person=p, role="Member") for g in groups for p in some(60)], ignore_conflicts=True,
        )

        regular, _ = EventType.objects.get_or_create(name=weekly)
        special, _ = EventType.objects.get_or_create(name="Special event")
        now = timezone.now()
        events = [Event.objects.create(event_type=regular, title=weekly, starts_at=now - timedelta(weeks=w)) for w in range(20)]
        events.append(Event.objects.create(event_type=special, title=yearly, starts_at=now - timedelta(days=120)))
        if sections.is_on("checkin", org):
            Attendance.objects.bulk_create(
                [Attendance(event=e, person=p) for e in events for p in some(80)], ignore_conflicts=True
            )

        payments = 0
        if sections.is_on("giving", org):
            if not Fund.objects.exists():
                for i, n in enumerate(FUNDS.get(org.org_type, FUNDS["other"])):
                    Fund.objects.create(name=n, order=i)
            funds = list(Fund.objects.filter(active=True))
            admin = User.objects.filter(is_superuser=True).first()
            for w in range(52):
                dep = Deposit.objects.create(date=(now - timedelta(weeks=w)).date(), comment="Weekly deposit", created_by=admin)
                for p in some(60):
                    pay = Payment.objects.create(deposit=dep, date=dep.date, person=p, family=p.family,
                                                 method=rnd.choice(["cash", "check", "card"]), check_number="1001")
                    PaymentLine.objects.create(payment=pay, fund=rnd.choice(funds), amount=Decimal(rnd.choice([10, 20, 50, 100, 250])))
                    payments += 1
                if w > 0:
                    dep.closed = True
                    dep.closed_at = timezone.now()
                    dep.save()
            if sections.is_on("pledges", org):
                for p in some(40):
                    Pledge.objects.create(person=p, family=p.family, fund=funds[-1], fiscal_year=now.year,
                                          amount=Decimal("1200"), frequency="monthly")
        for name in ["Admin", "CRM coordinator", "Event coordinator", "Finance coordinator"]:
            Role.objects.get_or_create(name=name)
        self.stdout.write(self.style.SUCCESS(
            f"Added {Family.objects.count()} {org.terms.households.lower()}, {len(people)} {org.terms.people.lower()}, "
            f"{len(events)} events, {payments} {org.terms.gifts.lower()}."
        ))
