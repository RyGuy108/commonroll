"""Contact import: read a CSV, tidy it, find duplicates, then save only what an admin approved.

Rules the temple agreed on (CONTACT_IMPORT.md on the churchcrm-final branch):
- Email OK and Text OK come only from an explicit consent column that says yes.
- A generic "Consent" column is ambiguous, so it sets nothing and is flagged.
- Being in a WhatsApp group is not consent.
- Photo OK is never set by an import.
- Updating someone never erases what's on file: blanks are filled, consent
  can be turned on but never off.
"""
import csv
import io
import re

from django.db import transaction
from django.db.models.functions import Lower

from core.choices import default_status

from .forms import digits, normalize_phone
from .models import Family, Person

SOURCES = [
    ("email-list", "Email list"),
    ("google-sheets", "Google Sheets"),
    ("whatsapp", "WhatsApp roster"),
    ("other", "Other"),
]
MAX_ROWS = 10000

# Header variants, compared with everything but letters and digits removed.
HEADERS = {
    "first_name": ["firstname", "first", "givenname"],
    "last_name": ["lastname", "last", "surname", "familyname"],
    "full_name": ["fullname", "name", "contactname", "displayname"],
    "email": ["email", "emailaddress", "mail"],
    "mobile": ["mobilephone", "mobile", "mobilenumber", "phone", "phonenumber", "cell", "cellphone", "whatsappnumber", "whatsapp"],
    "address1": ["address", "address1", "addressline1", "streetaddress", "street"],
    "address2": ["address2", "addressline2"],
    "city": ["city", "town"],
    "state": ["state", "province", "region"],
    "zip_code": ["zip", "zipcode", "postalcode", "postcode"],
    "country": ["country"],
    "email_consent": ["emailconsent", "emailoptin", "emailsubscriptionstatus", "subscriptionstatus", "emailok"],
    "text_consent": ["whatsappconsent", "whatsappoptin", "messagingconsent", "textconsent", "smsconsent", "textok"],
    "generic_consent": ["consent", "optin"],
}
YES = {"yes", "y", "true", "1", "confirmed", "subscribed", "opted in", "opt in", "optin", "agreed"}
NO = {"no", "n", "false", "0", "declined", "unsubscribed", "opted out", "opt out", "optout", "cleaned"}
FILL_FIELDS = ["first_name", "last_name", "email", "mobile"]
ADDRESS_FIELDS = ["address1", "address2", "city", "state", "zip_code", "country"]


class ImportError_(ValueError):
    pass


def _key(header):
    return re.sub(r"[^a-z0-9]", "", (header or "").lower())


def map_headers(headers):
    """Map our field names to the column index in the file."""
    lookup = {_key(h): i for i, h in enumerate(headers) if h}
    found = {}
    for field, variants in HEADERS.items():
        for v in variants:
            if v in lookup:
                found[field] = lookup[v]
                break
    return found


def consent_value(raw):
    v = re.sub(r"[\s_-]+", " ", (raw or "").strip().lower())
    if not v:
        return ""
    if v in YES:
        return "yes"
    if v in NO:
        return "no"
    return "unclear"


def decode(data):
    for enc in ("utf-8-sig", "cp1252"):
        try:
            return data.decode(enc)
        except UnicodeDecodeError:
            continue
    return data.decode("latin-1")


def parse(data, source):
    """Read CSV bytes into tidy rows, merged inside the file. Raises ImportError_ for an unusable file."""
    text = decode(data)
    try:
        dialect = csv.Sniffer().sniff(text[:4096], delimiters=",;\t")
    except csv.Error:
        dialect = csv.excel
    reader = csv.reader(io.StringIO(text), dialect)
    try:
        headers = next(reader)
    except StopIteration:
        raise ImportError_("The file is empty.")
    cols = map_headers(headers)
    if not ({"first_name", "full_name"} & set(cols)):
        raise ImportError_("No name column found. Use First Name and Last Name, or Full Name.")
    if not ({"email", "mobile"} & set(cols)):
        raise ImportError_("No email or phone column found.")

    rows = []
    for line_no, raw in enumerate(reader, start=2):
        if not any(c.strip() for c in raw):
            continue
        if len(rows) >= MAX_ROWS:
            raise ImportError_(f"The file has more than {MAX_ROWS} rows. Split it into smaller files.")
        rows.append(_tidy(raw, cols, source, line_no))
    if not rows:
        raise ImportError_("The file has a header but no rows.")
    used = set(cols.values())
    ignored = [h.strip() for i, h in enumerate(headers) if i not in used and h.strip()]
    return _merge(rows), ignored


def _cell(raw, cols, field):
    i = cols.get(field)
    return raw[i].strip() if i is not None and i < len(raw) else ""


def _tidy(raw, cols, source, line_no):
    first, last = _cell(raw, cols, "first_name"), _cell(raw, cols, "last_name")
    if not first and not last:
        full = " ".join(_cell(raw, cols, "full_name").split())
        if full:
            parts = full.rsplit(" ", 1)
            first, last = (parts[0], parts[1]) if len(parts) == 2 else (parts[0], "")
    email = _cell(raw, cols, "email").lower()
    mobile = normalize_phone(_cell(raw, cols, "mobile"))
    row = {
        "lines": [line_no],
        "first_name": first,
        "last_name": last,
        "email": email,
        "mobile": mobile,
        "email_consent": consent_value(_cell(raw, cols, "email_consent")),
        "text_consent": consent_value(_cell(raw, cols, "text_consent")),
        "flags": [],
    }
    for f in ADDRESS_FIELDS:
        row[f] = _cell(raw, cols, f)
    if row["country"].lower() in {"united states", "usa", "us", "u.s.", "u.s.a."}:
        row["country"] = "US"
    if email and not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", email):
        row["flags"].append(f"Email {email} doesn't look like an address; left out.")
        row["email"] = ""
    if _cell(raw, cols, "generic_consent"):
        row["flags"].append("The file's general Consent column doesn't say if it's for email or texts, so neither was set.")
    for name, label in (("email_consent", "Email consent"), ("text_consent", "Text consent")):
        if row[name] == "unclear":
            row["flags"].append(f"{label} says “{_cell(raw, cols, name)}”, which isn't a clear yes or no.")
            row[name] = ""
    if source == "whatsapp" and row["text_consent"] != "yes":
        row["flags"].append("Being in a WhatsApp group isn't consent to texts, so Text OK is not set.")
    return row


def _differs(field, a, b):
    if field == "mobile":
        return digits(a)[-10:] != digits(b)[-10:]
    return a != b


def _merge(rows):
    """Merge rows inside the file that share an email or a phone number."""
    parent = list(range(len(rows)))

    def find(i):
        while parent[i] != i:
            parent[i] = parent[parent[i]]
            i = parent[i]
        return i

    seen = {}
    for i, r in enumerate(rows):
        keys = []
        if r["email"]:
            keys.append("e:" + r["email"])
        d = digits(r["mobile"])[-10:]
        if len(d) >= 7:
            keys.append("p:" + d)
        for k in keys:
            if k in seen:
                parent[find(i)] = find(seen[k])
            else:
                seen[k] = i
    groups = {}
    for i in range(len(rows)):
        groups.setdefault(find(i), []).append(rows[i])
    merged = []
    for members in groups.values():
        base = dict(members[0], flags=list(members[0]["flags"]), lines=list(members[0]["lines"]))
        for other in members[1:]:
            base["lines"] += other["lines"]
            for f in FILL_FIELDS + ADDRESS_FIELDS:
                if not base[f] and other[f]:
                    base[f] = other[f]
                elif f in ("email", "mobile") and other[f] and _differs(f, base[f], other[f]):
                    base["flags"].append(f"Line {other['lines'][0]} has another {'email' if f == 'email' else 'phone'}, {other[f]}; kept {base[f]}.")
            for c in ("email_consent", "text_consent"):
                a, b = base[c], other[c]
                if a == "conflict":
                    continue
                if a and b and a != b:
                    base["flags"].append(f"Rows in this file disagree on {'email' if c == 'email_consent' else 'text'} consent, so it was not set.")
                    base[c] = "conflict"
                elif not a:
                    base[c] = b
            for flag in other["flags"]:
                if flag not in base["flags"]:
                    base["flags"].append(flag)
        for c in ("email_consent", "text_consent"):
            if base[c] == "conflict":
                base[c] = ""
        if len(members) > 1:
            base["flags"].insert(0, f"{len(members)} rows in the file merged (lines {', '.join(map(str, base['lines']))}).")
        merged.append(base)
    merged.sort(key=lambda r: r["lines"][0])
    for n, r in enumerate(merged):
        r["i"] = n
    return merged


def match_existing(rows):
    """Find people already on file by email or phone digits, and suggest new / update / skip."""
    emails = {r["email"] for r in rows if r["email"]}
    by_email = {}
    if emails:
        for p in Person.objects.annotate(e=Lower("email")).filter(e__in=emails).only("id", "first_name", "last_name", "email", "email_ok", "text_ok"):
            by_email.setdefault(p.e, p)
    by_phone = {}
    wanted = {digits(r["mobile"])[-10:] for r in rows if len(digits(r["mobile"])[-10:]) >= 7}
    if wanted:
        for p in Person.objects.exclude(phone_digits="").only("id", "first_name", "last_name", "phone_digits", "email_ok", "text_ok"):
            for d in p.phone_digits.split():
                if d in wanted:
                    by_phone.setdefault(d, p)
    for r in rows:
        r["match"] = None
        d = digits(r["mobile"])[-10:]
        pe = by_email.get(r["email"]) if r["email"] else None
        pp = by_phone.get(d) if len(d) >= 7 else None
        person = pe or pp
        if pe and pp and pe.pk != pp.pk:
            r["flags"].append(f"Email matches {pe.full_name} (#{pe.pk}) but phone matches {pp.full_name} (#{pp.pk}).")
        if person:
            r["match"] = {"id": person.pk, "name": person.full_name, "by": "email" if pe else "phone"}
            if r["email_consent"] == "no" and person.email_ok:
                r["flags"].append("File says no to email, but their record has Email OK. Left on; change it by hand if needed.")
            if r["text_consent"] == "no" and person.text_ok:
                r["flags"].append("File says no to texts, but their record has Text OK. Left on; change it by hand if needed.")
        if not r["first_name"] or not (r["email"] or r["mobile"]):
            r["suggested"] = "skip"
            r["skip_reason"] = "No name" if not r["first_name"] else "No email or phone"
        else:
            r["suggested"] = "update" if person else "new"
            r["skip_reason"] = ""
        r["action"] = r["suggested"]
    return rows


def allowed_actions(row):
    if row.get("skip_reason") == "No name":
        return ["skip"]
    return (["update"] if row.get("match") else []) + ["new", "skip"]


def _family_for(person, row, counts):
    """Addresses live on the family. Fill a family's blanks, or start one if they have none."""
    if not any(row.get(f) for f in ADDRESS_FIELDS if f != "country"):
        return
    if person.family_id:
        fam = person.family
        changed = False
        for f in ADDRESS_FIELDS:
            if not getattr(fam, f) and row.get(f):
                setattr(fam, f, row[f])
                changed = True
        if changed:
            fam.save()
        return
    fam = Family.objects.create(
        name=f"{person.last_name or person.first_name} family", **{f: row.get(f, "") for f in ADDRESS_FIELDS if row.get(f)}
    )
    person.family = fam
    person.family_role = person.family_role or "head"
    person.save(update_fields=["family", "family_role"])
    counts["families"] += 1


def commit(batch, choices):
    """Save the approved rows in one transaction. `choices` maps row index to new / update / skip."""
    counts = {"created": 0, "updated": 0, "unchanged": 0, "skipped": 0, "families": 0}
    rows = batch.rows
    with transaction.atomic():
        for r in rows:
            action = choices.get(r["i"], r["action"])
            if action not in allowed_actions(r):
                action = "skip"
            r["action"] = action
            if action == "skip":
                counts["skipped"] += 1
                continue
            if action == "new":
                person = Person.objects.create(
                    first_name=r["first_name"][:80],
                    last_name=r["last_name"][:80],
                    email=r["email"],
                    mobile=r["mobile"][:30],
                    status=default_status(),
                    contact_source=batch.source,
                    email_ok=r["email_consent"] == "yes" and bool(r["email"]),
                    text_ok=r["text_consent"] == "yes" and bool(r["mobile"]),
                )
                counts["created"] += 1
                r["result_id"] = person.pk
                _family_for(person, r, counts)
                continue
            person = Person.objects.select_related("family").filter(pk=r["match"]["id"]).first()
            if person is None:
                counts["skipped"] += 1
                r["action"] = "skip"
                continue
            changed = []
            for f in FILL_FIELDS:
                if not getattr(person, f) and r[f]:
                    setattr(person, f, r[f])
                    changed.append(f)
            if r["email_consent"] == "yes" and not person.email_ok and person.email:
                person.email_ok = True
                changed.append("email_ok")
            if r["text_consent"] == "yes" and not person.text_ok and person.mobile:
                person.text_ok = True
                changed.append("text_ok")
            if not person.contact_source and batch.source:
                person.contact_source = batch.source
                changed.append("contact_source")
            if changed:
                person.save()
                counts["updated"] += 1
            else:
                counts["unchanged"] += 1
            r["result_id"] = person.pk
            _family_for(person, r, counts)
        batch.rows = rows
        batch.result = counts
        batch.state = "done"
        batch.save(update_fields=["rows", "result", "state"])
    return counts
