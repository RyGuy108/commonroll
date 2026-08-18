# ISKCON website-signup review plugin

This community plugin is the authenticated bridge between ChurchCRM and the
separate public-intake review service. It never reads the intake queue or
ChurchCRM contact records. It checks the current ChurchCRM user ID against the
server-managed nomination list, then creates a signed assertion that expires in
60 seconds.

The DDEV-only installer links this source directory into the ignored
`src/plugins/community/` runtime directory. Production must use a reviewed,
checksummed plugin package through ChurchCRM's approved plugin installer.
