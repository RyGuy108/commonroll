"""What an organization still has to fill in before the CRM is fully set up for it.

Shown on the Admin page. Each item is something a screen, a statement or an
email would otherwise get wrong or leave blank. Items for a section that is
turned off are left out. Modules can add their own with `register()`.
"""
from django.conf import settings
from django.urls import reverse

from . import sections

EXTRA = []  # callables(org) -> list of (text, url) from modules


def register(check):
    EXTRA.append(check)
    return check


def todo(org):
    """[(what is missing, where to fix it)] for this organization, most important first."""
    from django.contrib.auth.models import User

    from accounts.roles import ADMIN

    here = reverse("core:settings")
    out = []
    if not org.name:
        out.append(("Give your organization its name.", here))
    if not (org.address and org.city):
        out.append(("Add your address. It is printed on statements and in the footer of every email.", here))
    on = sections.is_on
    if on("giving", org):
        from finance.models import Fund

        if not Fund.objects.filter(active=True).exists():
            out.append((f"Add at least one fund, so {org.terms.gifts.lower()} have somewhere to go.", reverse("finance:funds")))
        if not org.tax_id:
            from .countries import profile

            out.append((f"Add your {profile(org.country).tax_id}. Statements and receipts print it.", here))
        if not org.statement_signer:
            out.append(("Say who signs your giving statements.", here))
        if on("online", org):
            from finance import online

            if not online.ready():
                out.append(("Online giving is on but has no Stripe keys yet. Set them up, or turn the section off.",
                            reverse("finance:online")))
    if on("email", org) and not settings.EMAIL_HOST:
        out.append(("Email can't be sent until the server has its mail settings (CRM_EMAIL_HOST and the rest).", None))
    if not org.logo_version:
        out.append(("Upload your logo, so screens and the sign-in page carry it.", here))
    admins = User.objects.filter(is_active=True).filter(groups__name=ADMIN).distinct().count() \
        + User.objects.filter(is_active=True, is_superuser=True).exclude(groups__name=ADMIN).count()
    if admins < 2:
        out.append(("Give a second person the Admin role, so one lost phone or password can't lock you out.",
                    reverse("accounts:staff_list")))
    if not settings.REQUIRE_2FA:
        out.append(("Two-factor sign-in is turned off on this server (CRM_REQUIRE_2FA). Turn it on before real records go in.", None))
    for check in EXTRA:
        out += check(org)
    return out
