"""Settings for the CRM.

Everything that differs between a laptop and the server comes from the
environment, so the same code runs in both places. See app/README.md.
"""
import os
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent


def env_bool(name, default=False):
    return os.environ.get(name, str(default)).lower() in {"1", "true", "yes", "on"}


DEBUG = env_bool("CRM_DEBUG", False)
SECRET_KEY = os.environ.get("CRM_SECRET_KEY", "")
if not SECRET_KEY:
    if DEBUG or os.environ.get("CRM_TESTING"):
        SECRET_KEY = "dev-only-not-secret"
    else:
        raise RuntimeError("Set CRM_SECRET_KEY (or CRM_DEBUG=1 on a laptop).")

ALLOWED_HOSTS = [h for h in os.environ.get("CRM_ALLOWED_HOSTS", "localhost,127.0.0.1").split(",") if h]
CSRF_TRUSTED_ORIGINS = [o for o in os.environ.get("CRM_CSRF_ORIGINS", "").split(",") if o]

INSTALLED_APPS = [
    "django.contrib.admin",
    "django.contrib.auth",
    "django.contrib.contenttypes",
    "django.contrib.sessions",
    "django.contrib.messages",
    "django.contrib.staticfiles",
    "django.contrib.humanize",
    "core",
    "accounts",
    "people",
    "groups",
    "events",
    "finance",
    "comms",
    "reports",
    "api",
]

# Optional parts that plug themselves in (core/modules.py). Each organization
# switches them on in Settings. Add your own apps with CRM_EXTRA_APPS=app1,app2.
CRM_MODULES = ["memberships"]
INSTALLED_APPS += CRM_MODULES + [a for a in os.environ.get("CRM_EXTRA_APPS", "").split(",") if a]

MIDDLEWARE = [
    "django.middleware.security.SecurityMiddleware",
    "whitenoise.middleware.WhiteNoiseMiddleware",
    # Pages and exports go out compressed (a long list is about a tenth of its size on the wire).
    # After WhiteNoise, which serves static files it compressed ahead of time.
    "django.middleware.gzip.GZipMiddleware",
    "core.middleware.NoNulBytesMiddleware",
    "core.ratelimit.RateLimitMiddleware",
    "django.contrib.sessions.middleware.SessionMiddleware",
    "django.middleware.common.CommonMiddleware",
    "django.middleware.csrf.CsrfViewMiddleware",
    "django.contrib.auth.middleware.AuthenticationMiddleware",
    "django.contrib.messages.middleware.MessageMiddleware",
    "django.middleware.clickjacking.XFrameOptionsMiddleware",
    "core.middleware.CurrentUserMiddleware",
    "accounts.middleware.LoginRequiredMiddleware",
    "core.sections.SectionMiddleware",
]

ROOT_URLCONF = "config.urls"

TEMPLATES = [
    {
        "BACKEND": "django.template.backends.django.DjangoTemplates",
        "DIRS": [BASE_DIR / "templates"],
        "APP_DIRS": True,
        "OPTIONS": {
            "context_processors": [
                "django.template.context_processors.request",
                "django.contrib.auth.context_processors.auth",
                "django.contrib.messages.context_processors.messages",
                "core.context.org",
            ],
            # Takes the place of the built-in `date` filter so dates follow the organization's country.
            "builtins": ["core.templatetags.localdates"],
        },
    },
]

WSGI_APPLICATION = "config.wsgi.application"

# Postgres in production (CRM_DATABASE_URL=postgres://user:pass@host:5432/name),
# SQLite on a laptop and in tests.
_db_url = os.environ.get("CRM_DATABASE_URL", "")
if _db_url.startswith("postgres"):
    from urllib.parse import unquote, urlparse

    _u = urlparse(_db_url)
    DATABASES = {
        "default": {
            "ENGINE": "django.db.backends.postgresql",
            "NAME": _u.path.lstrip("/"),
            "USER": unquote(_u.username or ""),
            "PASSWORD": unquote(_u.password or ""),
            "HOST": _u.hostname or "",
            "PORT": str(_u.port or 5432),
            "CONN_MAX_AGE": 60,
        }
    }
else:
    DATABASES = {
        "default": {
            "ENGINE": "django.db.backends.sqlite3",
            "NAME": os.environ.get("CRM_SQLITE_PATH", str(BASE_DIR / "crm.sqlite3")),
        }
    }

AUTH_PASSWORD_VALIDATORS = [
    {"NAME": "django.contrib.auth.password_validation.UserAttributeSimilarityValidator"},
    {"NAME": "django.contrib.auth.password_validation.MinimumLengthValidator", "OPTIONS": {"min_length": 10}},
    {"NAME": "django.contrib.auth.password_validation.CommonPasswordValidator"},
    {"NAME": "django.contrib.auth.password_validation.NumericPasswordValidator"},
]

LANGUAGE_CODE = "en-us"
# The zone used outside a request and for a new settings row. Each organization picks its own in Settings.
TIME_ZONE = os.environ.get("CRM_TIME_ZONE", "America/Chicago")
USE_I18N = False
USE_TZ = True

STATIC_URL = "static/"
STATIC_ROOT = BASE_DIR / "staticfiles"
STATICFILES_DIRS = [BASE_DIR / "static"]
STORAGES = {
    "default": {"BACKEND": "django.core.files.storage.FileSystemStorage"},
    "staticfiles": {"BACKEND": "whitenoise.storage.CompressedManifestStaticFilesStorage" if not (DEBUG or os.environ.get("CRM_TESTING")) else "django.contrib.staticfiles.storage.StaticFilesStorage"},
}
MEDIA_URL = "media/"
MEDIA_ROOT = Path(os.environ.get("CRM_MEDIA_ROOT", str(BASE_DIR / "media")))

DEFAULT_AUTO_FIELD = "django.db.models.BigAutoField"
LOGIN_URL = "accounts:login"
LOGIN_REDIRECT_URL = "core:today"
LOGOUT_REDIRECT_URL = "accounts:login"

SESSION_COOKIE_AGE = 60 * 60 * 12
SESSION_COOKIE_HTTPONLY = True
SESSION_COOKIE_SECURE = not DEBUG and not os.environ.get("CRM_TESTING")
CSRF_COOKIE_SECURE = SESSION_COOKIE_SECURE
SECURE_CONTENT_TYPE_NOSNIFF = True
X_FRAME_OPTIONS = "DENY"
# Sign-in, codes, setup, the giving page and the API are slowed down per address (core/ratelimit.py).
BEHIND_PROXY = env_bool("CRM_BEHIND_PROXY")
RATE_LIMITS_ON = os.environ.get("CRM_RATE_LIMITS", "1") != "0" and not os.environ.get("CRM_TESTING")

if BEHIND_PROXY:
    SECURE_PROXY_SSL_HEADER = ("HTTP_X_FORWARDED_PROTO", "https")

# Two-factor sign-in is required for every staff account unless turned off
# for a laptop with CRM_REQUIRE_2FA=0.
REQUIRE_2FA = env_bool("CRM_REQUIRE_2FA", not DEBUG)

EMAIL_BACKEND = os.environ.get(
    "CRM_EMAIL_BACKEND",
    "django.core.mail.backends.console.EmailBackend" if DEBUG else "django.core.mail.backends.smtp.EmailBackend",
)
EMAIL_HOST = os.environ.get("CRM_EMAIL_HOST", "")
EMAIL_PORT = int(os.environ.get("CRM_EMAIL_PORT", "587"))
EMAIL_HOST_USER = os.environ.get("CRM_EMAIL_USER", "")
EMAIL_HOST_PASSWORD = os.environ.get("CRM_EMAIL_PASSWORD", "")
EMAIL_USE_TLS = env_bool("CRM_EMAIL_TLS", True)
DEFAULT_FROM_EMAIL = os.environ.get("CRM_EMAIL_FROM", "CRM <no-reply@localhost>")

LOGGING = {
    "version": 1,
    "disable_existing_loggers": False,
    "handlers": {"console": {"class": "logging.StreamHandler"}},
    "root": {"handlers": ["console"], "level": os.environ.get("CRM_LOG_LEVEL", "INFO")},
}
