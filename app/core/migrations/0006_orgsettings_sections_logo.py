from django.db import migrations, models

import core.presets

# The lotus mark that used to ship in static/. Installs set up as a temple
# before logos could be uploaded keep it as their own logo.
LOTUS = b"""<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" role="img" aria-hidden="true">
  <g fill="#7b1e2b" stroke="#fffdfa" stroke-width="1" stroke-linejoin="round">
    <path d="M16 23C10.6 18.4 6 17.3 1.8 18.6C4.9 22.4 10 24.2 16 23Z"/>
    <path d="M16 23C21.4 18.4 26 17.3 30.2 18.6C27.1 22.4 22 24.2 16 23Z"/>
    <path d="M16 23C14.2 16.2 10.2 11.2 5.2 9.8C5.6 16.2 9.6 21.2 16 23Z"/>
    <path d="M16 23C17.8 16.2 21.8 11.2 26.8 9.8C26.4 16.2 22.4 21.2 16 23Z"/>
    <path d="M16 3.5C20.4 8.8 20.4 17.4 16 23C11.6 17.4 11.6 8.8 16 3.5Z"/>
  </g>
  <rect x="7" y="25.2" width="18" height="2.4" rx="1.2" fill="#7b1e2b"/>
</svg>
"""


def keep_the_lotus(apps, schema_editor):
    OrgSettings = apps.get_model("core", "OrgSettings")
    OrgLogo = apps.get_model("core", "OrgLogo")
    org = OrgSettings.objects.first()
    if org is None or org.org_type != "temple" or OrgLogo.objects.exists():
        return
    OrgLogo.objects.create(pk=1, data=LOTUS, content_type="image/svg+xml")
    org.logo_version = 1
    org.save(update_fields=["logo_version"])


class Migration(migrations.Migration):

    dependencies = [
        ("core", "0005_neutral_defaults_and_currency"),
    ]

    operations = [
        migrations.RenameModel(old_name="TempleSettings", new_name="OrgSettings"),
        migrations.AddField(
            model_name="orgsettings",
            name="country",
            field=models.CharField(
                choices=core.presets.COUNTRIES,
                default="US",
                help_text="Sets the wording of giving statements and how dates and addresses are written.",
                max_length=2,
            ),
        ),
        migrations.AlterField(
            model_name="orgsettings",
            name="tax_id",
            field=models.CharField(
                blank=True,
                help_text="Printed on giving statements: an EIN in the US, a charity number elsewhere.",
                max_length=30,
                verbose_name="tax or registration number",
            ),
        ),
        migrations.AddField(
            model_name="orgsettings",
            name="sections_off",
            field=models.JSONField(blank=True, default=list, editable=False),
        ),
        migrations.AddField(
            model_name="orgsettings",
            name="logo_version",
            field=models.PositiveIntegerField(default=0, editable=False),
        ),
        migrations.AddField(
            model_name="orgsettings",
            name="setup_code",
            field=models.CharField(blank=True, editable=False, max_length=40),
        ),
        migrations.CreateModel(
            name="OrgLogo",
            fields=[
                ("id", models.BigAutoField(auto_created=True, primary_key=True, serialize=False, verbose_name="ID")),
                ("data", models.BinaryField()),
                ("content_type", models.CharField(max_length=40)),
            ],
        ),
        migrations.RunPython(keep_the_lotus, migrations.RunPython.noop),
    ]
