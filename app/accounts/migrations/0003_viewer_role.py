from django.db import migrations

ROLES = ["Admin", "CRM coordinator", "Event coordinator", "Finance coordinator"]


def add_viewer(apps, schema_editor):
    """Accounts with no role could read people, groups, events and reports. Keep that for them, as the Viewer role."""
    Group = apps.get_model("auth", "Group")
    User = apps.get_model("auth", "User")
    viewer, _ = Group.objects.get_or_create(name="Viewer")
    for user in User.objects.filter(is_active=True, is_superuser=False).exclude(groups__name__in=ROLES):
        user.groups.add(viewer)


class Migration(migrations.Migration):
    dependencies = [("accounts", "0002_roles")]
    operations = [migrations.RunPython(add_viewer, migrations.RunPython.noop)]
