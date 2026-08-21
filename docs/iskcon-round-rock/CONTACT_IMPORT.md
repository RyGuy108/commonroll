# Contact staging and import

The staging tool combines email-list, Google Sheets, approved WhatsApp roster,
and reviewed website-intake CSV files, normalizes email addresses and phone
numbers, merges exact email/phone duplicates, and produces:

- a ChurchCRM-ready CSV;
- a full review CSV with consent and data-quality issues;
- a count summary with ready, review, and hold totals.

It never connects to Google or WhatsApp and it does not import into ChurchCRM.
For the temple's initial migration, Phase 11 sends non-held contacts into the
nominated-staff **Contact intake** queue. That one-contact-at-a-time path is
preferred over ChurchCRM's native bulk CSV importer because it rechecks current
duplicates immediately before every create or link.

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

Phase 3 website submissions first enter `.local/public-intake/`. A nominated
coordinator reviews them in the Phase 4 dashboard. Phase 5's preferred path is
to check and import each approved website contact from that dashboard; this
previews current ChurchCRM duplicates and never overwrites an existing person.

The private CSV remains available for a controlled fallback. Export only
approved, not-yet-imported submissions with
`ddev exec php scripts/iskcon-public-intake-export.php`, review the CSV, and
stage that file with the `website` source.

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

## Preferred Phase 11 import gate

After the source files are staged and corrected, use the repeat-safe migration
preview described in [PHASE_11_CONTACT_MIGRATION.md](PHASE_11_CONTACT_MIGRATION.md).
The default command changes nothing; `--commit` only appends records to the
private review queue. A nominated staff member must still approve and import
each contact individually.

## Native CSV fallback

Before uploading the staged file at `/admin/import/csv`:

1. Resolve every `hold` row and review every `review` row.
2. Reconcile input, duplicate, staged, and held counts.
3. Back up the target database.
4. Test with sanitized records first.
5. Confirm all custom columns auto-map.
6. Import only once into a clean target. The native importer creates new people
   and does not deduplicate against records already in ChurchCRM.

Use this fallback only after a documented operator decision. It does not offer
Phase 11's per-contact duplicate preview, stable reruns, or import receipts.
