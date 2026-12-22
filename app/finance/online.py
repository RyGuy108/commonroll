"""Online giving through Stripe Checkout.

The public page at /give/ takes an amount and a fund and sends the giver to
Stripe to pay. Stripe then calls the webhook, which records the gift in the
open online deposit: nobody types it in. Card details never touch this
server.

Turned on by two environment variables, so keys stay out of the database
and its backups:

    CRM_STRIPE_SECRET_KEY       a restricted or secret key (sk_live_... or rk_live_...)
    CRM_STRIPE_WEBHOOK_SECRET   the signing secret of the webhook endpoint (whsec_...)

The webhook endpoint in Stripe points at https://<your site>/give/stripe/
and listens for checkout.session.completed and
checkout.session.async_payment_succeeded.
"""
import logging
import os
from decimal import Decimal

from django import forms
from django.db import transaction
from django.http import Http404, HttpResponse
from django.shortcuts import redirect, render
from django.urls import reverse
from django.utils import timezone
from django.views.decorators.csrf import csrf_exempt
from django.views.decorators.http import require_POST

from accounts.roles import require
from core.models import OrgSettings
from people.models import Person

from .models import Deposit, Fund, OnlineGift, Payment, PaymentLine

log = logging.getLogger("crm.online")

ZERO_DECIMAL = {"JPY"}  # currencies Stripe counts in whole units
MIN_AMOUNT, MAX_AMOUNT = Decimal("1"), Decimal("100000")
EVENTS = ("checkout.session.completed", "checkout.session.async_payment_succeeded")


def keys():
    return os.environ.get("CRM_STRIPE_SECRET_KEY", ""), os.environ.get("CRM_STRIPE_WEBHOOK_SECRET", "")


def ready():
    return all(keys())


def client():
    import stripe

    return stripe.StripeClient(keys()[0])


def to_minor(amount, currency):
    return int(amount) if currency in ZERO_DECIMAL else int((amount * 100).to_integral_value())


def from_minor(value, currency):
    return Decimal(value) if currency.upper() in ZERO_DECIMAL else (Decimal(value) / 100).quantize(Decimal("0.01"))


class GiveForm(forms.Form):
    amount = forms.DecimalField(min_value=MIN_AMOUNT, max_value=MAX_AMOUNT, decimal_places=2)
    fund = forms.ModelChoiceField(queryset=Fund.objects.none(), empty_label=None)
    name = forms.CharField(label="Your name", max_length=120)
    email = forms.EmailField(label="Your email", help_text="Your receipt goes here.")

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["fund"].queryset = Fund.objects.filter(active=True)


def give(request):
    """The public giving page."""
    if not ready():
        raise Http404
    org = OrgSettings.load()
    form = GiveForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        cd = form.cleaned_data
        session = client().v1.checkout.sessions.create({
            "mode": "payment",
            "submit_type": "donate",
            "customer_email": cd["email"],
            "line_items": [{
                "quantity": 1,
                "price_data": {
                    "currency": org.currency.lower(),
                    "unit_amount": to_minor(cd["amount"], org.currency),
                    "product_data": {"name": f"{org.name}: {cd['fund'].name}"},
                },
            }],
            "metadata": {"fund": str(cd["fund"].pk), "name": cd["name"][:120]},
            "success_url": request.build_absolute_uri(reverse("give:thanks")),
            "cancel_url": request.build_absolute_uri(reverse("give:give")),
        })
        return redirect(session.url, permanent=False)
    return render(request, "finance/give.html", {"form": form, "symbol": org.currency_symbol or org.currency})


def thanks(request):
    if not ready():
        raise Http404
    return render(request, "finance/give_thanks.html", {})


def _giver(email):
    """The one person on file with this email, if there is exactly one."""
    if not email:
        return None
    found = list(Person.objects.filter(email__iexact=email)[:2])
    return found[0] if len(found) == 1 else None


@transaction.atomic
def record(session):
    """Put a paid Checkout Session in the open online deposit. Safe to call twice for the same session."""
    if OnlineGift.objects.filter(session_id=session["id"]).exists():
        return None
    meta = session.get("metadata") or {}
    details = session.get("customer_details") or {}
    fund = Fund.objects.filter(pk=meta.get("fund") or 0).first() or Fund.objects.filter(active=True).first()
    if fund is None:
        fund = Fund.objects.create(name="General")
    amount = from_minor(session["amount_total"], session.get("currency") or "")
    name = meta.get("name") or details.get("name") or ""
    email = (details.get("email") or session.get("customer_email") or "").strip().lower()
    today = timezone.localdate()
    deposit = Deposit.objects.filter(kind="online", closed=False).order_by("-date", "-pk").first()
    if deposit is None:
        deposit = Deposit.objects.create(date=today, kind="online", comment="Online giving")
    person = _giver(email)
    payment = Payment.objects.create(
        deposit=deposit, date=today, person=person, method="online",
        comment="" if person else f"Online: {name} <{email}>"[:200],
    )
    PaymentLine.objects.create(payment=payment, fund=fund, amount=amount)
    return OnlineGift.objects.create(session_id=session["id"], payment=payment, name=name[:200], email=email, amount=amount)


@csrf_exempt
@require_POST
def webhook(request):
    """Stripe tells us a payment went through. Only requests signed with the webhook secret are believed."""
    import stripe

    if not ready():
        raise Http404
    try:
        event = client().construct_event(request.body, request.headers.get("Stripe-Signature"), keys()[1])
    except (ValueError, stripe.SignatureVerificationError):
        return HttpResponse("bad signature", status=400, content_type="text/plain")
    if event["type"] in EVENTS:
        session = event["data"]["object"].to_dict()
        # A bank debit completes before it is paid; its money arrives with async_payment_succeeded.
        if session.get("mode") == "payment" and session.get("payment_status") == "paid":
            gift = record(session)
            if gift:
                log.info("Recorded online gift %s (%s)", gift.amount, session["id"])
    return HttpResponse("ok", content_type="text/plain")


@require("finance")
def status(request):
    """How online giving is set up, for staff, and the latest gifts that came in by themselves."""
    return render(request, "finance/online_status.html", {
        "title": "Online giving", "ready": ready(), "have_key": bool(keys()[0]), "have_secret": bool(keys()[1]),
        "give_url": request.build_absolute_uri(reverse("give:give")),
        "webhook_url": request.build_absolute_uri(reverse("give:webhook")), "events": EVENTS,
        "gifts": OnlineGift.objects.select_related("payment__person", "payment__deposit")[:25],
        "open_deposit": Deposit.objects.filter(kind="online", closed=False).order_by("-date", "-pk").first(),
    })
