# Wix Studio build specification

This specification transfers the approved local reference at port `8087` into
a private Wix Studio draft. It is a build document, not permission to publish.

## Visual system

| Token | Value | Use |
| --- | --- | --- |
| Deep maroon | `#361019` | Footer and darkest surfaces |
| Temple maroon | `#5B1827` | Header, feature surfaces, primary buttons |
| Saffron | `#E39A16` | Small accents and labels |
| Soft gold | `#F4D486` | Primary public call-to-action and devotional accents |
| Warm cream | `#FFFCF6` | Page background |
| Paper | `#FFFEFA` | Cards |
| Ink | `#2D2421` | Body copy |
| Muted ink | `#6D625C` | Secondary copy |

Use a readable system sans serif for navigation and body copy and a restrained
serif for headings. Do not load a new third-party font until its privacy and
performance impact is reviewed. The lotus SVG in `public/assets` is an original
temporary development emblem; leadership must approve the official logo before
launch.

## Responsive frame

- Desktop content width: 1200px maximum
- Desktop: 1001px and wider
- Tablet: 621px to 1000px
- Mobile: 320px to 620px
- Minimum interactive target: 44px
- Visible keyboard focus on every link, button, field, menu, and embedded frame
- One shared header and footer across breakpoints
- Reduced-motion behavior for visitors who request it

## Pages

### Home `/`

1. Development banner in preview only
2. Header with Visit, Programs, Vidya, Seva, Support, About, and Member login
3. Welcome hero and Sunday Feast overview without unapproved times
4. Visit, Vidya, Seva, and Support shortcuts
5. First-visit overview
6. Core programs and approved live program feed
7. Three Vidya paths and member update explanation
8. Open seva feed
9. Approved campaign feed and contribution safeguards
10. Temple story and Founder-Ācārya section
11. Contact and separately consented Stay Connected action

### Visit `/visit`

Address, directions, first-visit expectations, prasadam overview, and an
explicit approval placeholder for hours, parking, accessibility, allergy, and
phone information.

### Programs `/programs`

Evergreen descriptions of Sunday Feast, Discover Yourself, Bharatanatyam, and
festivals followed by the approved Temple Operations feed. No manually copied
event calendar.

### Bhakti Vidya `/vidya`

Separate Gopal Vidya, Govinda Vidya, and Gauranga Vidya sections. Exact ages,
grades, terms, teachers, classroom rules, pickup rules, and schedules remain
unpublished until coordinators reconcile the conflicting current pages.

### Seva `/seva`

Evergreen service introduction, expectations, and the open-shift feed. Signup
continues on the public Temple Operations form; no Wix member directory.

### Support `/support`

Mission, approved campaigns, and contribution safeguards. Do not publish Zelle,
Venmo, PayPal, tax, donor-wall, matching, or receipt wording until finance and
leadership approval is recorded.

### About `/about`

Temple story, proposed mission summary, Founder-Ācārya, and a direct link to
Vedabase. Copy must receive a final temple content review.

### Contact `/contact-us`

Address, approved general email, directions, and the safe Stay Connected form.
Email and WhatsApp permission remain separate choices and every submission is
reviewed before import.

## Wix collaborator roles

| Role | Suggested access |
| --- | --- |
| Site owner | One accountable temple owner; billing and ownership only when needed |
| Website publisher | One or two nominated people who may publish after approval |
| Content editor | Edit public text and approved media; no billing, domain, or code access |
| Integration maintainer | Velo/API and embed settings; no finance-record or CRM access by default |

Website roles do not grant CRM access. CRM access remains nomination-based and
uses individual accounts with two-factor authentication.

## Acceptance checks

- Every old public URL resolves or redirects to an intentional new page.
- No 2023/2024 event appears as upcoming.
- Sunday Feast content occurs once and all times are confirmed.
- Footer email is `iskconofroundrock@gmail.com`.
- No public link exposes `crm`, review, approval, or staff routes.
- Dynamic empty, loading, success, and unavailable states are readable.
- All forms use fictional data in staging before approval.
- Headings are ordered, images have useful alternatives, focus is visible, and
  pages work at 320, 390, 768, 1280, and 1600 CSS pixels.
- Member login goes to the member portal, never to the staff CRM.
- Publishing and domain movement remain locked until the production checklist
  is signed.
