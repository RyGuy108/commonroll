"""Three sample organizations set up from scratch through the setup page.

Each gets made-up data, then every page is opened: nothing may fail, a
section that is off must be closed, and no screen may use another
organization's words.
"""
import re

from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase
from django.urls import reverse

from . import sections
from .models import OrgSettings
from .testing import all_pages, run_setup, settings_form_data, sign_in

TEMPLE_WORDS = ["temple", "seva", "spiritual name", "devotee", "iskcon"]

# Settings is where a section that is off gets turned back on, so it names them all,
# and Canada's tax rules call a receipt an "official donation receipt" whatever the organization's own word.
ALLOWED = {"core:settings": {"pledge", "donation"}, "finance:statements": {"donation"}}

SAMPLES = {
    "temple": {
        "setup": {"name": "Riverton Hindu Temple", "org_type": "temple"},
        "words": {},
        "shows": ["Families", "Donations", "Riverton Hindu Temple"],
        "never": [],
    },
    "food bank": {
        "setup": {"name": "Eastside Food Pantry", "org_type": "social", "sections_on": ["checkin", "email"]},
        "words": {},
        "shows": ["Clients", "Households", "Eastside Food Pantry"],
        "never": TEMPLE_WORDS + ["donation", "donor", "pledge"],
    },
    "arts": {
        "setup": {"name": "Lakeside Arts Collective", "org_type": "arts", "country": "CA", "currency": "CAD",
                  "sections_on": ["giving", "pledges", "email", "memberships"]},
        "words": {"term_person": "Member", "term_people": "Members", "term_gift": "Gift", "term_gifts": "Gifts"},
        "shows": ["Members", "Gifts", "Patrons", "Lakeside Arts Collective", "Memberships", "Dues owed"],
        "never": TEMPLE_WORDS + ["donation", "donor"],
    },
}


class SampleSetupTests(TestCase):
    def check(self, sample):
        spec = SAMPLES[sample]
        self.assertRedirects(run_setup(self.client, **spec["setup"]), reverse("core:today"), fetch_redirect_response=False)
        sign_in(self.client, User.objects.get())
        if spec["words"]:
            r = self.client.post(reverse("core:settings"), settings_form_data(OrgSettings.load(), **spec["words"]))
            self.assertRedirects(r, reverse("core:settings"))
        call_command("seed_demo", families=12, verbosity=0, stdout=open("/dev/null", "w"))
        if sections.is_on("memberships"):
            from datetime import date

            from memberships.models import Level, Term
            from people.models import Person

            level = Level.objects.create(name="Individual", dues=40)
            for i, p in enumerate(Person.objects.all()[:4]):
                Term.objects.create(person=p, level=level, starts_on=date.today(), ends_on=date.today(), dues=40,
                                    paid_on=date.today() if i else None)
        off = sections.off_keys()
        text = ""
        pages = all_pages()
        self.assertGreater(len(pages), 60)
        for name, url in pages:
            app, _, url_name = name.partition(":")
            r = self.client.get(url)
            closed = any(k in off for k in sections.section_for(app, url_name))
            with self.subTest(sample=sample, page=name):
                if closed:
                    self.assertEqual(r.status_code, 404)
                    continue
                self.assertIn(r.status_code, (200, 302, 405), url)
                if r.status_code == 200 and r["Content-Type"].startswith("text/html"):
                    body = r.content.decode()
                    text += body
                    # Words inside form controls are the made-up data and the lists, not the screens.
                    shown = re.sub(r"<(option|textarea|script|code)\b.*?</\1>", " ", body, flags=re.S | re.I)
                    shown = re.sub(r'\bvalue="[^"]*"', " ", shown)
                    shown = re.sub(r'<div class="help">e\.g\. .*?</div>', " ", shown)  # examples of words to pick
                    never = [w for w in spec["never"] if w not in ALLOWED.get(name, ())]
                    for word in never:
                        found = re.search(rf".{{0,60}}\b{re.escape(word)}s?\b.{{0,60}}", shown, flags=re.I | re.S)
                        self.assertIsNone(found, f"{word!r} on {url}: {found.group(0) if found else ''}")
        for word in spec["shows"]:
            self.assertIn(word, text)

    def test_temple(self):
        self.check("temple")
        self.assertNotContains(self.client.get("/"), "Memberships")  # a module is off until it is ticked
        self.assertEqual(self.client.get(reverse("memberships:list")).status_code, 404)
        self.assertContains(self.client.get(reverse("people:add_person")), "Spiritual name")

    def test_food_bank_with_clients_and_no_giving(self):
        self.check("food bank")
        from finance.models import Fund, Payment

        self.assertFalse(Fund.objects.exists() or Payment.objects.exists())
        self.assertEqual(self.client.get(reverse("finance:home")).status_code, 404)

    def test_arts_nonprofit_with_members_and_dues(self):
        self.check("arts")
        self.assertContains(self.client.get("/"), reverse("memberships:list"))
        self.assertEqual(self.client.get(reverse("events:checkin")).status_code, 404)
        self.assertContains(self.client.get(reverse("finance:home")), "$")


class DemoInstallTests(TestCase):
    def test_one_command_makes_a_working_sample(self):
        import io

        from django.core.management.base import CommandError

        out = io.StringIO()
        call_command("demo_install", type="arts", country="GB", families=5, stdout=out)
        org = OrgSettings.load()
        self.assertEqual((org.name, org.org_type, org.country, org.currency), ("Lakeside Arts Collective", "arts", "GB", "GBP"))
        self.assertIn("memberships", org.sections_on)
        password = out.getvalue().strip().rsplit(" ", 1)[-1]
        self.assertTrue(self.client.login(username="demo", password=password))
        with self.assertRaises(CommandError):  # never on a database that is in use
            call_command("demo_install", type="arts", stdout=out)
