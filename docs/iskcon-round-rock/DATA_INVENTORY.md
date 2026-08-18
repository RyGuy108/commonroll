# Existing data inventory

Real exports contain personal information. Store them only under
`.local/contact-imports/incoming/`, which Git ignores, and never attach them to
an issue or commit.

## Confirmed primary sources

| Source | Owner | Approximate records | Expected format | Consent notes | Status |
| --- | --- | ---: | --- | --- | --- |
| Email distribution lists | Nominated data steward | Unknown | CSV | Subscription state must be retained; list membership alone is not assumed to be current consent | Confirmed source; export pending |
| Google Sheets | Nominated data steward | Unknown | CSV exported from Sheets | Use separate `Email Consent` and `WhatsApp Consent` columns | Confirmed source; sheets pending |
| WhatsApp groups | Nominated data steward | Unknown | Approved contact/consent roster CSV | Group membership does not automatically grant marketing consent; do not import chat histories | Confirmed source; roster pending |

## Sources not yet confirmed

| Source | Decision needed |
| --- | --- |
| Donation/accounting records | Finance nominee must decide whether these are in scope and approve retention/import rules |
| Event registrations | Confirm whether they are already represented in Google Sheets |
| Education and class rosters | Confirm whether they are already represented in Google Sheets and identify guardian/child relationships |
| Seva and volunteer lists | Confirm whether they are already represented in Google Sheets |
| Public website forms | Confirm whether the current Wix site has submissions that are not already in a sheet or email list |
| Paper records | Decide whether digitization is necessary |

## Import approval checklist

- [ ] A data steward has been nominated for each source.
- [ ] The original export is preserved outside the source-code repository.
- [ ] The source file is copied to `.local/contact-imports/incoming/` for staging.
- [ ] Email and WhatsApp consent fields are identified separately.
- [ ] Person and family matching rules are approved.
- [ ] Duplicate and identity-conflict review is complete.
- [ ] Children and guardian relationships are reviewed separately from the initial contact import.
- [ ] Financial records are reviewed by the authorized finance nominee.
- [ ] A sanitized test import is reconciled against source record counts.
- [ ] A production backup is verified before the final import.
