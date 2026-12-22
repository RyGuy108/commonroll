"""The API under bad input: nothing may fail with a server error."""
import json

from django.test import TestCase

from accounts.roles import CRM, FINANCE
from core.models import OrgSettings
from people.models import Family, Person

from .models import ApiToken


class ApiEdgeTests(TestCase):
    def setUp(self):
        self.fam = Family.objects.create(name="Rao household")
        self.asha = Person.objects.create(first_name="Asha", last_name="Rao", family=self.fam)
        _, self.key = ApiToken.issue("Site", [CRM])
        self.auth = {"Authorization": f"Bearer {self.key}"}

    def get(self, path, **params):
        return self.client.get(f"/api/v1/{path}", params, headers=self.auth)

    def send(self, method, path, body, content_type="application/json"):
        data = body if isinstance(body, (str, bytes)) else json.dumps(body)
        return getattr(self.client, method)(f"/api/v1/{path}", data=data, content_type=content_type, headers=self.auth)

    def test_paging_and_filters_take_anything(self):
        for params in [{"per_page": "0"}, {"per_page": "100000"}, {"per_page": "abc"}, {"page": "-1"}, {"page": "abc"},
                       {"page": "999999"}, {"nonsense": "1"}, {"q": "%' OR 1=1 --"}, {"household": "abc"},
                       {"updated_since": "2026-13-45"}, {"status": "x" * 500}]:
            r = self.get("people/", **params)
            with self.subTest(params=params):
                self.assertIn(r.status_code, (200, 400))
                self.assertEqual(r["Content-Type"], "application/json")
        self.assertEqual(self.client.get("/api/v1/people/?q=%00", headers=self.auth).status_code, 400)
        self.assertEqual(len(self.get("people/", per_page="100000").json()["results"]), 1)
        self.assertEqual(self.get("people/", q="%' OR 1=1 --").json()["count"], 0)

    def test_bodies_that_are_not_what_was_asked_for(self):
        for body, kind in [("[1, 2]", "application/json"), ('"text"', "application/json"), ("", "application/json"),
                           ("first_name=Zed", "application/x-www-form-urlencoded"), (b"\xff\xfe", "application/json"),
                           ("null", "application/json")]:
            r = self.send("post", "people/", body, kind)
            with self.subTest(body=body):
                self.assertEqual(r.status_code, 400)
        self.assertEqual(Person.objects.count(), 1)

    def test_bad_values_come_back_as_field_errors(self):
        for body in [{"first_name": "Zed", "family": 99999}, {"first_name": "x" * 5000}, {"first_name": "Zed", "birth_month": 13},
                     {"first_name": "Zed", "birth_month": 2, "birth_day": 31}, {"first_name": "Zed", "birth_year": 2999},
                     {"first_name": "Zed", "email_ok": "maybe", "birth_year": "soon"}, {"first_name": None},
                     {"first_name": {"nested": True}}, {"first_name": "Zed", "id": 7}, {"first_name": "Zed", "custom": {"a": 1}}]:
            r = self.send("post", "people/", body)
            with self.subTest(body=str(body)[:60]):
                self.assertEqual(r.status_code, 400, r.content[:200])
                self.assertTrue(r.json()["fields"])
        r = self.send("patch", f"people/{self.asha.pk}/", {"family": 99999})
        self.assertEqual(r.status_code, 400)
        self.asha.refresh_from_db()
        self.assertEqual(self.asha.family, self.fam)

    def test_tokens_are_exact(self):
        for key in [self.key.upper(), self.key + " x", self.key[:-1], "crm_", "Bearer", ""]:
            r = self.client.get("/api/v1/people/", headers={"Authorization": f"Bearer {key}"})
            with self.subTest(key=key[:12]):
                self.assertEqual(r.status_code, 401)
        self.assertEqual(self.client.get("/api/v1/people/", headers={"Authorization": self.key}).status_code, 401)

    def test_a_role_that_cannot_write_and_a_section_that_is_off(self):
        _, money = ApiToken.issue("Books", [FINANCE])
        r = self.client.post("/api/v1/people/", data="{}", content_type="application/json", headers={"Authorization": f"Bearer {money}"})
        self.assertEqual(r.status_code, 403)
        org = OrgSettings.load()
        org.sections_off = ["giving"]
        org.save()
        r = self.client.get("/api/v1/", headers={"Authorization": f"Bearer {money}"})
        self.assertNotIn("gifts", r.json()["resources"])
        self.assertEqual(self.client.get("/api/v1/funds/", headers={"Authorization": f"Bearer {money}"}).status_code, 404)

    def test_methods(self):
        for method in ("put", "delete"):
            self.assertEqual(self.send(method, "people/", {}).status_code, 405)
            self.assertEqual(self.send(method, f"people/{self.asha.pk}/", {}).status_code, 405)
        self.assertEqual(self.send("post", f"people/{self.asha.pk}/", {}).status_code, 405)
