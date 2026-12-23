"""Broad checks over every page: who can open it, what odd input does to it,
what each section and country changes, and whether a screen reader can use it."""
import csv
import io
import re
from datetime import date
from decimal import Decimal as D
from html.parser import HTMLParser

from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import NoReverseMatch, get_resolver, reverse

from accounts.roles import ADMIN, CRM, EVENTS, FINANCE, VIEWER
from events.models import Event, EventType
from finance.models import Deposit, Fund, Payment, PaymentLine, Pledge
from groups.models import Group, Membership
from people.models import Family, Note, Person

from . import csvsafe, sections
from .models import Choice, OrgSettings
from .presets import COUNTRIES
from .testing import all_pages, make_user, page_objects, run_setup, sign_in

OK = {200, 302, 403, 404, 405}
OPEN = ("/accounts/login", "/accounts/password-reset", "/accounts/reset", "/healthz", "/logo", "/give/", "/api/", "/setup/")
SCRIPT = "<script>alert(1)</script>"
NASTY = [SCRIPT, '"><img src=x onerror=1>', "O'Neil & <b>Sons", "😀 مرحبا שלום", "x" * 300, "  spaced  ", "{{ 7|add:7 }}", "%s %(x)s"]
FORMULAS = ['=HYPERLINK("http://x","y")', "+SUM(1)", "-cmd|x", "@SUM(A1)"]


def fit(model, **values):
    """Keyword arguments for `model` with each text cut to its field's length, as a form would enforce."""
    return {name: (v[:model._meta.get_field(name).max_length or len(v)] if isinstance(v, str) else v) for name, v in values.items()}


class Seeded(TestCase):
    """A small organization with every kind of record, made once for the class."""

    @classmethod
    def setUpTestData(cls):
        cls.admin = make_user("admin", ADMIN)
        org = OrgSettings.load()
        org.sections_on = ["memberships"]
        org.save()
        call_command("seed_demo", families=4, verbosity=0, stdout=io.StringIO())
        from memberships.models import Level, Term

        level = Level.objects.create(name="Individual", dues=40)
        Term.objects.create(person=Person.objects.first(), level=level, starts_on=date.today(), ends_on=date.today(), dues=40)

    def pages(self):
        sign_in(self.client, self.admin)
        return all_pages()


def post_only_urls():
    """Addresses of the endpoints that only take POST, with whatever objects are on file."""
    objects, out = page_objects(), []

    def walk(patterns, prefix=""):
        for p in patterns:
            if hasattr(p, "url_patterns"):
                if p.app_name != "admin":
                    walk(p.url_patterns, f"{p.app_name}:" if p.app_name else prefix)
            elif p.name and "<" in str(p.pattern) and prefix not in {"give:", "api:"}:
                name = f"{prefix}{p.name}"
                for kwargs in ({"pk": 1}, {"pk": 1, "year": 2026}, {"year": 2026}, objects.get(name, {})):
                    try:
                        out.append(reverse(name, kwargs=kwargs))
                        break
                    except NoReverseMatch:
                        continue

    walk(get_resolver().url_patterns)
    return out


class AccessTests(Seeded):
    def test_signed_out_people_see_nothing(self):
        pages = self.pages() + [("post", u) for u in post_only_urls()]
        self.client.logout()
        for name, url in pages:
            if url.startswith(OPEN):
                continue
            for method in (self.client.get, self.client.post):
                r = method(url)
                with self.subTest(page=name, url=url):
                    self.assertEqual(r.status_code, 302)
                    self.assertIn("/accounts/login", r["Location"])

    def test_every_role_gets_an_answer_and_only_its_own_pages(self):
        pages = self.pages()
        for role in (ADMIN, CRM, EVENTS, FINANCE, VIEWER):
            user = make_user(f"u-{role}", role)
            sign_in(self.client, user)
            off = sections.off_keys()
            for name, url in pages:
                app, _, url_name = name.partition(":")
                status = self.client.get(url).status_code
                with self.subTest(role=role, page=name):
                    self.assertIn(status, OK)
                    if any(k in off for k in sections.section_for(app, url_name)):
                        self.assertEqual(status, 404)  # another country's pages
                    elif app == "finance" and role not in (ADMIN, FINANCE):
                        self.assertEqual(status, 403)
                    elif app in {"api_admin", "memberships"} or name.startswith("accounts:staff") or name in {
                            "core:admin_home", "core:settings", "core:audit_log", "core:lists", "core:custom_fields"}:
                        allowed = {ADMIN} | ({CRM, FINANCE} if app == "memberships" else set())
                        self.assertEqual(status == 403, role not in allowed, f"{name} for {role}: {status}")

    def test_a_viewer_can_look_but_not_change(self):
        """Roles grant changes. Viewer grants none: it reads people, groups, events and reports."""
        from .models import AuditLog

        pages = self.pages() + [("post", u) for u in post_only_urls()]
        sign_in(self.client, make_user("viewer"))
        self.assertEqual(self.client.get(reverse("people:list")).status_code, 200)
        self.assertEqual(self.client.get(reverse("reports:directory")).status_code, 200)
        before = AuditLog.objects.count()
        for name, url in pages:
            if url.startswith(("/accounts/", "/healthz", "/logo", "/give/", "/api/")):
                continue
            with self.subTest(page=name, url=url):
                self.assertIn(self.client.post(url, {"first_name": "Changed", "name": "Changed"}).status_code, OK)
                if url.startswith(("/finance/", "/admin/", "/memberships/", "/comms/")):
                    self.assertIn(self.client.get(url).status_code, {403, 404})
        # Every change to a record is written to the audit log, so no new entries means nothing changed.
        self.assertEqual(AuditLog.objects.count(), before)

    def test_an_account_with_no_role_sees_nothing(self):
        pages = self.pages()
        sign_in(self.client, make_user("norole", role=None))
        for name, url in pages:
            if url.startswith(OPEN) or url.startswith("/accounts/"):
                continue
            r = self.client.get(url)
            with self.subTest(page=name):
                self.assertEqual(r.status_code, 403)
        self.assertContains(self.client.get("/"), "been given a role", status_code=403)
        self.assertEqual(self.client.get(reverse("accounts:me")).status_code, 200)  # it can still manage its own sign-in

    @override_settings(REQUIRE_2FA=True)
    def test_second_factor_is_needed(self):
        self.client.force_login(self.admin)
        session = self.client.session
        session["password_ok"] = True
        session.save()
        for url in ["/", reverse("people:list"), reverse("finance:home"), reverse("core:settings"), reverse("reports:people_csv")]:
            r = self.client.get(url)
            self.assertEqual(r.status_code, 302, url)
            self.assertIn("/accounts/2fa", r["Location"])

    def test_setup_cannot_be_reused(self):
        self.assertEqual(self.client.get(reverse("core:setup")).status_code, 404)
        self.assertEqual(run_setup(self.client, username="intruder").status_code, 404)
        self.assertFalse(User.objects.filter(username="intruder").exists())


class OddInputTests(Seeded):
    @classmethod
    def setUpTestData(cls):
        super().setUpTestData()
        fund = Fund.objects.first()
        dep = Deposit.objects.create(date=date.today(), comment=SCRIPT)
        for i, text in enumerate(NASTY + FORMULAS):
            fam = Family.objects.create(**fit(Family, name=text, address1=text, city=text, email="a@example.org"))
            p = Person.objects.create(family=fam, birth_month=date.today().month, birth_day=3, **fit(
                Person, first_name=text, last_name=text, spiritual_name=text, contact_source=text, mobile="512-555-0100"))
            Note.objects.create(person=p, text=text)
            g = Group.objects.create(**fit(Group, name=f"{i} {text}", description=text, roles=text))
            Membership.objects.create(group=g, person=p, **fit(Membership, role=text))
            Event.objects.create(starts_at=dep.created_at, event_type=EventType.objects.create(**fit(EventType, name=f"{i} {text}")),
                                 **fit(Event, title=text, location=text))
            pay = Payment.objects.create(deposit=dep, date=dep.date, person=p, family=fam, **fit(Payment, comment=text, check_number=text))
            PaymentLine.objects.create(payment=pay, fund=fund, amount=D("10.00"), non_deductible=D("1.00"))
            Pledge.objects.create(person=p, family=fam, fund=fund, fiscal_year=date.today().year, amount=D("10"))
            Fund.objects.create(**fit(Fund, name=f"{i} {text}", description=text))
            Choice.objects.create(list="status", key=f"odd-{i}", order=50 + i, **fit(Choice, label=text))
        org = OrgSettings.load()
        org.name, org.statement_note = SCRIPT, '<b>bold & "quoted"'
        org.term_people = SCRIPT[:OrgSettings._meta.get_field("term_people").max_length]
        org.save()

    def test_no_page_breaks_or_runs_typed_text(self):
        for name, url in self.pages():
            r = self.client.get(url)
            with self.subTest(page=name):
                self.assertIn(r.status_code, OK)
                if r.status_code == 200 and r["Content-Type"].startswith("text/html"):
                    body = r.content.decode()
                    self.assertNotIn(SCRIPT, body)
                    self.assertNotIn('"><img src=x', body)
                    self.assertNotIn("<b>Sons", body)
                    self.assertNotIn("alert(1)</script>", re.sub(r"&lt;script&gt;alert\(1\)&lt;/script&gt;", "", body))

    def test_a_nul_byte_in_the_address_is_refused(self):
        sign_in(self.client, self.admin)
        for url in ["/people/?q=%00", "/people/suggest/?q=a%00b", "/groups/?q=%00", "/finance/statements/?year=%00",
                    "/reports/people.csv?status=%00", "/admin/audit/?model=%00"]:
            self.assertEqual(self.client.get(url).status_code, 400, url)

    def test_search_takes_anything_else(self):
        sign_in(self.client, self.admin)
        for q in ["%", "_", "\\", "' OR 1=1 --", "a" * 2000, "😀", "(", "*", "%25%27", "<script>"]:
            for url in ["/people/", "/people/suggest/", "/people/families/", "/groups/", "/events/"]:
                with self.subTest(q=q[:12], url=url):
                    self.assertIn(self.client.get(url, {"q": q}).status_code, (200, 302))

    def test_statements_and_slips_print(self):
        year = date.today().year
        fam = Family.objects.filter(name=SCRIPT).first()
        for url in [reverse("finance:statements_pdf", args=[year]), reverse("finance:statement_pdf", args=[year, "family", fam.pk]),
                    reverse("finance:deposit_slip", args=[Deposit.objects.filter(comment=SCRIPT).first().pk])]:
            r = self.client_get(url)
            self.assertEqual(r.status_code, 200, url)

    def client_get(self, url):
        sign_in(self.client, self.admin)
        return self.client.get(url)

    def test_exports_cannot_run_formulas(self):
        self.assertEqual([csvsafe.safe(v) for v in ["=1+1", "+1 (512) 555-0100", "-12.50", -5, "@x", "plain", "", None]],
                         ["'=1+1", "+1 (512) 555-0100", "-12.50", -5, "'@x", "plain", "", None])
        seen = 0
        for name, url in self.pages() + [("memberships csv", reverse("memberships:list") + "?view=all&format=csv")]:
            r = self.client.get(url)
            if r.status_code != 200 or not r["Content-Type"].startswith("text/csv"):
                continue
            seen += 1
            for row in csv.reader(io.StringIO(r.content.decode().lstrip("\ufeff"))):
                for cell in row:
                    with self.subTest(export=name, cell=cell[:40]):
                        self.assertFalse(cell.startswith(("=", "@")) or (cell.startswith(("+", "-")) and re.search(r"[A-Za-z|(]", cell)))
        self.assertGreaterEqual(seen, 6)


class SectionSweepTests(Seeded):
    def test_each_section_off_and_all_off(self):
        pages = self.pages()
        keys = [s.key for s in sections.all_sections()]
        for off in [[k] for k in keys] + [keys]:
            org = OrgSettings.load()
            sections.store(org, [k for k in keys if k not in off])
            org.save()
            closed_keys = sections.off_keys()
            for name, url in pages:
                app, _, url_name = name.partition(":")
                closed = any(k in closed_keys for k in sections.section_for(app, url_name))
                for method in (self.client.get, self.client.post) if closed else (self.client.get,):
                    status = method(url).status_code
                    with self.subTest(off=off, page=name):
                        self.assertEqual(status, 404) if closed else self.assertIn(status, OK)


class CountrySweepTests(Seeded):
    def test_every_country_shows_and_prints(self):
        sign_in(self.client, self.admin)
        year = date.today().year
        fam = Payment.objects.exclude(family=None).first().family
        when = Deposit.objects.order_by("-date").first().date
        for code, _ in COUNTRIES:
            org = OrgSettings.load()
            org.country, org.tax_id, org.address, org.city = code, "12345", "1 Main St", "Riverton"
            org.save()
            with self.subTest(country=code):
                r = self.client.get(reverse("finance:deposits"))
                expected = f"{when:%b} {when.day}, {when.year}" if code in {"US", "CA"} else f"{when.day} {when:%b} {when.year}"
                self.assertContains(r, expected)
                self.assertEqual(self.client.get(reverse("finance:statements")).status_code, 200)
                if code == "CA":
                    self.client.post(reverse("finance:receipts_issue", args=[year]))
                r = self.client.get(reverse("finance:statement_pdf", args=[year, "family", fam.pk]))
                self.assertEqual((r.status_code, r.content[:4]), (200, b"%PDF"))
                self.assertEqual(self.client.get(reverse("people:edit_family", args=[fam.pk])).status_code, 200)


class Outline(HTMLParser):
    """Collects what the accessibility checks need from one page."""

    def __init__(self):
        super().__init__()
        self.lang, self.h1, self.problems = None, 0, []
        self.label_for, self.controls, self.in_label = set(), [], 0

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "html":
            self.lang = a.get("lang")
        elif tag == "h1":
            self.h1 += 1
        elif tag == "img" and "alt" not in a:
            self.problems.append(f"img without alt: {a.get('src')}")
        elif tag == "label":
            self.in_label += 1
            if a.get("for"):
                self.label_for.add(a["for"])
        elif tag in {"input", "select", "textarea"}:
            if tag == "input" and a.get("type") in {"hidden", "submit", "button", "image", "reset"}:
                return
            self.controls.append((a.get("id"), a.get("name"), bool(self.in_label or a.get("aria-label") or a.get("aria-labelledby") or a.get("title"))))

    def handle_endtag(self, tag):
        if tag == "label":
            self.in_label = max(0, self.in_label - 1)

    def unlabelled(self):
        return [name or ident for ident, name, labelled in self.controls if not labelled and ident not in self.label_for]


class AccessibilityTests(Seeded):
    def test_every_page_has_a_language_one_heading_alt_text_and_labels(self):
        for name, url in self.pages() + [("sign in", "/accounts/login/")]:
            r = self.client.get(url)
            if r.status_code != 200 or not r["Content-Type"].startswith("text/html") or b"<html" not in r.content:
                continue  # redirects, downloads and the fragments the check-in screen refreshes itself with
            page = Outline()
            page.feed(r.content.decode())
            with self.subTest(page=name):
                self.assertEqual(page.lang, "en")
                self.assertEqual(page.h1, 1, f"{url} has {page.h1} main headings")
                self.assertEqual(page.problems, [])
                self.assertEqual(page.unlabelled(), [], f"{url} has form fields without a label")


class ChangeTypeLaterTests(TestCase):
    def test_settings_can_swap_the_lists_for_a_new_type(self):
        """Changing the type after setup used to update the words but leave the old type's lists."""
        from . import choices
        from .testing import settings_form_data

        sign_in(self.client, make_user("admin", ADMIN))
        org = OrgSettings.load()
        choices.install_preset("temple", replace=True)
        kept = Person.objects.create(first_name="Asha", status="member")
        Group.objects.create(name="Kitchen", kind="seva")
        r = self.client.post(reverse("core:settings"), settings_form_data(org, org_type="social", use_preset="on", use_preset_lists="on"))
        self.assertRedirects(r, reverse("core:settings"))
        kinds = {c.key: c for c in Choice.objects.filter(list="group_kind")}
        wanted = {row[0] for row in __import__("core.presets", fromlist=["lists_for"]).lists_for("social")["group_kind"]}
        self.assertTrue(wanted <= set(kinds))
        self.assertTrue(all(kinds[k].active for k in wanted))
        self.assertIn("seva", kinds)                 # a group still uses it, so it is kept
        self.assertEqual(kinds["seva"].active, "seva" in wanted)
        kept.refresh_from_db()
        self.assertEqual(kept.status, "member")      # records keep their value
        self.assertEqual(OrgSettings.load().terms.people, "Clients")
        # Without the tick the lists are left alone.
        before = list(Choice.objects.values_list("list", "key", "active"))
        self.client.post(reverse("core:settings"), settings_form_data(OrgSettings.load(), org_type="church", use_preset="on"))
        self.assertEqual(list(Choice.objects.values_list("list", "key", "active")), before)


class PhoneMenuTests(Seeded):
    def test_every_page_of_the_menu_can_be_reached_from_the_bottom_bar(self):
        """On a phone the side menu is hidden; "More" in the bottom bar opens it."""
        sign_in(self.client, self.admin)
        body = self.client.get("/").content.decode()
        bar = body[body.index('<nav class="bottomnav"'):]
        self.assertIn('href="#menu"', bar)
        menu = body[body.index('<nav class="sidebar" id="menu"'):body.index("</nav>", body.index('<nav class="sidebar" id="menu"'))]
        for name in ["people:families", "groups:list", "events:list", "reports:home", "core:admin_home", "finance:home",
                     "comms:compose", "memberships:list"]:
            self.assertIn(f'href="{reverse(name)}"', menu, name)
        self.assertIn('href="#main"', menu)  # a way to close it again
        self.assertContains(self.client.get(reverse("core:admin_home")), "Version 0.1.0")
        # Without check-in the bar offers Events in its place.
        org = OrgSettings.load()
        sections.store(org, ["giving"])
        org.save()
        body = self.client.get("/").content.decode()
        self.assertIn(f'href="{reverse("events:list")}"', body[body.index('<nav class="bottomnav"'):])
