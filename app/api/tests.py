import json
from datetime import date

from django.test import TestCase
from django.urls import reverse

from accounts.roles import ADMIN, CRM, FINANCE
from core.models import AuditLog, OrgSettings
from core.testing import make_user, sign_in
from finance.models import Deposit, Fund, Payment, PaymentLine
from people.models import Family, Person

from .models import ApiToken


class ApiTestCase(TestCase):
    def setUp(self):
        self.fam = Family.objects.create(name="Rao household", city="Riverton")
        self.asha = Person.objects.create(first_name="Asha", last_name="Rao", email="asha@example.org", family=self.fam)
        self.ben = Person.objects.create(first_name="Ben", last_name="Okafor")
        _, self.reader = ApiToken.issue("Reader", [])
        _, self.editor = ApiToken.issue("Website form", [CRM])
        _, self.money = ApiToken.issue("Accounting", [FINANCE])

    def call(self, method, path, key=None, body=None, **params):
        headers = {"Authorization": f"Bearer {key}"} if key else {}
        kwargs = {"data": json.dumps(body), "content_type": "application/json"} if body is not None else {"data": params}
        return getattr(self.client, method)(f"/api/v1/{path}", headers=headers, **kwargs)


class AuthTests(ApiTestCase):
    def test_a_token_is_needed(self):
        for key in [None, "nope", "crm_not-a-real-key"]:
            r = self.call("get", "people/", key)
            self.assertEqual((r.status_code, r["WWW-Authenticate"]), (401, "Bearer"))
        r = self.client.get("/api/v1/people/", headers={"Authorization": f"Basic {self.reader}"})
        self.assertEqual(r.status_code, 401)

    def test_only_a_hash_is_stored_and_revoking_stops_it(self):
        token = ApiToken.objects.get(name="Reader")
        self.assertNotIn(self.reader, json.dumps(list(ApiToken.objects.values("prefix", "digest", "name"))))
        self.assertTrue(self.reader.startswith(token.prefix))
        self.assertEqual(self.call("get", "people/", self.reader).status_code, 200)
        token.refresh_from_db()
        self.assertIsNotNone(token.last_used_at)
        token.revoked_at = token.last_used_at
        token.save()
        self.assertEqual(self.call("get", "people/", self.reader).status_code, 401)

    def test_index_lists_what_the_token_can_do(self):
        data = self.call("get", "", self.reader).json()
        self.assertEqual(sorted(data["resources"]), ["events", "groups", "households", "people"])
        self.assertFalse(data["resources"]["people"]["write"])
        data = self.call("get", "", self.editor).json()
        self.assertTrue(data["resources"]["people"]["write"])
        self.assertIn("first_name", data["resources"]["people"]["fields"])
        self.assertIn("gifts", self.call("get", "", self.money).json()["resources"])


class ReadTests(ApiTestCase):
    def test_list_search_filter_and_page(self):
        data = self.call("get", "people/", self.reader).json()
        self.assertEqual((data["count"], data["page"], data["pages"]), (2, 1, 1))
        self.assertEqual(data["results"][0]["first_name"], "Asha")
        self.assertEqual(data["results"][0]["family_id"], self.fam.pk)
        self.assertEqual(self.call("get", "people/", self.reader, q="okaf").json()["count"], 1)
        self.assertEqual(self.call("get", "people/", self.reader, email="ASHA@example.org").json()["count"], 1)
        self.assertEqual(self.call("get", "people/", self.reader, household=self.fam.pk).json()["count"], 1)
        page = self.call("get", "people/", self.reader, per_page=1, page=2).json()
        self.assertEqual((page["pages"], len(page["results"]), page["results"][0]["first_name"]), (2, 1, "Ben"))
        self.assertEqual(self.call("get", "people/", self.reader, updated_since="not-a-date").status_code, 400)

    def test_one_record(self):
        r = self.call("get", f"people/{self.asha.pk}/", self.reader)
        self.assertEqual((r.status_code, r.json()["email"]), (200, "asha@example.org"))
        self.assertEqual(self.call("get", "people/99999/", self.reader).status_code, 404)
        self.assertEqual(self.call("get", "nothing/", self.reader).status_code, 404)
        self.assertEqual(self.call("delete", f"people/{self.asha.pk}/", self.editor).status_code, 405)

    def test_gifts_need_the_finance_role_and_the_giving_section(self):
        fund = Fund.objects.create(name="General")
        dep = Deposit.objects.create(date=date(2026, 6, 7))
        pay = Payment.objects.create(deposit=dep, date=dep.date, person=self.asha)
        PaymentLine.objects.create(payment=pay, fund=fund, amount="25.00")
        for key in (self.reader, self.editor):
            self.assertEqual(self.call("get", "gifts/", key).status_code, 403)
        data = self.call("get", "gifts/", self.money, **{"from": "2026-01-01"}).json()
        self.assertEqual((data["count"], data["results"][0]["total"], data["results"][0]["giver"]), (1, "25.00", "Asha Rao"))
        self.assertEqual(data["results"][0]["lines"], [{"fund": "General", "amount": "25.00"}])
        org = OrgSettings.load()
        org.sections_off = ["giving"]
        org.save()
        self.assertEqual(self.call("get", "gifts/", self.money).status_code, 404)
        self.assertEqual(self.call("post", "gifts/", self.money, body={}).status_code, 404)


class WriteTests(ApiTestCase):
    def test_create_a_person(self):
        r = self.call("post", "people/", self.editor, body={"first_name": "Chloe", "last_name": "Kim", "email": "chloe@example.org",
                                                           "email_ok": True, "family": self.fam.pk})
        self.assertEqual(r.status_code, 201, r.content)
        chloe = Person.objects.get(first_name="Chloe")
        self.assertEqual((r.json()["id"], chloe.email_ok, chloe.family, chloe.status), (chloe.pk, True, self.fam, "guest"))
        log = AuditLog.objects.filter(model="people.person", object_id=str(chloe.pk)).get()
        self.assertEqual((log.actor, log.via, log.action), (None, "API: Website form", "create"))

    def test_change_only_what_is_sent(self):
        r = self.call("patch", f"people/{self.asha.pk}/", self.editor, body={"mobile": "512-555-0100"})
        self.assertEqual(r.status_code, 200, r.content)
        self.asha.refresh_from_db()
        self.assertEqual((self.asha.mobile, self.asha.email, self.asha.family), ("512-555-0100", "asha@example.org", self.fam))

    def test_input_is_checked(self):
        r = self.call("post", "people/", self.editor, body={"last_name": "Nameless", "email": "nope", "status": "wizard", "is_staff": True})
        self.assertEqual(r.status_code, 400)
        self.assertEqual(sorted(r.json()["fields"]), ["is_staff"])
        r = self.call("post", "people/", self.editor, body={"last_name": "Nameless", "email": "nope", "status": "wizard"})
        self.assertEqual(sorted(r.json()["fields"]), ["email", "first_name", "status"])
        r = self.client.post("/api/v1/people/", data="{not json", content_type="application/json",
                             headers={"Authorization": f"Bearer {self.editor}"})
        self.assertEqual(r.status_code, 400)
        self.assertEqual(Person.objects.count(), 2)

    def test_read_only_tokens_and_resources(self):
        self.assertEqual(self.call("post", "people/", self.reader, body={"first_name": "X"}).status_code, 403)
        self.assertEqual(self.call("patch", f"people/{self.asha.pk}/", self.money, body={"first_name": "X"}).status_code, 403)
        self.assertEqual(self.call("post", "groups/", self.editor, body={"name": "X"}).status_code, 403)
        r = self.call("post", "households/", self.editor, body={"name": "Kim household", "city": "Oakdale"})
        self.assertEqual((r.status_code, Family.objects.get(name="Kim household").city), (201, "Oakdale"))


class TokenAdminTests(TestCase):
    def test_admin_makes_and_revokes_tokens(self):
        admin = make_user("admin", ADMIN)
        sign_in(self.client, admin)
        r = self.client.post(reverse("api_admin:tokens"), {"name": "Website", "roles": [CRM]})
        token = ApiToken.objects.get()
        key = r.context["key"]
        self.assertContains(r, key)
        self.assertEqual((token.roles, token.created_by, ApiToken.find(key)), ([CRM], admin, token))
        self.assertNotContains(self.client.get(reverse("api_admin:tokens")), key)  # shown once
        self.client.post(reverse("api_admin:revoke", args=[token.pk]))
        self.assertIsNone(ApiToken.find(key))
        self.assertContains(self.client.get(reverse("core:admin_home")), reverse("api_admin:tokens"))

    def test_only_admins_and_only_signed_in(self):
        sign_in(self.client, make_user("vol", CRM))
        self.assertEqual(self.client.get(reverse("api_admin:tokens")).status_code, 403)
        self.client.logout()
        r = self.client.get(reverse("api_admin:tokens"))
        self.assertEqual(r.status_code, 302)
        self.assertIn("/accounts/login", r["Location"])
