# ISKCON communication-audience plugin

This community plugin gives separately nominated ChurchCRM coordinators a
read-only way to prepare email and WhatsApp recipient lists. It never sends a
message and does not connect to an email, WhatsApp, or social-media provider.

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
  person/user IDs nominated to build and export audiences.

Nomination is separate from administrator status and from website-signup
reviewer nomination. Audience CSV exports are recorded in ChurchCRM's
application log with coordinator ID, channel, interest, and recipient count;
the log entry contains no recipient contact data.

The required person custom fields are **Contact Source**, **Email Consent**,
**WhatsApp Consent**, and **Website Interests**. The current ChurchCRM role
must also be able to read those fields.

The DDEV-only installer links this source directory into the ignored
`src/plugins/community/` runtime directory. Production must use a reviewed,
checksummed plugin package through ChurchCRM's approved plugin installer.
