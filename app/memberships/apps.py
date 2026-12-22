from django.apps import AppConfig


class MembershipsConfig(AppConfig):
    name = "memberships"
    verbose_name = "Memberships"

    def ready(self):
        from accounts.roles import ADMIN, CRM, FINANCE
        from core import modules
        from core.sections import Section

        from . import api

        modules.register(
            modules.Module(
                key="memberships", label="Memberships", urls="memberships.urls", prefix="memberships/",
                nav=[("Memberships", "memberships:list", "memberships")],
                person_panels=["memberships/_person_panel.html"],
                page_objects=api.page_objects, api=[api.RESOURCE],
            ),
            section=Section("memberships", "Memberships", "Membership levels, terms, dues and renewals.",
                            urls=(("memberships", ""),), capability="memberships", default_on=False),
            capabilities={"memberships": {ADMIN, CRM, FINANCE}},
        )
