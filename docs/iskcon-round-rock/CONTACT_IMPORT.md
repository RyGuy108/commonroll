# Contact staging and import

The staging tool combines email-list, Google Sheets, and approved WhatsApp
roster CSV files, normalizes email addresses and phone numbers, merges exact
email/phone duplicates, and produces:

- a ChurchCRM-ready CSV;
- a full review CSV with consent and data-quality issues;
- a count summary with ready, review, and hold totals.

It never connects to Google or WhatsApp and it does not import into ChurchCRM.
An administrator reviews the result before using ChurchCRM's admin-only CSV
import screen.

## Private directories

```text
.local/contact-imports/
├── incoming/    original working copies
├── staged/      ChurchCRM-ready CSV
└── review/      review CSV and count summary
```

The complete `.local/` tree is ignored by Git. Preserve original exports in an
approved private location outside this development repository as well.

## Expected source columns

The tool accepts common variants of these headers:

| Purpose | Common headers |
| --- | --- |
| Name | `First Name` + `Last Name`, or `Full Name` / `Name` |
| Email | `Email`, `Email Address` |
| Mobile | `Mobile Phone`, `Phone`, `WhatsApp Number` |
| Email permission | `Email Consent`, `Subscription Status` |
| WhatsApp permission | `WhatsApp Consent`, `Messaging Consent` |
| Address | `Address`, `City`, `State`, `Zip`, `Country` |

Google Sheets with a generic `Consent` column are flagged for review because
the channel is ambiguous. WhatsApp group membership is not treated as consent;
use an explicit consent column in an approved roster. Do not use chat-history
exports as contact inputs.

## Run staging

Place exports under `.local/contact-imports/incoming/`, then run:

```bash
ddev exec php scripts/iskcon-contact-stage.php \
  --input=google-sheets:.local/contact-imports/incoming/congregation.csv \
  --input=email-list:.local/contact-imports/incoming/newsletter.csv \
  --input=whatsapp:.local/contact-imports/incoming/whatsapp-roster.csv
```

Review `.local/contact-imports/review/contact-review.csv`:

- `ready`: normalized without a detected issue;
- `review`: can be staged, but consent or a potential conflict needs a human;
- `hold`: excluded from the staged CSV until missing identity/contact data or a
  conflict is resolved.

The staged file retains `Contact Source`, `Email Consent`, and `WhatsApp
Consent` in ChurchCRM custom fields. Those fields preserve decisions but do not
automatically stop a staff member from messaging someone. Communications must
be limited to the appropriate confirmed-consent audience.

The staged file also carries two yes-or-blank columns for the staff UI
plugin's **Consent** properties:

| Staged column | Set to Yes when |
| --- | --- |
| `Email OK (Person Property)` | `Email Consent` is Confirmed |
| `Text OK (Person Property)` | `WhatsApp Consent` is Confirmed |

The custom fields keep the full answer (Confirmed, Declined or Unknown); the
properties make the confirmed audience easy to filter. **Photo OK** is never
set by an import: staff set it by hand on a person's record once permission is
given. The properties exist once the staff UI plugin has been switched on.

To rehearse the whole path with made-up contacts, see
[STAGING.md](STAGING.md).

## Import gate

Before uploading the staged file at `/admin/import/csv`:

1. Resolve every `hold` row and review every `review` row.
2. Reconcile input, duplicate, staged, and held counts.
3. Back up the target database.
4. Test with sanitized records first.
5. Confirm all custom columns and the Email OK and Text OK properties
   auto-map.
6. Press **Review Import** and check that the people, families and skipped
   counts match the staged file. Nothing is saved until **Import Data**.
7. Import only once into a clean target. The native importer creates new people
   and does not deduplicate against records already in ChurchCRM.
