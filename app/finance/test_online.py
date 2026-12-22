"""Online giving: the public page, the hand-off to Stripe and the webhook that records the gift."""
import hashlib
import hmac
import json
import os
import time
from decimal import Decimal as D
from types import SimpleNamespace
from unittest import mock

from django.test import TestCase
from django.urls import reverse

from accounts.roles import FINANCE
from core.models import OrgSettings
from core.testing import make_user, sign_in
from people.models import Person

from . import online
from .models import Deposit, Fund, OnlineGift, Payment

KEYS = {"CRM_STRIPE_SECRET_KEY": "sk_test_123", "CRM_STRIPE_WEBHOOK_SECRET": "whsec_test_456"}


def signed(payload, secret=KEYS["CRM_STRIPE_WEBHOOK_SECRET"], at=None):
    """The Stripe-Signature header Stripe would send for `payload`."""
    at = at or int(time.time())
    digest = hmac.new(secret.encode(), f"{at}.{payload}".encode(), hashlib.sha256).hexdigest()
    return f"t={at},v1={digest}"


def event(session_id="cs_test_1", kind="checkout.session.completed", **session):
    data = {"id": session_id, "object": "checkout.session", "mode": "payment", "payment_status": "paid",
            "amount_total": 2500, "currency": "usd", "metadata": {"fund": "", "name": "Asha Rao"},
            "customer_details": {"email": "Asha@Example.org", "name": "A. Rao"}, **session}
    return json.dumps({"id": "evt_1", "object": "event", "type": kind, "data": {"object": data}})


@mock.patch.dict(os.environ, KEYS)
class OnlineGivingTests(TestCase):
    def setUp(self):
        self.general = Fund.objects.create(name="General", order=0)
        self.building = Fund.objects.create(name="Building", order=1)
        Fund.objects.create(name="Old fund", active=False)
        org = OrgSettings.load()
        org.name = "Eastside Food Pantry"
        org.save()

    def post_event(self, payload, header=None):
        return self.client.post(reverse("give:webhook"), data=payload, content_type="application/json",
                                headers={"Stripe-Signature": header or signed(payload)})

    def test_public_page_needs_no_sign_in(self):
        r = self.client.get(reverse("give:give"))
        self.assertContains(r, "Give to Eastside Food Pantry")
        self.assertContains(r, "Building")
        self.assertNotContains(r, "Old fund")
        self.assertEqual(self.client.get(reverse("give:thanks")).status_code, 200)

    def test_form_sends_the_giver_to_stripe(self):
        created = {}

        def create(params):
            created.update(params)
            return SimpleNamespace(url="https://checkout.stripe.com/c/pay/cs_test_1")

        fake = SimpleNamespace(v1=SimpleNamespace(checkout=SimpleNamespace(sessions=SimpleNamespace(create=create))))
        with mock.patch.object(online, "client", return_value=fake):
            r = self.client.post(reverse("give:give"), {"amount": "25.50", "fund": self.building.pk, "name": "Asha Rao",
                                                        "email": "asha@example.org"})
        self.assertRedirects(r, "https://checkout.stripe.com/c/pay/cs_test_1", fetch_redirect_response=False)
        item = created["line_items"][0]["price_data"]
        self.assertEqual((created["mode"], item["currency"], item["unit_amount"]), ("payment", "usd", 2550))
        self.assertEqual(item["product_data"]["name"], "Eastside Food Pantry: Building")
        self.assertEqual(created["metadata"], {"fund": str(self.building.pk), "name": "Asha Rao"})
        self.assertEqual(created["customer_email"], "asha@example.org")
        self.assertTrue(created["success_url"].endswith(reverse("give:thanks")))
        self.assertFalse(Payment.objects.exists())  # nothing is recorded until Stripe says it was paid

    def test_form_checks_amount_and_fund(self):
        for bad in [{"amount": "0.50"}, {"amount": "1000000"}, {"fund": "999"}, {"email": "nope"}]:
            data = {"amount": "25", "fund": self.general.pk, "name": "A", "email": "a@example.org", **bad}
            with mock.patch.object(online, "client") as client:
                self.assertEqual(self.client.post(reverse("give:give"), data).status_code, 200, bad)
                client.assert_not_called()

    def test_paid_gift_lands_in_the_online_deposit(self):
        asha = Person.objects.create(first_name="Asha", last_name="Rao", email="asha@example.org")
        payload = event(metadata={"fund": str(self.building.pk), "name": "Asha Rao"})
        self.assertEqual(self.post_event(payload).status_code, 200)
        gift = OnlineGift.objects.get()
        pay = gift.payment
        self.assertEqual((gift.amount, gift.email, pay.person, pay.method, pay.total), (D("25.00"), "asha@example.org", asha, "online", D("25.00")))
        self.assertEqual((pay.deposit.kind, pay.deposit.closed, pay.lines.get().fund), ("online", False, self.building))
        # Stripe sends events more than once; the gift is recorded once.
        self.assertEqual(self.post_event(payload).status_code, 200)
        self.assertEqual((Payment.objects.count(), OnlineGift.objects.count()), (1, 1))
        # The next gift joins the same open deposit.
        self.post_event(event("cs_test_2", amount_total=1000))
        self.assertEqual((Deposit.objects.count(), pay.deposit.total), (1, D("35.00")))

    def test_unknown_giver_is_recorded_for_matching(self):
        Person.objects.create(first_name="Asha", email="asha@example.org")
        Person.objects.create(first_name="Other Asha", email="ASHA@example.org")  # two people share the address
        self.post_event(event())
        pay = Payment.objects.get()
        self.assertIsNone(pay.person)
        self.assertEqual((pay.comment, pay.lines.get().fund), ("Online: Asha Rao <asha@example.org>", self.general))

    def test_closed_deposit_is_left_alone(self):
        from datetime import date

        old = Deposit.objects.create(date=date(2026, 1, 1), kind="online", closed=True)
        self.post_event(event())
        self.assertNotEqual(Payment.objects.get().deposit, old)

    def test_unpaid_and_unrelated_events_record_nothing(self):
        self.assertEqual(self.post_event(event(payment_status="unpaid")).status_code, 200)
        self.assertEqual(self.post_event(event(kind="checkout.session.expired")).status_code, 200)
        self.assertEqual(self.post_event(event(mode="subscription")).status_code, 200)
        self.assertFalse(Payment.objects.exists())
        # A bank debit is recorded when its money arrives.
        self.post_event(event(kind="checkout.session.async_payment_succeeded"))
        self.assertEqual(Payment.objects.count(), 1)

    def test_only_signed_requests_are_believed(self):
        payload = event()
        for header in ["", "t=1,v1=00", signed(payload, secret="whsec_someone_else"), signed(payload, at=int(time.time()) - 3600)]:
            r = self.client.post(reverse("give:webhook"), data=payload, content_type="application/json",
                                 headers={"Stripe-Signature": header})
            self.assertEqual(r.status_code, 400, header)
        self.assertEqual(self.post_event(event(amount_total=999999), signed(payload)).status_code, 400)  # body changed
        self.assertEqual(self.client.get(reverse("give:webhook")).status_code, 405)
        self.assertFalse(Payment.objects.exists())

    def test_whole_unit_currencies(self):
        self.assertEqual((online.to_minor(D("1500"), "JPY"), online.to_minor(D("15.99"), "USD")), (1500, 1599))
        self.assertEqual((online.from_minor(1500, "jpy"), online.from_minor(1599, "usd")), (D("1500"), D("15.99")))

    def test_staff_status_page(self):
        sign_in(self.client, make_user("fin", FINANCE))
        self.post_event(event())
        r = self.client.get(reverse("finance:online"))
        self.assertContains(r, "http://testserver/give/stripe/")
        self.assertContains(r, "checkout.session.async_payment_succeeded")
        self.assertContains(r, "Asha Rao")
        self.assertNotContains(r, "sk_test_123")
        self.assertContains(self.client.get(reverse("finance:home")), reverse("finance:online"))


class OnlineGivingOffTests(TestCase):
    def test_closed_without_keys(self):
        with mock.patch.dict(os.environ, {"CRM_STRIPE_SECRET_KEY": "", "CRM_STRIPE_WEBHOOK_SECRET": ""}):
            for name in ["give", "thanks"]:
                self.assertEqual(self.client.get(reverse(f"give:{name}")).status_code, 404)
            self.assertEqual(self.client.post(reverse("give:webhook"), data="{}", content_type="application/json").status_code, 404)

    def test_closed_when_the_section_is_off(self):
        org = OrgSettings.load()
        with mock.patch.dict(os.environ, KEYS):
            for off in (["online"], ["giving"]):
                org.sections_off = off
                org.save()
                self.assertEqual(self.client.get(reverse("give:give")).status_code, 404, off)
                payload = event()
                r = self.client.post(reverse("give:webhook"), data=payload, content_type="application/json",
                                     headers={"Stripe-Signature": signed(payload)})
                self.assertEqual(r.status_code, 404)
        self.assertFalse(Payment.objects.exists())
