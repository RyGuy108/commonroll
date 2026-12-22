"""Staff accounts screen for admins: roles, two-factor resets and temporary passwords."""
from django import forms
from django.contrib import messages
from django.contrib.auth.models import Group, User
from django.contrib.auth.password_validation import validate_password
from django.core.paginator import Paginator
from django.db import transaction
from django.shortcuts import get_object_or_404, redirect, render
from django.utils.html import format_html
from django.views.decorators.http import require_POST

from core.audit import record

from .models import StaffProfile, profile_for
from .roles import ADMIN, ROLES, require, role_help

def role_choices():
    text = role_help()
    return [(r, format_html("{} <span class='help'>{}</span>", r, text[r])) for r in ROLES]


class StaffForm(forms.ModelForm):
    roles = forms.MultipleChoiceField(
        choices=role_choices, widget=forms.CheckboxSelectMultiple, required=False,
        help_text="With no role ticked the account can sign in but open nothing.",
    )

    class Meta:
        model = User
        fields = ["username", "first_name", "last_name", "email", "is_active"]
        labels = {"is_active": "Can sign in"}
        help_texts = {"username": "Letters, digits and @ . + - _ only.", "is_active": "Untick to stop this account signing in. Its history stays."}

    def __init__(self, *args, editor=None, **kwargs):
        super().__init__(*args, **kwargs)
        self.editor = editor
        self.fields["email"].required = True
        if self.instance.pk:
            self.fields["username"].disabled = True
            self.initial["roles"] = list(self.instance.groups.filter(name__in=ROLES).values_list("name", flat=True))

    def clean_email(self):
        return self.cleaned_data["email"].strip().lower()

    def clean(self):
        cd = super().clean()
        if self.instance.pk and self.editor and self.instance.pk == self.editor.pk:
            if ADMIN not in (cd.get("roles") or []) and not self.instance.is_superuser:
                self.add_error("roles", "You can't take the Admin role off your own account. Ask another admin.")
            if not cd.get("is_active"):
                self.add_error("is_active", "You can't turn off your own account.")
        return cd

    def save_roles(self, user):
        wanted = set(self.cleaned_data.get("roles") or [])
        keep = [g for g in user.groups.all() if g.name not in ROLES]
        groups = [Group.objects.get_or_create(name=r)[0] for r in ROLES if r in wanted]
        user.groups.set(keep + groups)


class NewStaffForm(StaffForm):
    password = forms.CharField(
        label="Temporary password",
        widget=forms.PasswordInput(attrs={"autocomplete": "new-password"}),
        help_text="Give it to them in person or by phone. They choose their own the first time they sign in.",
    )

    def clean(self):
        cd = super().clean()
        if cd.get("password"):
            probe = User(username=cd.get("username") or "", email=cd.get("email") or "",
                         first_name=cd.get("first_name") or "", last_name=cd.get("last_name") or "")
            try:
                validate_password(cd["password"], probe)
            except forms.ValidationError as e:
                self.add_error("password", e)
        return cd


class TempPasswordForm(forms.Form):
    password = forms.CharField(
        label="New temporary password",
        widget=forms.PasswordInput(attrs={"autocomplete": "new-password"}),
        help_text="They have to choose their own the next time they sign in.",
    )

    def __init__(self, *args, user=None, **kwargs):
        super().__init__(*args, **kwargs)
        self.user = user

    def clean_password(self):
        value = self.cleaned_data["password"]
        validate_password(value, self.user)
        return value


def _roles_text(user):
    return ", ".join(sorted(g.name for g in user.groups.all() if g.name in ROLES)) or "none"


@require("admin")
def staff_list(request):
    show = request.GET.get("show", "")
    qs = User.objects.select_related("staff").prefetch_related("groups").order_by("-is_active", "username")
    if show != "all":
        qs = qs.filter(is_active=True)
    page = Paginator(qs, 50).get_page(request.GET.get("page"))
    return render(request, "accounts/staff_list.html", {"title": "Staff accounts", "page": page, "show": show})


@require("admin")
def staff_add(request):
    form = NewStaffForm(request.POST or None, editor=request.user, initial={"is_active": True})
    if request.method == "POST" and form.is_valid():
        with transaction.atomic():
            user = form.save(commit=False)
            user.set_password(form.cleaned_data["password"])
            user.save()
            form.save_roles(user)
            profile = profile_for(user)
            profile.must_change_password = True
            profile.save(update_fields=["must_change_password"])
            record("event", user, summary=f"Staff account {user.username} made with roles: {_roles_text(user)}")
        messages.success(request, f"Made {user.username}. They choose their own password and set up two-factor sign-in the first time.")
        return redirect("accounts:staff_edit", pk=user.pk)
    return render(request, "accounts/staff_form.html", {"title": "Add a staff account", "form": form})


@require("admin")
def staff_edit(request, pk):
    user = get_object_or_404(User.objects.select_related("staff"), pk=pk)
    before = _roles_text(user), user.is_active
    form = StaffForm(request.POST or None, instance=user, editor=request.user)
    if request.method == "POST" and form.is_valid():
        with transaction.atomic():
            user = form.save()
            form.save_roles(user)
            after = _roles_text(user), user.is_active
            changes = {}
            if before[0] != after[0]:
                changes["roles"] = [before[0], after[0]]
            if before[1] != after[1]:
                changes["can sign in"] = [before[1], after[1]]
            if changes or form.changed_data:
                record("update", user, summary=f"Staff account {user.username} changed", changes=changes)
        messages.success(request, f"Saved {user.username}.")
        return redirect("accounts:staff_list")
    profile = StaffProfile.objects.filter(user=user).first()
    return render(
        request,
        "accounts/staff_form.html",
        {"title": f"Staff account: {user.username}", "form": form, "staff_user": user, "profile": profile,
         "password_form": TempPasswordForm(user=user), "is_self": user.pk == request.user.pk},
    )


@require("admin")
@require_POST
def staff_reset_2fa(request, pk):
    user = get_object_or_404(User, pk=pk)
    profile = profile_for(user)
    profile.totp_secret = ""
    profile.totp_confirmed = False
    profile.totp_last_step = 0
    profile.recovery_hashes = []
    profile.save(update_fields=["totp_secret", "totp_confirmed", "totp_last_step", "recovery_hashes"])
    record("event", user, summary=f"Two-factor sign-in reset for {user.username}")
    messages.success(request, f"Two-factor sign-in reset. {user.username} sets it up again at their next sign-in.")
    return redirect("accounts:staff_edit", pk=user.pk)


@require("admin")
def staff_set_password(request, pk):
    user = get_object_or_404(User, pk=pk)
    if user.pk == request.user.pk:
        messages.error(request, "Change your own password from My account.")
        return redirect("accounts:password_change")
    form = TempPasswordForm(request.POST or None, user=user)
    if request.method == "POST" and form.is_valid():
        user.set_password(form.cleaned_data["password"])
        user.save(update_fields=["password"])
        profile = profile_for(user)
        profile.must_change_password = True
        profile.save(update_fields=["must_change_password"])
        record("event", user, summary=f"Temporary password set for {user.username}")
        messages.success(request, f"Temporary password set. {user.username} is signed out everywhere and must choose a new one.")
        return redirect("accounts:staff_edit", pk=user.pk)
    if request.method == "POST":
        messages.error(request, "Password not set: " + " ".join(form.errors.get("password", [])))
        return redirect("accounts:staff_edit", pk=user.pk)
    return redirect("accounts:staff_edit", pk=user.pk)
