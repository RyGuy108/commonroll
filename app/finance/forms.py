import re
from datetime import date
from decimal import Decimal

from django import forms
from django.core.exceptions import ValidationError

from people.models import Family, Person

from .models import Deposit, Fund, GiftAidDeclaration, Payment, Pledge

MAX_LINES = 4


def _pk_from_label(label):
    """The type-ahead labels end in '· #123'; use that if the hidden id is empty."""
    m = re.search(r"#(\d+)\s*$", label or "")
    return int(m.group(1)) if m else None


class GiverMixin:
    """Adds giver_kind / giver_label / giver_id and resolves them to a person or family.

    Sets self.giver_person and self.giver_family after clean().
    """

    allow_anonymous = True

    def add_giver_fields(self, person=None, family=None, kind=None):
        from core.models import OrgSettings

        t = OrgSettings.load().terms
        kinds = [("person", t.person), ("family", t.household), ("anonymous", "Anonymous")]
        kinds = kinds if self.allow_anonymous else kinds[:2]
        if kind is None:
            kind = "person" if person else ("family" if family else ("anonymous" if self.allow_anonymous and self.instance.pk else "person"))
        label = ""
        if person:
            label = f"{person.full_name} · #{person.pk}"
        elif family:
            label = f"{family.name} · #{family.pk}"
        self.fields["giver_kind"] = forms.ChoiceField(choices=kinds, initial=kind, label="Given by",
                                                      widget=forms.Select(attrs={"data-giver-kind": ""}))
        self.fields["giver_label"] = forms.CharField(required=False, max_length=200, initial=label, label="Name",
                                                     widget=forms.TextInput(attrs={"autocomplete": "off", "list": "giver-options",
                                                                                   "placeholder": "Start typing a name"}))
        self.fields["giver_id"] = forms.IntegerField(required=False, widget=forms.HiddenInput(),
                                                     initial=(person or family).pk if (person or family) else None)

    @property
    def giver_kind_value(self):
        if self.is_bound:
            return self.data.get(self.add_prefix("giver_kind")) or "person"
        return self["giver_kind"].initial or "person"

    def clean_giver(self):
        cd = self.cleaned_data
        kind = cd.get("giver_kind")
        self.giver_person = self.giver_family = None
        if kind == "anonymous":
            return
        pk = cd.get("giver_id") or _pk_from_label(cd.get("giver_label"))
        model = Person if kind == "person" else Family
        obj = model.objects.filter(pk=pk).first() if pk else None
        if obj is None:
            word = "person" if kind == "person" else "family"
            extra = ", or choose Anonymous" if self.allow_anonymous else ""
            self.add_error("giver_label", f"Pick a {word} from the list{extra}.")
            return
        if kind == "person":
            self.giver_person = obj
        else:
            self.giver_family = obj


class PaymentForm(GiverMixin, forms.ModelForm):
    class Meta:
        model = Payment
        fields = ["date", "method", "check_number", "comment"]
        widgets = {
            "date": forms.DateInput(attrs={"type": "date"}, format="%Y-%m-%d"),
            "check_number": forms.TextInput(attrs={"autocomplete": "off", "inputmode": "numeric"}),
            "comment": forms.TextInput(attrs={"autocomplete": "off"}),
            "method": forms.Select(attrs={"data-method": ""}),
        }
        labels = {"check_number": "Check number"}

    def __init__(self, *args, kind=None, **kwargs):
        super().__init__(*args, **kwargs)
        inst = self.instance
        self.add_giver_fields(
            person=inst.person if inst.person_id else None,
            family=inst.family if (inst.family_id and not inst.person_id) else None,
            kind=kind,
        )
        self.fields["check_number"].help_text = "Needed for checks."

    def clean(self):
        cleaned = super().clean()
        self.clean_giver()
        # Set the giver before the model's own checks run. A person's family is
        # filled in by Payment.save().
        self.instance.person = self.giver_person
        self.instance.family = self.giver_family
        if cleaned.get("method") != "check":
            cleaned["check_number"] = (cleaned.get("check_number") or "").strip()
        return cleaned


class MoneyField(forms.DecimalField):
    """An amount as people write it: digits with up to two decimals. "1e3" is a typo here, not a thousand."""

    def to_python(self, value):
        if isinstance(value, str) and ("e" in value.lower() or "_" in value):
            raise forms.ValidationError("Enter an amount like 25.00.")
        return super().to_python(value)


class LineForm(forms.Form):
    fund = forms.ModelChoiceField(queryset=Fund.objects.none(), required=False, empty_label="Fund")
    amount = MoneyField(max_digits=10, decimal_places=2, required=False,
                                widget=forms.NumberInput(attrs={"step": "0.01", "min": "0", "inputmode": "decimal", "placeholder": "0.00"}))
    non_deductible = MoneyField(max_digits=10, decimal_places=2, required=False, min_value=Decimal("0"),
                                        label="Not deductible",
                                        widget=forms.NumberInput(attrs={"step": "0.01", "min": "0", "inputmode": "decimal", "placeholder": "0.00"}))

    def __init__(self, *args, funds=None, fund_choices=None, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["fund"].queryset = funds if funds is not None else Fund.objects.filter(active=True)
        if fund_choices is not None:
            # Four rows share one list, so the funds are read once per page.
            self.fields["fund"].choices = fund_choices

    def clean(self):
        cd = super().clean()
        amount, fund, nd = cd.get("amount"), cd.get("fund"), cd.get("non_deductible")
        if amount is None:
            if nd:
                self.add_error("amount", "Enter the amount.")
            return cd
        if amount <= 0:
            self.add_error("amount", "Amount must be more than zero.")
        if fund is None:
            self.add_error("fund", "Pick a fund.")
        if nd is not None and nd > amount:
            self.add_error("non_deductible", "Can't be more than the amount.")
        return cd

    @property
    def used(self):
        return self.cleaned_data.get("amount") is not None


class BaseLineFormSet(forms.BaseFormSet):
    def clean(self):
        if any(self.errors):
            return
        self.lines = []
        for form in self.forms:
            if not form.used:
                continue
            cd = form.cleaned_data
            nd = cd.get("non_deductible")
            if nd is None:
                # A fund that isn't tax-deductible makes the whole gift not deductible
                # unless the volunteer typed another amount.
                nd = Decimal("0") if cd["fund"].deductible else cd["amount"]
            self.lines.append((cd["fund"], cd["amount"], nd))
        if not self.lines:
            raise ValidationError("Enter an amount.")

    @property
    def total(self):
        return sum((amt for _, amt, _ in getattr(self, "lines", [])), Decimal("0"))


LineFormSet = forms.formset_factory(LineForm, formset=BaseLineFormSet, extra=0, max_num=MAX_LINES, absolute_max=MAX_LINES)


def line_formset(data=None, lines=None, funds=None):
    """Always four rows; `lines` is a list of dicts with fund/amount/non_deductible."""
    initial = list(lines or [])[:MAX_LINES]
    initial += [{} for _ in range(MAX_LINES - len(initial))]
    if funds is None:
        funds = Fund.objects.filter(active=True)
    choices = [("", "Fund")] + [(f.pk, f.name) for f in funds]
    return LineFormSet(data, prefix="line", initial=initial, form_kwargs={"funds": funds, "fund_choices": choices})


class FundForm(forms.ModelForm):
    class Meta:
        model = Fund
        fields = ["name", "description", "deductible", "active", "order"]
        labels = {"deductible": "Tax-deductible", "order": "Order in lists"}


class DepositForm(forms.ModelForm):
    class Meta:
        model = Deposit
        fields = ["date", "kind", "comment"]
        widgets = {"date": forms.DateInput(attrs={"type": "date"}, format="%Y-%m-%d")}
        labels = {"kind": "Type"}


class PledgeForm(GiverMixin, forms.ModelForm):
    allow_anonymous = False

    class Meta:
        model = Pledge
        fields = ["fund", "fiscal_year", "amount", "frequency", "comment"]
        labels = {"fiscal_year": "Fiscal year", "amount": "Amount for the year"}

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        inst = self.instance
        self.add_giver_fields(person=inst.person if inst.person_id else None,
                              family=inst.family if (inst.family_id and not inst.person_id) else None)
        qs = Fund.objects.filter(active=True)
        if inst.fund_id:
            qs = Fund.objects.filter(active=True) | Fund.objects.filter(pk=inst.fund_id)
        self.fields["fund"].queryset = qs.distinct()

    def clean_amount(self):
        amount = self.cleaned_data["amount"]
        if amount is not None and amount <= 0:
            raise ValidationError("Amount must be more than zero.")
        return amount

    def clean_fiscal_year(self):
        fy = self.cleaned_data["fiscal_year"]
        if fy and not (2000 <= fy <= date.today().year + 10):
            raise ValidationError("Enter a year like 2027.")
        return fy

    def clean(self):
        cleaned = super().clean()
        self.clean_giver()
        self.instance.person = self.giver_person
        self.instance.family = self.giver_family
        return cleaned

    def _post_clean(self):
        # Pledge.clean() asks for a giver; clean_giver() already reported that on the name box.
        if self.has_error("giver_label"):
            return
        super()._post_clean()


class GiftAidDeclarationForm(forms.ModelForm):
    class Meta:
        model = GiftAidDeclaration
        fields = ["made_on", "covers", "method", "note"]
        widgets = {"made_on": forms.DateInput(attrs={"type": "date"}), "covers": forms.RadioSelect}
