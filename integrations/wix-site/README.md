# Wix website integration kit

This Phase 10 kit provides a safe preview and the exact public URLs that can be
linked or embedded from the existing Wix website. It does not contain Wix
credentials and does not publish changes to the live site.

## Local preview

After `ddev restart`, open:

```text
http://iskcon-round-rock-crm.ddev.site:8087/
```

The preview frames only the public Temple Operations and Stay Connected pages.
It never frames ChurchCRM, website-review, staff, member, or campaign-approval
routes.

## Production Wix URLs

Use these after the four production domains, privacy wording, nominees,
backups, and staging acceptance tests are approved:

```text
https://community.roundrockiskcon.com/?embed=wix
https://join.roundrockiskcon.com/join?embed=wix&source=https%3A%2F%2Fwww.roundrockiskcon.com%2Fcontact-us
```

In Wix, add an **Embed a Site** element rather than pasting application code.
Use the community URL for a Programs/Seva page and the join URL for a Stay
Connected section. Provide a normal text link to the same HTTPS address as a
fallback. Do not embed or link visitors to `crm.roundrockiskcon.com`, the
private review path, or the campaign-approval host.

The `source` query value may identify another approved page on
`www.roundrockiskcon.com`. The intake service rejects source metadata from an
unapproved origin. Embedding is enabled only when `embed=wix` is present and
the parent website is on the separate embed-origin allowlist.

## Wix editor checklist

1. Duplicate the Wix site or use its preview environment.
2. Replace the stale Events widget with the community embed or a direct
   **Current programs and seva** button.
3. Add the Stay Connected embed or button to Contact Us and the home page.
4. Set descriptive iframe titles and verify visible keyboard focus.
5. Test at phone, tablet, laptop, and large-desktop widths without nested
   horizontal scrolling.
6. Submit fictional registration, inquiry, pledge, seva, and contact examples;
   confirm they reach only the nominated queues.
7. Correct the footer email typo to `iskconofroundrock@gmail.com` and remove
   duplicate or stale Sunday Feast/event information.
8. Obtain leadership approval for privacy, retention, correction/deletion,
   child-safety, waiver, pickup, photo, donation, and donor-wall wording.
9. Publish only after production HTTPS, backups, restore rehearsal, access
   removal, accessibility, and mobile acceptance checks pass.

If Wix does not size a long embed reliably, use prominent buttons that open the
same public pages in a new tab. That is the lower-risk fallback and retains the
same review and privacy boundaries.
