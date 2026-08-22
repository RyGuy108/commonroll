# Phase 12: Communication delivery safety

Phase 12 adds the safety controls that must exist before an email or WhatsApp
provider is allowed to send on behalf of the temple. It does not connect a real
provider or send a real message.

## Implemented

- Channel-specific email and WhatsApp suppression records are enforced while an
  audience is built.
- Contact details are normalized, then stored only as keyed digests in the
  append-only suppression ledger.
- The nominated communication team can record withdrawals, bounces, complaints,
  invalid addresses, and staff-entered do-not-contact requests.
- A sandbox-only delivery self-check records queued and accepted lifecycle events
  without contacting a provider.
- Idempotency keys and exclusive file locks prevent duplicate sandbox lifecycle
  events, including simultaneous submissions.
- Production defaults to delivery disabled and receives dedicated, private,
  backed-up communication state storage.
- The CRM delivery-safety page makes the disabled/sandbox state explicit.

## Still required before real delivery

- Select and contract approved email and WhatsApp providers.
- Approve sender identities, templates, consent language, and unsubscribe paths.
- Store provider credentials outside the repository.
- Verify signed provider webhooks and map delivery, bounce, complaint, and opt-out
  events into the suppression ledger.
- Add bounded retries, reconciliation, per-channel throughput limits, monitoring,
  and a provider outage procedure.
- Complete a staging test with fictional contacts and separate campaign approval.

Real provider delivery remains intentionally unavailable until these human and
production decisions are complete.
