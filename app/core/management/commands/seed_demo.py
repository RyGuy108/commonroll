"""Fill an empty database with made-up people, families, groups, events and gifts.

For laptops, demos and speed checks only. Refuses to run if people exist,
unless --force is given. Never run it on the temple's real database.
"""
import random
from datetime import timedelta
from decimal import Decimal

from django.contrib.auth.models import Group, User
from django.core.management.base import BaseCommand, CommandError
from django.db import transaction
from django.utils import timezone

FIRST = "Aarav Aditi Ananya Arjun Bhavya Chaitanya Devika Gopal Govinda Ishaan Janaki Kavya Krishna Lalita Madhav Meera Nandini Pranav Priya Radha Rohan Rukmini Sanjay Sita Tulasi Uma Vishnu Yamuna Emily James Sofia Daniel".split()
LAST = "Agarwal Bhatt Chandra Das Desai Gupta Iyer Joshi Kapoor Kumar Mehta Menon Nair Patel Rao Reddy Shah Sharma Singh Trivedi Varma Smith Garcia Nguyen".split()


class Command(BaseCommand):
    help = "Add made-up demo data (never on the real database)."

    def add_arguments(self, parser):
        parser.add_argument("--families", type=int, default=600)
        parser.add_argument("--force", action="store_true")
        parser.add_argument("--seed", type=int, default=108)

    @transaction.atomic
    def handle(self, *args, **opts):
        from events.models import Attendance, Event, EventType
        from finance.models import Deposit, Fund, Payment, PaymentLine, Pledge
        from groups.models import Membership, TempleGroup
        from people.models import Family, Person

        if Person.objects.exists() and not opts["force"]:
            raise CommandError("People already exist. Use --force to add demo data anyway.")
        rnd = random.Random(opts["seed"])
        people = []
        for i in range(opts["families"]):
            last = rnd.choice(LAST)
            fam = Family.objects.create(
                name=f"{last} family", address1=f"{rnd.randint(100, 9999)} {rnd.choice(['Oak', 'Elm', 'Main', 'Sam Bass', 'Gattis'])} St",
                city=rnd.choice(["Round Rock", "Austin", "Cedar Park", "Pflugerville", "Georgetown"]), state="TX",
                zip_code=str(rnd.randint(78600, 78799)),
            )
            for role in ["head", "spouse"] + ["child"] * rnd.randint(0, 3):
                if role == "spouse" and rnd.random() < 0.2:
                    continue
                first = rnd.choice(FIRST)
                people.append(Person(
                    family=fam, family_role=role, first_name=first, last_name=last,
                    email=f"{first.lower()}.{last.lower()}{i}@example.com" if role != "child" else "",
                    mobile=f"(512) 555-{rnd.randint(0, 9999):04d}" if role != "child" else "",
                    status=rnd.choice(["member", "regular", "regular", "guest"]),
                    email_ok=rnd.random() < 0.6, text_ok=rnd.random() < 0.4, photo_ok=rnd.random() < 0.5,
                    birth_month=rnd.randint(1, 12), birth_day=rnd.randint(1, 28),
                    birth_year=rnd.randint(1955, 2020) if rnd.random() < 0.7 else None,
                ))
        for p in people:
            p.phone_digits = "".join(c for c in p.mobile if c.isdigit())
        Person.objects.bulk_create(people, batch_size=500)
        people = list(Person.objects.all())

        groups = [TempleGroup.objects.create(name=n, kind=k, roles="Member, Leader") for n, k in [
            ("Kirtan team", "seva"), ("Kitchen seva", "seva"), ("Deity worship", "seva"), ("Bhagavad Gita class", "class"),
            ("Sunday school", "youth"), ("Festival committee", "committee"), ("Book distribution", "seva"), ("Greeters", "seva"),
        ]]
        Membership.objects.bulk_create(
            [Membership(group=g, person=p, role="Member") for g in groups for p in rnd.sample(people, 60)],
            ignore_conflicts=True,
        )

        feast, _ = EventType.objects.get_or_create(name="Sunday Feast")
        fest, _ = EventType.objects.get_or_create(name="Festival")
        now = timezone.now()
        events = []
        for w in range(20):
            events.append(Event.objects.create(event_type=feast, title="Sunday Feast", starts_at=now - timedelta(weeks=w)))
        events.append(Event.objects.create(event_type=fest, title="Janmashtami", starts_at=now - timedelta(days=120)))
        Attendance.objects.bulk_create(
            [Attendance(event=e, person=p) for e in events for p in rnd.sample(people, 80)], ignore_conflicts=True
        )

        funds = [Fund.objects.create(name=n, order=i) for i, n in enumerate(["General", "Building", "Food for Life", "Nitya Seva", "Festivals"])]
        admin = User.objects.filter(is_superuser=True).first()
        payments = 0
        for w in range(52):
            dep = Deposit.objects.create(date=(now - timedelta(weeks=w)).date(), comment="Sunday", created_by=admin)
            for p in rnd.sample(people, 60):
                pay = Payment.objects.create(deposit=dep, date=dep.date, person=p, family=p.family,
                                             method=rnd.choice(["cash", "check", "card"]), check_number="1001")
                PaymentLine.objects.create(payment=pay, fund=rnd.choice(funds), amount=Decimal(rnd.choice([11, 21, 51, 101, 251])))
                payments += 1
            if w > 0:
                dep.closed = True
                dep.closed_at = timezone.now()
                dep.save()
        for p in rnd.sample(people, 40):
            Pledge.objects.create(person=p, family=p.family, fund=funds[3], fiscal_year=now.year, amount=Decimal("1200"), frequency="monthly")
        for name in ["Admin", "CRM coordinator", "Event coordinator", "Finance coordinator"]:
            Group.objects.get_or_create(name=name)
        self.stdout.write(self.style.SUCCESS(
            f"Added {Family.objects.count()} families, {len(people)} people, {len(events)} events, {payments} gifts."
        ))
