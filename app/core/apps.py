from django.apps import AppConfig


class CoreConfig(AppConfig):
    name = "core"
    verbose_name = "Temple"

    def ready(self):
        from . import audit  # noqa: F401  registers the audit signals
