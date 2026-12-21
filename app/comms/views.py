from django.contrib import messages
from django.core.paginator import Paginator
from django.db.models import Count, Q
from django.shortcuts import get_object_or_404, redirect, render

from accounts.roles import require

from .forms import ComposeForm
from .models import EmailMessage
from .sending import audience_people, body_with_footer, send, split_audience

SKIPPED_SHOWN = 300


@require("email")
def compose(request):
    initial = {}
    if request.GET.get("group", "").isdigit():
        initial = {"audience": "group", "group": request.GET["group"]}
    form = ComposeForm(request.POST or None, initial=initial)
    if request.method == "POST" and request.POST.get("action") != "edit" and form.is_valid():
        cd = form.cleaned_data
        people, label = audience_people(cd["audience"], group=cd.get("group"), status=cd.get("status"))
        recipients, skipped = split_audience(people)
        if request.POST.get("action") == "send":
            if not recipients:
                messages.error(request, "No one in that audience can receive email, so nothing was sent.")
            else:
                message = send(cd["subject"], cd["body"], label, recipients, request.user)
                failed = message.recipients.filter(status="failed").count()
                sent = len(recipients) - failed
                text = f"Sent to {sent} {'person' if sent == 1 else 'people'}."
                if failed:
                    messages.warning(request, f"{text} {failed} could not be sent; see the list below.")
                else:
                    messages.success(request, text)
                return redirect("comms:detail", pk=message.pk)
        reasons = {}
        for _, reason in skipped:
            key = "Same address as someone else" if reason.startswith("Same address") else reason
            reasons[key] = reasons.get(key, 0) + 1
        return render(
            request,
            "comms/preview.html",
            {
                "title": "Check before sending",
                "form": form,
                "label": label,
                "recipients": recipients,
                "skipped": skipped[:SKIPPED_SHOWN],
                "skipped_more": max(0, len(skipped) - SKIPPED_SHOWN),
                "skipped_count": len(skipped),
                "reasons": sorted(reasons.items()),
                "full_body": body_with_footer(cd["body"]),
            },
        )
    return render(request, "comms/compose.html", {"title": "Email", "form": form})


@require("email")
def history(request):
    qs = EmailMessage.objects.select_related("sent_by").order_by("-sent_at", "-pk").annotate(
        sent=Count("recipients", filter=Q(recipients__status="sent")),
        failed=Count("recipients", filter=Q(recipients__status="failed")),
    )
    page = Paginator(qs, 50).get_page(request.GET.get("page"))
    return render(request, "comms/history.html", {"title": "Sent email", "page": page})


@require("email")
def detail(request, pk):
    message = get_object_or_404(EmailMessage.objects.select_related("sent_by"), pk=pk)
    recipients = message.recipients.select_related("person").order_by("status", "address")
    page = Paginator(recipients, 50).get_page(request.GET.get("page"))
    counts = {row["status"]: row["n"] for row in message.recipients.values("status").annotate(n=Count("id"))}
    return render(
        request,
        "comms/detail.html",
        {"title": message.subject, "m": message, "page": page, "sent": counts.get("sent", 0), "failed": counts.get("failed", 0)},
    )
