"""Contact import screens: upload a CSV, review every row, then import or discard."""
from django import forms
from django.contrib import messages
from django.shortcuts import get_object_or_404, redirect, render

from accounts.roles import require
from core.choices import STATUS, default_status
from core.choices import label as choice_label
from core.audit import record

from . import importer
from .models import ImportBatch

MAX_BYTES = 5 * 1024 * 1024


class UploadForm(forms.Form):
    file = forms.FileField(label="CSV file", help_text="Exported from the email list, Google Sheets or a WhatsApp roster.")
    source = forms.ChoiceField(choices=importer.SOURCES, label="Where it came from")

    def clean_file(self):
        f = self.cleaned_data["file"]
        if f.size > MAX_BYTES:
            raise forms.ValidationError("That file is over 5 MB. Split it into smaller files.")
        if not f.name.lower().endswith((".csv", ".txt", ".tsv")):
            raise forms.ValidationError("Upload a .csv file. In Google Sheets: File, Download, Comma-separated values.")
        return f


@require("import_people")
def upload(request):
    form = UploadForm(request.POST or None, request.FILES or None)
    if request.method == "POST" and form.is_valid():
        f = form.cleaned_data["file"]
        try:
            rows, ignored = importer.parse(f.read(), form.cleaned_data["source"])
        except importer.ImportError_ as e:
            form.add_error("file", str(e))
        else:
            rows = importer.match_existing(rows)
            batch = ImportBatch.objects.create(
                uploaded_by=request.user,
                filename=f.name[:200],
                source=form.cleaned_data["source"],
                rows=rows,
                result={"ignored_columns": ignored},
            )
            return redirect("people:import_review", pk=batch.pk)
    batches = ImportBatch.objects.select_related("uploaded_by").only(
        "id", "filename", "source", "state", "uploaded_at", "uploaded_by__username", "result"
    )[:20]
    return render(request, "people/import_upload.html", {"title": "Import contacts", "form": form, "batches": batches})


def _summary(rows):
    out = {"new": 0, "update": 0, "skip": 0, "flagged": 0, "email_yes": 0, "text_yes": 0}
    for r in rows:
        out[r["action"]] = out.get(r["action"], 0) + 1
        out["flagged"] += bool(r["flags"])
        out["email_yes"] += r["email_consent"] == "yes"
        out["text_yes"] += r["text_consent"] == "yes"
    return out


@require("import_people")
def review(request, pk):
    batch = get_object_or_404(ImportBatch, pk=pk)
    if request.method == "POST":
        if batch.state != "review":
            messages.error(request, "This file was already imported or discarded.")
            return redirect("people:import_review", pk=batch.pk)
        if request.POST.get("action") == "discard":
            batch.state = "discarded"
            batch.save(update_fields=["state"])
            record("event", batch, summary=f"Import of {batch.filename} discarded")
            messages.success(request, "Discarded. Nothing was saved to people.")
            return redirect("people:import")
        if request.POST.get("action") == "commit":
            choices = {}
            for r in batch.rows:
                value = request.POST.get(f"row-{r['i']}")
                if value in ("new", "update", "skip"):
                    choices[r["i"]] = value
            counts = importer.commit(batch, choices)
            record("event", batch, summary=f"Imported {batch.filename}", changes={"result": counts})
            messages.success(
                request,
                f"Imported: {counts['created']} new, {counts['updated']} updated, {counts['unchanged']} already up to date, "
                f"{counts['skipped']} skipped.",
            )
            return redirect("people:import_review", pk=batch.pk)
    rows = batch.rows
    show = request.GET.get("show", "")
    shown = [r for r in rows if (show != "flagged" or r["flags"]) and (show not in ("new", "update", "skip") or r["action"] == show)]
    for r in rows:
        r["choices"] = importer.allowed_actions(r)
    return render(
        request,
        "people/import_review.html",
        {
            "title": f"Import {batch.filename}",
            "batch": batch,
            "rows": rows,
            "shown_ids": {r["i"] for r in shown},
            "show": show,
            "summary": _summary(rows),
            "source_label": dict(importer.SOURCES).get(batch.source, batch.source),
            "labels": {"new": "Add as new", "update": "Update match", "skip": "Skip"},
            "new_status": choice_label(STATUS, default_status()),
        },
    )
