from django.apps import AppConfig


class CoreConfig(AppConfig):
    name = "core"
    verbose_name = "Organization"

    def ready(self):
        from . import audit  # noqa: F401  registers the audit signals
        from . import choices

        choices.connect()
