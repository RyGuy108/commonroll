"""Fill the managed lists with the statuses, kinds of group and household
roles that were fixed in code before, so every record keeps its value."""
from django.db import migrations


def fill(apps, schema_editor):
    from core.presets import lists_for

    Choice = apps.get_model("core", "Choice")
    Settings = apps.get_model("core", "TempleSettings")
    row = Settings.objects.first()
    org_type = row.org_type if row else "temple"
    for list_name, rows in lists_for(org_type).items():
        for order, item in enumerate(rows):
            key, label, flags = (item + (set(),))[:3]
            Choice.objects.get_or_create(
                list=list_name, key=key,
                defaults={"label": label, "order": order, "is_default": "default" in flags,
                          "means_inactive": "inactive" in flags},
            )
    # Any value already on file that the preset doesn't name stays usable.
    Person = apps.get_model("people", "Person")
    Group = apps.get_model("temple_groups", "TempleGroup")
    for list_name, values in [
        ("status", Person.objects.values_list("status", flat=True).distinct()),
        ("family_role", Person.objects.exclude(family_role="").values_list("family_role", flat=True).distinct()),
        ("group_kind", Group.objects.values_list("kind", flat=True).distinct()),
    ]:
        for key in values:
            Choice.objects.get_or_create(
                list=list_name, key=key, defaults={"label": key.replace("_", " ").capitalize(), "order": 50}
            )


class Migration(migrations.Migration):
    dependencies = [
        ("core", "0003_lists"),
        ("people", "0003_managed_lists"),
        ("temple_groups", "0002_managed_lists"),
    ]

    operations = [migrations.RunPython(fill, migrations.RunPython.noop)]
