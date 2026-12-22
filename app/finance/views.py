"""Donations screens. Every view needs the `finance` capability; reopening a
closed deposit needs `admin`. Closed deposits are locked by the models, and
these views also keep edit and delete buttons off them."""
from datetime import date, timedelta

from core import csvsafe
from django.contrib import messages
from django.core.exceptions import ValidationError
from django.core.paginator import Paginator
from django.db import transaction
from django.db.models import Count, DecimalField, OuterRef, Prefetch, Subquery, Sum, Value
from django.db.models.functions import Coalesce
from django.http import Http404, HttpResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.http import require_POST

from accounts.roles import require
from core.countries import day, profile
from core.models import OrgSettings
from people.models import Family, Person

from . import fiscal, giftaid, giving, receipts, statements
from .forms import DepositForm, FundForm, GiftAidDeclarationForm, PaymentForm, PledgeForm, line_formset
from .models import Deposit, Fund, GiftAidClaim, GiftAidDeclaration, Payment, PaymentLine, Pledge, Receipt
from .templatetags.money import money

PAGE = 50
MONEY = DecimalField(max_digits=14, decimal_places=2)


def _inline(request):
    return request.headers.get("X-Inline") == "1"


def _errors(exc):
    return "; ".join(exc.messages) if hasattr(exc, "messages") else str(exc)


def _with_totals(qs):
    """Each deposit with its number of payments and its total.

    Subqueries, so the database works them out only for the deposits on the
    page, instead of joining every payment line before it sorts and pages.
    """
    payments = Payment.objects.filter(deposit=OuterRef("pk")).order_by().values("deposit").annotate(n=Count("pk")).values("n")
    amount = (PaymentLine.objects.filter(payment__deposit=OuterRef("pk")).order_by().values("payment__deposit")
              .annotate(t=Sum("amount")).values("t"))
    return qs.annotate(n_payments=Coalesce(Subquery(payments), 0), amount=Subquery(amount))


def _parse_date(value, default):
    try:
        return date.fromisoformat(value) if value else default
    except ValueError:
        return default


def _int(value, default):
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


def _first_of_next_month(d):
    return (d.replace(day=28) + timedelta(days=4)).replace(day=1)


# Home ---------------------------------------------------------------------

@require("finance")
def home(request):
    today = timezone.localdate()
    month = fiscal.start_month()
    fy = fiscal.fiscal_year_of(today, month)
    fy_start, fy_end = fiscal.fiscal_range(fy, month)
    m_start = today.replace(day=1)
    m_end = _first_of_next_month(today)
    month_lines = giving.lines_between(m_start, m_end)
    fy_lines = giving.lines_between(fy_start, fy_end)
    return render(request, "finance/home.html", {
        "title": OrgSettings.load().terms.gifts,
        "today": today,
        "open_deposits": list(_with_totals(Deposit.objects.filter(closed=False)).order_by("-date", "-pk")),
        "recent": _with_totals(Deposit.objects.filter(closed=True)).order_by("-date", "-pk")[:8],
        "month_start": m_start,
        "month_funds": giving.by_fund(month_lines),
        "month_total": giving.totals(month_lines),
        "fy": fy,
        "fy_label": fiscal.describe(fy, month),
        "fy_funds": giving.by_fund(fy_lines),
        "fy_total": giving.totals(fy_lines),
    })


@require("finance")
@require_POST
def start_deposit(request):
    today = timezone.localdate()
    dep = Deposit.objects.filter(closed=False, date=today, kind="bank").order_by("-pk").first()
    if dep is None:
        dep = Deposit.objects.create(date=today, kind="bank", created_by=request.user)
        messages.success(request, f"Started the deposit for {day(today, year=False)}.")
    return redirect(dep)


# Funds --------------------------------------------------------------------

@require("finance")
def fund_list(request):
    # Counted apart: joining lines and pledges in one query multiplies one by the other.
    lines = PaymentLine.objects.filter(fund=OuterRef("pk")).order_by().values("fund").annotate(n=Count("pk")).values("n")
    pledges = Pledge.objects.filter(fund=OuterRef("pk")).order_by().values("fund").annotate(n=Count("pk")).values("n")
    funds = Fund.objects.annotate(n_lines=Coalesce(Subquery(lines), 0), n_pledges=Coalesce(Subquery(pledges), 0))
    return render(request, "finance/fund_list.html", {"title": "Funds", "funds": funds})


@require("finance")
def fund_edit(request, pk=None):
    fund = get_object_or_404(Fund, pk=pk) if pk else None
    form = FundForm(request.POST or None, instance=fund)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Saved {saved.name}.")
        return redirect("finance:funds")
    return render(request, "finance/fund_form.html", {"title": f"Edit {fund.name}" if fund else "Add fund", "form": form, "fund": fund})


@require("finance")
@require_POST
def fund_toggle(request, pk):
    fund = get_object_or_404(Fund, pk=pk)
    fund.active = not fund.active
    fund.save()
    messages.success(request, f"{fund.name} is now {'in use' if fund.active else 'hidden from new gifts'}.")
    return redirect("finance:funds")


@require("finance")
@require_POST
def fund_delete(request, pk):
    fund = get_object_or_404(Fund, pk=pk)
    if fund.lines.exists() or fund.pledges.exists():
        messages.error(request, f"{fund.name} has gifts or pledges, so it can't be deleted. Hide it instead.")
    else:
        fund.delete()
        messages.success(request, f"Deleted {fund.name}.")
    return redirect("finance:funds")


# Deposits -----------------------------------------------------------------

@require("finance")
def deposit_list(request):
    years = [d.year for d in Deposit.objects.dates("date", "year", order="DESC")]
    year = _int(request.GET.get("year"), None)
    qs = _with_totals(Deposit.objects.all()).order_by("-date", "-pk")
    if year:
        qs = qs.filter(date__gte=date(year, 1, 1), date__lt=date(year + 1, 1, 1))
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    return render(request, "finance/deposit_list.html", {"title": "Deposits", "page": page, "years": years, "year": year})


@require("finance")
def deposit_add(request):
    form = DepositForm(request.POST or None, initial={"date": timezone.localdate()})
    if request.method == "POST" and form.is_valid():
        dep = form.save(commit=False)
        dep.created_by = request.user
        dep.save()
        messages.success(request, "Deposit started.")
        return redirect(dep)
    return render(request, "finance/deposit_form.html", {"title": "New deposit", "form": form})


def _new_payment_form(deposit, kind="person", date_=None, method="cash"):
    return PaymentForm(instance=Payment(deposit=deposit, date=date_ or deposit.date, method=method), kind=kind)


def _entry_context(request, deposit, form=None, lines=None, saved=None):
    payments = (
        deposit.payments.select_related("person", "family")
        .prefetch_related(Prefetch("lines", queryset=PaymentLine.objects.select_related("fund").order_by("pk")))
        .order_by("-pk")
    )
    dep_lines = PaymentLine.objects.filter(payment__deposit=deposit)
    ctx = {
        "d": deposit,
        "page": Paginator(payments, PAGE).get_page(request.GET.get("page")),
        "fund_totals": giving.by_fund(dep_lines),
        "totals": giving.totals(dep_lines),
        "saved": saved,
    }
    if not deposit.closed:
        kind = request.GET.get("kind") if request.GET.get("kind") in {"person", "family", "anonymous"} else "person"
        ctx["form"] = form or _new_payment_form(deposit, kind=kind)
        ctx["lines"] = lines or line_formset()
        ctx["split_open"] = any(f.is_bound and (f.data.get(f.add_prefix("amount")) or "").strip() for f in ctx["lines"].forms[1:])
    return ctx


@require("finance")
def deposit_detail(request, pk):
    deposit = get_object_or_404(Deposit.objects.select_related("closed_by", "created_by"), pk=pk)
    ctx = _entry_context(request, deposit)
    ctx["title"] = str(deposit)
    return render(request, "finance/deposit_detail.html", ctx)


@require("finance")
@require_POST
def payment_add(request, pk):
    """Fast entry: saves one gift and returns the refreshed entry area."""
    deposit = get_object_or_404(Deposit, pk=pk)
    if deposit.closed:
        if _inline(request):
            return HttpResponse('<p class="msg-error" role="alert">This deposit is closed, so gifts can\'t be added. Reload the page.</p>', status=400)
        messages.error(request, "This deposit is closed, so gifts can't be added.")
        return redirect(deposit)
    form = PaymentForm(request.POST, instance=Payment(deposit=deposit, created_by=request.user))
    lines = line_formset(request.POST)
    saved = None
    if form.is_valid() and lines.is_valid():
        try:
            with transaction.atomic():
                payment = form.save()
                for fund, amount, nd in lines.lines:
                    PaymentLine.objects.create(payment=payment, fund=fund, amount=amount, non_deductible=nd)
        except ValidationError as exc:
            form.add_error(None, _errors(exc))
        else:
            saved = {"payment": payment, "total": lines.total}
            if not _inline(request):
                messages.success(request, f"Saved {payment.giver_name}, {money(lines.total)}.")
                return redirect(deposit)
            kind = form.cleaned_data["giver_kind"]
            form = _new_payment_form(deposit, kind=kind, date_=payment.date, method=payment.method)
            lines = line_formset(lines=[{"fund": f} for f, _, _ in lines.lines])
    ctx = _entry_context(request, deposit, form=form, lines=lines, saved=saved)
    status = 200 if saved else 400
    if _inline(request):
        return render(request, "finance/_entry.html", ctx, status=status)
    ctx["title"] = str(deposit)
    return render(request, "finance/deposit_detail.html", ctx, status=status)


def _funds_for(payment):
    used = payment.lines.values_list("fund_id", flat=True)
    return (Fund.objects.filter(active=True) | Fund.objects.filter(pk__in=list(used))).distinct()


@require("finance")
def payment_edit(request, pk):
    payment = get_object_or_404(Payment.objects.select_related("deposit", "person", "family"), pk=pk)
    deposit = payment.deposit
    if deposit.closed:
        messages.error(request, "This gift is in a closed deposit, so it can't be changed.")
        return redirect(deposit)
    existing = list(payment.lines.order_by("pk"))
    funds = _funds_for(payment)
    form = PaymentForm(request.POST or None, instance=payment)
    if request.method == "POST":
        lines = line_formset(request.POST, funds=funds)
        if form.is_valid() and lines.is_valid():
            try:
                with transaction.atomic():
                    form.save()
                    for i, (fund, amount, nd) in enumerate(lines.lines):
                        if i < len(existing):
                            line = existing[i]
                            if (line.fund_id, line.amount, line.non_deductible) != (fund.pk, amount, nd):
                                line.fund, line.amount, line.non_deductible = fund, amount, nd
                                line.save()
                        else:
                            PaymentLine.objects.create(payment=payment, fund=fund, amount=amount, non_deductible=nd)
                    for line in existing[len(lines.lines):]:
                        line.delete()
            except ValidationError as exc:
                messages.error(request, "Not saved: " + _errors(exc))
                return redirect(deposit)
            messages.success(request, f"Saved the gift from {payment.giver_name}.")
            return redirect(deposit)
    else:
        lines = line_formset(lines=[{"fund": ln.fund, "amount": ln.amount, "non_deductible": ln.non_deductible} for ln in existing], funds=funds)
    return render(request, "finance/payment_form.html", {
        "title": "Edit gift", "form": form, "lines": lines, "payment": payment, "d": deposit,
        "split_open": len(existing) > 1,
    })


@require("finance")
@require_POST
def payment_delete(request, pk):
    payment = get_object_or_404(Payment.objects.select_related("deposit", "person", "family"), pk=pk)
    deposit = payment.deposit
    name = payment.giver_name
    try:
        with transaction.atomic():
            payment.delete()
    except ValidationError as exc:
        messages.error(request, "Not deleted: " + _errors(exc))
    else:
        messages.success(request, f"Deleted the gift from {name}.")
    return redirect(deposit)


@require("finance")
def deposit_close(request, pk):
    deposit = get_object_or_404(Deposit, pk=pk)
    if deposit.closed:
        messages.info(request, "This deposit is already closed.")
        return redirect(deposit)
    if request.method == "POST":
        deposit.closed = True
        deposit.closed_at = timezone.now()
        deposit.closed_by = request.user
        deposit.save()
        messages.success(request, "Deposit closed. Its gifts can no longer change.")
        return redirect(deposit)
    return render(request, "finance/deposit_close.html", {
        "title": "Close deposit", "d": deposit, "totals": giving.totals(PaymentLine.objects.filter(payment__deposit=deposit)),
    })


@require("admin")
@require_POST
def deposit_reopen(request, pk):
    deposit = get_object_or_404(Deposit, pk=pk)
    if deposit.closed:
        deposit.closed = False
        deposit.closed_at = None
        deposit.closed_by = None
        deposit.save()
        messages.success(request, "Deposit reopened. Close it again once the changes are done.")
    return redirect(deposit)


@require("finance")
def deposit_slip(request, pk):
    deposit = get_object_or_404(Deposit, pk=pk)
    dep_lines = PaymentLine.objects.filter(payment__deposit=deposit)
    labels = dict(Payment.METHOD_CHOICES)
    methods = [
        {"name": labels.get(r["payment__method"], r["payment__method"]), "total": r["total"], "gifts": r["gifts"]}
        for r in dep_lines.values("payment__method").annotate(total=Sum("amount"), gifts=Count("payment", distinct=True)).order_by("payment__method")
    ]
    checks = (
        deposit.payments.filter(method="check").select_related("person", "family")
        .annotate(amount=Sum("lines__amount")).order_by("check_number", "pk")
    )
    return render(request, "finance/deposit_slip.html", {
        "title": f"Deposit slip {day(deposit.date)}", "d": deposit,
        "methods": methods, "fund_totals": giving.by_fund(dep_lines), "totals": giving.totals(dep_lines), "checks": checks,
    })


def _csv_response(filename):
    response = HttpResponse(content_type="text/csv; charset=utf-8")
    response["Content-Disposition"] = f'attachment; filename="{filename}"'
    return response


@require("finance")
def deposit_csv(request, pk):
    deposit = get_object_or_404(Deposit, pk=pk)
    response = _csv_response(f"deposit-{deposit.date:%Y-%m-%d}-{deposit.pk}.csv")
    w = csvsafe.writer(response)
    w.writerow(["gift_id", "date", "giver", "family", "method", "check_number", "fund", "amount", "not_deductible", "comment"])
    labels = dict(Payment.METHOD_CHOICES)
    rows = (
        PaymentLine.objects.filter(payment__deposit=deposit)
        .order_by("payment_id", "pk")
        .values_list("payment_id", "payment__date", "payment__person__first_name", "payment__person__last_name",
                     "payment__family__name", "payment__method", "payment__check_number", "fund__name", "amount",
                     "non_deductible", "payment__comment")
    )
    for pid, d, first, last, fam, method, check, fund, amount, nd, comment in rows:
        giver = " ".join(p for p in [first, last] if p) or fam or "Anonymous"
        w.writerow([pid, d.isoformat(), giver, fam or "", labels.get(method, method), check, fund, amount, nd, comment])
    return response


# Pledges ------------------------------------------------------------------

def pledges_with_given(qs, fy, month=None):
    """Annotate `given`: lines to the pledge's fund in fiscal year `fy`, by the
    pledge's person if it has one, otherwise by its family."""
    from django.db.models import Case, When

    start, end = fiscal.fiscal_range(fy, month)
    base = PaymentLine.objects.filter(fund=OuterRef("fund"), payment__date__gte=start, payment__date__lt=end).order_by()

    def total(lines):
        return Coalesce(Subquery(lines.values("fund").annotate(t=Sum("amount")).values("t")[:1], output_field=MONEY), Value(0, output_field=MONEY))

    return qs.annotate(given=Case(
        When(person__isnull=False, then=total(base.filter(payment__person=OuterRef("person")))),
        default=total(base.filter(payment__family=OuterRef("family"))),
        output_field=MONEY,
    ))


@require("finance")
def pledge_list(request):
    month = fiscal.start_month()
    current = fiscal.fiscal_year_of(timezone.localdate(), month)
    fy = _int(request.GET.get("fy"), current)
    years = sorted(set(Pledge.objects.values_list("fiscal_year", flat=True)) | {current, current + 1}, reverse=True)
    qs = pledges_with_given(Pledge.objects.filter(fiscal_year=fy).select_related("person", "family", "fund"), fy, month)
    qs = qs.order_by("fund__order", "fund__name", "family__name", "person__last_name", "pk")
    agg = Pledge.objects.filter(fiscal_year=fy).aggregate(t=Sum("amount"))
    page = Paginator(qs, PAGE).get_page(request.GET.get("page"))
    for p in page:
        p.remaining = max(p.amount - p.given, 0)
    return render(request, "finance/pledge_list.html", {
        "title": "Pledges", "page": page, "fy": fy, "years": years, "fy_label": fiscal.describe(fy, month),
        "pledged_total": agg["t"] or 0,
    })


@require("finance")
def pledge_edit(request, pk=None):
    pledge = get_object_or_404(Pledge, pk=pk) if pk else None
    initial = {}
    if pledge is None:
        initial["fiscal_year"] = fiscal.fiscal_year_of(timezone.localdate())
    form = PledgeForm(request.POST or None, instance=pledge or Pledge(), initial=initial)
    if request.method == "POST" and form.is_valid():
        saved = form.save()
        messages.success(request, f"Saved the pledge of {money(saved.amount)} to {saved.fund}.")
        return redirect(f"{_url('finance:pledges')}?fy={saved.fiscal_year}")
    return render(request, "finance/pledge_form.html", {"title": "Edit pledge" if pledge else "Add pledge", "form": form, "pledge": pledge})


@require("finance")
@require_POST
def pledge_delete(request, pk):
    pledge = get_object_or_404(Pledge, pk=pk)
    fy = pledge.fiscal_year
    pledge.delete()
    messages.success(request, "Pledge deleted.")
    return redirect(f"{_url('finance:pledges')}?fy={fy}")


def _url(name, *args):
    from django.urls import reverse

    return reverse(name, args=args)


# Giving history -------------------------------------------------------------

def _history(request, donor, payments, lines, kind):
    payments = payments.select_related("deposit", "person", "family").prefetch_related(
        Prefetch("lines", queryset=PaymentLine.objects.select_related("fund").order_by("pk"))
    ).order_by("-date", "-pk")
    page = Paginator(payments, PAGE).get_page(request.GET.get("page"))
    org = OrgSettings.load()
    return render(request, "finance/giving_history.html", {
        "title": f"Giving: {donor}", "donor": donor, "kind": kind, "page": page,
        "years": giving.by_year(lines), "all": giving.totals(lines), "here": profile(org.country),
        "official": org.country == "CA",
        "declarations": donor.gift_aid_declarations.all() if kind == "person" and org.country == "GB" else None,
    })


@require("finance")
def person_giving(request, pk):
    person = get_object_or_404(Person.objects.select_related("family"), pk=pk)
    ctx_lines = PaymentLine.objects.filter(payment__person=person)
    return _history(request, person, Payment.objects.filter(person=person), ctx_lines, "person")


@require("finance")
def family_giving(request, pk):
    family = get_object_or_404(Family, pk=pk)
    ctx_lines = PaymentLine.objects.filter(payment__family=family)
    return _history(request, family, Payment.objects.filter(family=family), ctx_lines, "family")


# Year-end statements -----------------------------------------------------------

def _statement_year(request):
    return _int(request.GET.get("year"), timezone.localdate().year - (1 if timezone.localdate().month < 7 else 0))


@require("finance")
def statement_list(request):
    year = _statement_year(request)
    org = OrgSettings.load()
    official = org.country == "CA"
    lines = receipts.receiptable_lines(year) if official else giving.lines_between(*giving.year_range(year))
    donors = receipts.status(year) if official else giving.donors(lines)
    page = Paginator(donors, PAGE).get_page(request.GET.get("page"))
    this_year = timezone.localdate().year
    return render(request, "finance/statement_list.html", {
        "title": "Official donation receipts" if official else "Year-end statements", "year": year, "page": page,
        "years": list(range(this_year, this_year - 8, -1)),
        "all": giving.totals(lines.exclude(payment__family__isnull=True, payment__person__isnull=True)),
        "donor_count": len(donors), "official": official, "here": profile(org.country),
        "to_issue": sum(1 for d in donors if not d["receipt"] or d["changed"]) if official else 0,
    })


def _pdf_response(data, filename):
    response = HttpResponse(data, content_type="application/pdf")
    response["Content-Disposition"] = f'attachment; filename="{filename}"'
    return response


@require("finance")
def statement_pdf(request, year, kind, pk):
    if kind not in {"family", "person"}:
        raise Http404
    org = OrgSettings.load()
    if org.country == "CA":
        receipt = receipts.current(year).get((kind, pk))
        if receipt is None:
            messages.error(request, f"No receipt has been issued to this {org.terms.giver.lower()} for {year} yet.")
            return redirect(f"{_url('finance:statements')}?year={year}")
        return _pdf_response(statements.render_receipts(org, [receipt]), f"receipt-{receipt.number:06d}.pdf")
    lines = giving.donor_lines(giving.lines_between(*giving.year_range(year)), kind, pk)
    donors = [d for d in giving.donors(lines) if d["kind"] == kind and d["pk"] == pk]
    if not donors:
        obj = get_object_or_404(Family if kind == "family" else Person, pk=pk)
        name = obj.name if kind == "family" else obj.full_name
        donors = [{"kind": kind, "pk": pk, "name": name, "sort": "", "total": giving.ZERO, "non_deductible": giving.ZERO,
                   "deductible": giving.ZERO, "gifts": 0}]
    data = statements.render_pdf(org, year, donors)
    return _pdf_response(data, f"giving-statement-{year}-{kind}-{pk}.pdf")


@require("finance")
def statements_all_pdf(request, year):
    org = OrgSettings.load()
    if org.country == "CA":
        issued = Receipt.objects.filter(year=year, cancelled=False).order_by("number")
        return _pdf_response(statements.render_receipts(org, issued), f"receipts-{year}.pdf")
    donors = giving.donors(giving.lines_between(*giving.year_range(year)))
    data = statements.render_pdf(org, year, donors)
    return _pdf_response(data, f"giving-statements-{year}.pdf")


# Official donation receipts (Canada) ------------------------------------------

@require("finance")
@require_POST
def receipts_issue(request, year):
    """Issue receipts to everyone without one for the year; with ?donor=kind-pk, reissue that one."""
    org = OrgSettings.load()
    if not org.tax_id or not org.address or not org.city:
        messages.error(request, "Add your address, city and charity registration number in Settings first. "
                                "A receipt isn't valid without them.")
        return redirect(f"{_url('finance:statements')}?year={year}")
    only = None
    kind, _, pk = request.POST.get("donor", "").partition("-")
    if kind in {"family", "person"} and pk.isdigit():
        only = {(kind, int(pk))}
    issued, skipped = receipts.issue(year, request.user, org, only=only)
    if issued:
        messages.success(request, f"Issued {len(issued)} receipt{'s' if len(issued) != 1 else ''}, "
                                  f"numbers {issued[0].number:06d} to {issued[-1].number:06d}.")
    elif not skipped:
        messages.info(request, "Every receipt is up to date.")
    if skipped:
        names = ", ".join(d["name"] for d in skipped[:5]) + (" and others" if len(skipped) > 5 else "")
        messages.warning(request, f"No receipt for {names}: add a home address first.")
    return redirect(f"{_url('finance:statements')}?year={year}")


@require("finance")
def receipt_pdf(request, number):
    """Any receipt by its number, including cancelled ones kept for the record."""
    receipt = get_object_or_404(Receipt, number=number)
    return _pdf_response(statements.render_receipts(OrgSettings.load(), [receipt]), f"receipt-{receipt.number:06d}.pdf")


# Gift Aid (United Kingdom) -----------------------------------------------------

def _tax_year_start(today):
    """6 April of the UK tax year `today` falls in."""
    return date(today.year if (today.month, today.day) >= (4, 6) else today.year - 1, 4, 6)


@require("finance")
def gift_aid(request):
    today = timezone.localdate()
    start = _parse_date(request.GET.get("start"), _tax_year_start(today) - timedelta(days=365 * 4))
    end = _parse_date(request.GET.get("end"), today)
    ready, problems = giftaid.review(start, end)
    total = sum((line.amount for line in ready), giving.ZERO)
    return render(request, "finance/gift_aid.html", {
        "title": "Gift Aid", "start": start, "end": end, "ready_count": len(ready), "ready_total": total,
        "ready_donors": len({line.payment.person_id for line in ready}), "tax": giving.m(total * giftaid.RATE),
        "problems": problems, "claims": GiftAidClaim.objects.annotate(n=Count("lines"))[:20],
        "declarations": GiftAidDeclaration.objects.filter(cancelled_on__isnull=True).values("person").distinct().count(),
    })


@require("finance")
@require_POST
def gift_aid_start(request):
    today = timezone.localdate()
    start = _parse_date(request.POST.get("start"), _tax_year_start(today))
    end = _parse_date(request.POST.get("end"), today)
    claim = giftaid.start_claim(start, end, request.user)
    if claim is None:
        messages.info(request, "No gifts are ready to claim between those dates.")
        return redirect("finance:gift_aid")
    messages.success(request, f"Started a claim for {money(claim.total)}. Download the schedule and attach it to your "
                              "claim on Charities Online.")
    return redirect(claim)


@require("finance")
def gift_aid_claim(request, pk):
    claim = get_object_or_404(GiftAidClaim, pk=pk)
    if request.method == "POST":
        if "delete" in request.POST:
            claim.delete()
            messages.success(request, "Claim deleted. Its gifts can go into another claim.")
            return redirect("finance:gift_aid")
        claim.note = request.POST.get("note", "")[:200]
        claim.save(update_fields=["note"])
        messages.success(request, "Saved.")
        return redirect(claim)
    rows = giftaid.schedule_rows(claim)
    return render(request, "finance/gift_aid_claim.html", {
        "title": str(claim), "claim": claim, "rows": rows, "header": giftaid.SCHEDULE_HEADER,
        "tax": giving.m(claim.total * giftaid.RATE), "too_many": len(rows) > giftaid.SCHEDULE_ROWS,
    })


@require("finance")
def gift_aid_schedule(request, pk):
    claim = get_object_or_404(GiftAidClaim, pk=pk)
    response = _csv_response(f"gift-aid-schedule-{claim.end:%Y%m%d}.csv")
    w = csvsafe.writer(response)
    w.writerow(giftaid.SCHEDULE_HEADER)
    w.writerows(giftaid.schedule_rows(claim))
    return response


@require("finance")
def gift_aid_declare(request, pk):
    """Record a person's Gift Aid declaration, or cancel one."""
    person = get_object_or_404(Person, pk=pk)
    if request.method == "POST" and request.POST.get("cancel", "").isdigit():
        decl = get_object_or_404(GiftAidDeclaration, pk=request.POST["cancel"], person=person)
        decl.cancelled_on = timezone.localdate()
        decl.save(update_fields=["cancelled_on"])
        messages.success(request, "Declaration cancelled from today. Earlier gifts stay covered.")
        return redirect("finance:person_giving", pk=person.pk)
    form = GiftAidDeclarationForm(request.POST or None, initial={"made_on": timezone.localdate()})
    if request.method == "POST" and form.is_valid():
        decl = form.save(commit=False)
        decl.person = person
        decl.save()
        messages.success(request, f"Recorded {person.full_name}'s Gift Aid declaration.")
        return redirect("finance:person_giving", pk=person.pk)
    return render(request, "finance/gift_aid_declare.html", {
        "title": f"Gift Aid declaration: {person.full_name}", "form": form, "person": person,
        "org_name": OrgSettings.load().name,
    })


@require("finance")
def statements_csv(request, year):
    donors = giving.donors(giving.lines_between(*giving.year_range(year)))
    families = Family.objects.in_bulk([d["pk"] for d in donors if d["kind"] == "family"])
    response = _csv_response(f"giving-totals-{year}.csv")
    w = csvsafe.writer(response)
    w.writerow(["donor", "kind", "id", "address", "city", "state", "zip", "gifts", "total", "not_deductible", "deductible"])
    for d in donors:
        fam = families.get(d["pk"]) if d["kind"] == "family" else None
        w.writerow([d["name"], d["kind"], d["pk"], fam.address1 if fam else "", fam.city if fam else "", fam.state if fam else "",
                    fam.zip_code if fam else "", d["gifts"], d["total"], d["non_deductible"], d["deductible"]])
    return response


# Reports ------------------------------------------------------------------

@require("finance")
def report_funds(request):
    today = timezone.localdate()
    month = fiscal.start_month()
    fy_start, _ = fiscal.fiscal_range(fiscal.fiscal_year_of(today, month), month)
    start = _parse_date(request.GET.get("start"), fy_start)
    end = _parse_date(request.GET.get("end"), today)
    if end < start:
        start, end = end, start
    lines = giving.lines_between(start, end + timedelta(days=1))
    funds = giving.by_fund(lines)
    months = [(m, [cells.get(f["fund_id"], giving.ZERO) for f in funds], t) for m, cells, t in giving.by_month(lines)]
    if request.GET.get("format") == "csv":
        response = _csv_response(f"giving-by-fund-{start}-{end}.csv")
        w = csvsafe.writer(response)
        w.writerow(["month"] + [f["name"] for f in funds] + ["total"])
        for m, cells, t in months:
            w.writerow([m.strftime("%Y-%m")] + cells + [t])
        w.writerow(["total"] + [f["total"] for f in funds] + [giving.totals(lines)["total"]])
        return response
    return render(request, "finance/report_funds.html", {
        "title": "Giving by fund", "start": start, "end": end, "funds": funds, "months": months, "totals": giving.totals(lines),
    })


@require("finance")
def report_lapsed(request):
    month = fiscal.start_month()
    this_fy = fiscal.fiscal_year_of(timezone.localdate(), month)
    last_fy = this_fy - 1
    last_lines = giving.lines_between(*fiscal.fiscal_range(last_fy, month))
    this_lines = giving.lines_between(*fiscal.fiscal_range(this_fy, month))
    current = giving.donor_keys(this_lines)
    lapsed = [d for d in giving.donors(last_lines) if (d["kind"], d["pk"]) not in current]
    lapsed.sort(key=lambda d: -d["total"])
    page = Paginator(lapsed, PAGE).get_page(request.GET.get("page"))
    return render(request, "finance/report_lapsed.html", {
        "title": "Gave last year, not yet this year", "page": page, "this_fy": this_fy, "last_fy": last_fy,
        "this_label": fiscal.describe(this_fy, month), "last_label": fiscal.describe(last_fy, month), "count": len(lapsed),
    })
