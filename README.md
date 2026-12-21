> **This repository is moving to the temple's own CRM in [`app/`](app/README.md).**
> The ChurchCRM code below stays until the new app covers everything the temple uses.
> The last ChurchCRM version is kept under the tag `churchcrm-final`.

# ISKCON Round Rock CRM

An internal CRM for ISKCON of Round Rock, based on [ChurchCRM](https://github.com/ChurchCRM/CRM) 7.8.8. It brings people, households, groups, events, attendance, and finance records into one staff application. The public temple website is a separate system.

## How it works

ChurchCRM provides the PHP application, Slim routes, and MariaDB-backed data model. The temple-specific layer covers local configuration, nominated staff roles, and a PHP tool that stages contact CSVs. It normalizes contact details, merges exact email or phone duplicates, and writes an administrative review file before anyone imports records.

ChurchCRM's custom staff roles can see the full directory. Use the [access matrix](docs/iskcon-round-rock/ACCESS_MATRIX.md) when deciding who needs staff access. See the [contact import guide](docs/iskcon-round-rock/CONTACT_IMPORT.md) for consent, deduplication, and review steps.

## Run locally

Use Docker and DDEV. From the repository root:

```bash
ddev start
ddev setup-churchcrm
ddev configure-iskcon
ddev describe
```

[The DDEV configuration](.ddev/config.yaml) uses PHP 8.4, MariaDB 10.11, and the included demo database. Open the HTTPS URL reported by DDEV. Use synthetic records for development. Follow the [local foundation notes](docs/iskcon-round-rock/PHASE_1.md) for the production-install differences and the [configuration notes](docs/iskcon-round-rock/PHASE_2.md) for remaining organizational inputs.

[ChurchCRM documentation](https://docs.churchcrm.io/) · [License](LICENSE).
