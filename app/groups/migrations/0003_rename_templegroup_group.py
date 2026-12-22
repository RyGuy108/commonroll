from django.db import migrations


class Migration(migrations.Migration):

    dependencies = [
        ("temple_groups", "0002_managed_lists"),
        ("events", "0001_initial"),
    ]

    operations = [
        migrations.RenameModel(old_name="TempleGroup", new_name="Group"),
    ]
