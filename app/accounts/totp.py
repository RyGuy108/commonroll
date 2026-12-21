"""Time-based one-time codes (RFC 6238), the kind authenticator apps show."""
import base64
import hashlib
import hmac
import secrets
import struct
import time
from urllib.parse import quote


def new_secret():
    return base64.b32encode(secrets.token_bytes(20)).decode().rstrip("=")


def _code(secret, counter, digits=6):
    key = base64.b32decode(secret + "=" * (-len(secret) % 8), casefold=True)
    digest = hmac.new(key, struct.pack(">Q", counter), hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    value = struct.unpack(">I", digest[offset : offset + 4])[0] & 0x7FFFFFFF
    return str(value % 10**digits).zfill(digits)


def now_code(secret, at=None):
    return _code(secret, int((at or time.time()) // 30))


def verify(secret, code, at=None, window=1):
    """True if `code` matches this 30-second step or one step either side.

    Returns the matched step so callers can refuse a code used twice."""
    code = (code or "").replace(" ", "").strip()
    if not secret or not code.isdigit() or len(code) != 6:
        return None
    step = int((at or time.time()) // 30)
    for delta in range(-window, window + 1):
        if hmac.compare_digest(_code(secret, step + delta), code):
            return step + delta
    return None


def provisioning_uri(secret, account, issuer="Temple CRM"):
    label = quote(f"{issuer}:{account}")
    return f"otpauth://totp/{label}?secret={secret}&issuer={quote(issuer)}"
