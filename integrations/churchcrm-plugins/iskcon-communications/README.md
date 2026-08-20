# ISKCON communication-campaign plugin

This community plugin gives separately nominated ChurchCRM coordinators and
approvers a two-person workflow for email and WhatsApp campaigns. It never
sends a message and does not connect to an email, WhatsApp, or social-media
provider.

An audience is built from active ChurchCRM people and requires the matching
**Email Consent** or **WhatsApp Consent** person custom field to be
`Confirmed`. Email audiences also honor ChurchCRM's configured **Do Not
Email** person property. Optional interest filtering uses the **Website
Interests** custom field.

When multiple people share the same normalized email address or mobile phone,
the contact point is allowed only if every active linked person has confirmed
consent for that channel. Eligible duplicates are merged into one recipient.
This conservative rule prevents one household member's confirmation from
overriding another person's declined or unknown choice.

## Server configuration

- `ISKCON_COMMUNICATION_ALLOWED_USER_IDS`: comma-separated ChurchCRM
  person/user IDs nominated to create campaigns and preview audiences.
- `ISKCON_COMMUNICATION_APPROVER_USER_IDS`: comma-separated ChurchCRM
  person/user IDs nominated to approve or reject submitted campaigns.
- `ISKCON_CAMPAIGN_SSO_KEY` or `ISKCON_CAMPAIGN_SSO_KEY_FILE`: shared secret of
  at least 32 characters used only for short-lived signed browser handoffs;
  production should use the mounted file form.
- `ISKCON_CAMPAIGN_URL`: safe URL of the campaign-service sign-on endpoint.
- `ISKCON_CAMPAIGN_DRAFT_URL`: safe URL of the campaign draft-import endpoint.

Nomination is separate from administrator status and from website-signup
reviewer nomination. A creator cannot approve their own campaign, even if both
nomination lists include that user. The external approval service owns its
append-only audit data; this plugin stores no custom ChurchCRM tables. Before
an approved CSV is produced, ChurchCRM rebuilds the live audience and compares
the current recipient count and fingerprint with the approved snapshot.
Exports are logged with campaign, coordinator, approver, channel, interest,
and count, but no recipient contact data.

The required person custom fields are **Contact Source**, **Email Consent**,
**WhatsApp Consent**, and **Website Interests**. The current ChurchCRM role
must also be able to read those fields.

The DDEV-only installer links this source directory into the ignored
`src/plugins/community/` runtime directory. Production must use a reviewed,
checksummed plugin package through ChurchCRM's approved plugin installer.

Security reports should follow the repository's
[vulnerability disclosure policy](https://github.com/RyGuy108/iskcon-round-rock-crm/security/policy).
