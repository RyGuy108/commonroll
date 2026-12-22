# Security

This CRM holds people's contact details and giving records, so please report
problems privately.

## Reporting

Use **Report a vulnerability** under this repository's Security tab (GitHub
private vulnerability reporting). Don't open a public issue or pull request
for something that could expose data. Say what you found, how to reproduce
it and which version or commit you used. You'll get a reply within a week.

## What matters most

- Reading or changing records without signing in, or beyond a role's reach
- Getting around two-factor sign-in, the setup code or API tokens
- Recording a gift without a signed Stripe webhook
- Anything that changes a closed deposit or an issued receipt

## If you run an install

Keep `CRM_SECRET_KEY`, the database password, Stripe keys and backup files
private; serve the site over HTTPS only; leave two-factor sign-in on; and
update when a security fix is announced in the release notes.
