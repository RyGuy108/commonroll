"""A backup carries every kind of record, including the ones added by modules and country features."""
import os
import tempfile
from datetime import date
from decimal import Decimal as D

from django.apps import apps
from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase

from accounts.roles import ADMIN
from api.models import ApiToken
from finance.models import (Deposit, Fund, GiftAidClaim, GiftAidClaimLine, GiftAidDeclaration, OnlineGift, Payment,
                            PaymentLine, Receipt)
from memberships.models import Level, Term
from people.models import Family, Person

from . import backups
from .models import AuditLog, Choice, OrgLogo, OrgSettings
from .testing import make_user


class FullBackupTests(TestCase):
    def test_every_model_with_records_is_in_the_backup(self):
        """No app that keeps an organization's records may be left out of core.backups.APPS."""
        covered = {a.split(".")[0] for a in backups.APPS}
        ours = {m._meta.app_label for m in apps.get_models() if m.__module__.split(".")[0] not in {"django"}}
        self.assertEqual(ours - covered, set())

    def test_round_trip(self):
        admin = make_user("boss", ADMIN)
        org = OrgSettings.load()
        org.name, org.country, org.sections_on, org.logo_version = "Lakeside Arts", "GB", ["memberships"], 3
        org.save()
        OrgLogo.objects.create(pk=1, data=b"\x89PNG\r\n\x1a\n\x00\x01", content_type="image/png")
        fam = Family.objects.create(name="Rao household", address1="12 High St", zip_code="SW1A 1AA")
        asha = Person.objects.create(first_name="Asha", last_name="Rao", family=fam)
        fund = Fund.objects.create(name="General")
        dep = Deposit.objects.create(date=date(2026, 6, 7), kind="online")
        pay = Payment.objects.create(deposit=dep, date=dep.date, person=asha, family=fam, method="online")
        line = PaymentLine.objects.create(payment=pay, fund=fund, amount=D("25.00"))
        OnlineGift.objects.create(session_id="cs_1", payment=pay, name="Asha", email="asha@example.org", amount=D("25.00"))
        GiftAidDeclaration.objects.create(person=asha, made_on=date(2026, 1, 1))
        claim = GiftAidClaim.objects.create(start=date(2026, 1, 1), end=date(2026, 12, 31), total=D("25.00"), created_by=admin)
        GiftAidClaimLine.objects.create(claim=claim, line=line, person=asha, amount=D("25.00"))
        old = Receipt.objects.create(number=1, year=2026, family=fam, donor_name="Asha Rao", total=D("20"), eligible=D("20"),
                                     issued_on=date(2027, 1, 5), cancelled=True)
        Receipt.objects.create(number=2, year=2026, family=fam, donor_name="Asha Rao", total=D("25"), eligible=D("25"),
                               issued_on=date(2027, 1, 9), replaces=old)
        level = Level.objects.create(name="Individual", dues=D("40"))
        Term.objects.create(person=asha, level=level, starts_on=date(2026, 1, 1), ends_on=date(2026, 12, 31), dues=D("40"))
        token, key = ApiToken.issue("Site", ["CRM coordinator"], admin)
        counts = {m._meta.label: m.objects.count() for m in apps.get_models() if m._meta.app_label in
                  {"core", "people", "finance", "memberships", "api"} and m is not AuditLog}
        with tempfile.TemporaryDirectory() as folder:
            call_command("backup", dir=folder, stdout=open(os.devnull, "w"))
            path = os.path.join(folder, os.listdir(folder)[0])
            for model in (ApiToken, Term, Level, Receipt, GiftAidClaimLine, GiftAidClaim, GiftAidDeclaration, OnlineGift,
                          PaymentLine, Payment, Deposit, Fund, Person, Family, OrgLogo, OrgSettings, Choice, AuditLog):
                if model is Receipt:
                    Receipt.objects.filter(replaces__isnull=False).delete()
                model.objects.all().delete()
            User.objects.all().delete()
            call_command("restore", path, stdout=open(os.devnull, "w"))
        self.assertEqual({label: apps.get_model(label).objects.count() for label in counts}, counts)
        org = OrgSettings.load()
        self.assertEqual((org.name, org.country, org.sections_on, org.logo_version), ("Lakeside Arts", "GB", ["memberships"], 3))
        self.assertEqual(bytes(OrgLogo.objects.get().data), b"\x89PNG\r\n\x1a\n\x00\x01")
        self.assertEqual(Receipt.objects.get(number=2).replaces.number, 1)
        self.assertEqual(ApiToken.find(key).name, "Site")  # the hashed key still works; the key itself was never stored
        self.assertEqual(GiftAidClaimLine.objects.get().line.amount, D("25.00"))
        self.assertEqual(OnlineGift.objects.get().payment.deposit.kind, "online")
