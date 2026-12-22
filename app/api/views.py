"""The JSON API at /api/v1/.

    Authorization: Bearer crm_...

A token is made in Admin > API tokens and can do what staff with its roles
can do. Lists are paged (?page=, ?per_page= up to 200) and take ?q= and the
filters each resource lists at /api/v1/. Create with POST and change with
PATCH, sending JSON. Nothing is deleted through the API.
"""
import json
from functools import wraps

from django.core.exceptions import ValidationError
from django.core.paginator import Paginator
from django.db.models import Q
from django.http import JsonResponse
from django.utils import timezone
from django.views.decorators.csrf import csrf_exempt

from accounts.roles import _CAPS
from core import modules
from core.middleware import set_via
from core.models import OrgSettings
from core.sections import off_capabilities, off_keys

from .models import ApiToken
from .resources import BUILT_IN, SECTION_OF

PER_PAGE, MAX_PER_PAGE = 50, 200


def error(status, message, **more):
    return JsonResponse({"error": message, **more}, status=status)


def token_can(token, cap):
    if not cap:
        return True
    return bool(set(token.roles) & _CAPS.get(cap, set())) and cap not in off_capabilities()


def resources():
    off = off_keys()
    out = {r.name: r for r in BUILT_IN if SECTION_OF.get(r.name) not in off}
    out.update(modules.api_resources(off))
    return out


def with_token(view):
    @csrf_exempt
    @wraps(view)
    def wrapped(request, *args, **kwargs):
        scheme, _, key = request.headers.get("Authorization", "").partition(" ")
        token = ApiToken.find(key.strip()) if scheme.lower() == "bearer" else None
        if token is None:
            response = error(401, "Send a valid token: Authorization: Bearer crm_...")
            response["WWW-Authenticate"] = "Bearer"
            return response
        now = timezone.now()
        if not token.last_used_at or (now - token.last_used_at).total_seconds() > 300:
            ApiToken.objects.filter(pk=token.pk).update(last_used_at=now)
        request.api_token = token
        set_via(f"API: {token.name}")
        return view(request, *args, **kwargs)

    return wrapped


def _body(request):
    try:
        data = json.loads(request.body or b"{}")
    except ValueError:
        return None
    return data if isinstance(data, dict) else None


@with_token
def index(request):
    org = OrgSettings.load()
    listing = {}
    for name, r in resources().items():
        if token_can(request.api_token, r.read):
            listing[name] = {
                "url": request.build_absolute_uri(f"{name}/"), "filters": sorted(r.filters), "search": bool(r.search),
                "write": bool(r.form) and token_can(request.api_token, r.write),
                "fields": sorted(r.form.base_fields) if r.form else [],
            }
    return JsonResponse({"organization": org.name, "version": 1, "token": request.api_token.name, "resources": listing})


def _resource(request, name, write=False):
    r = resources().get(name)
    if r is None:
        return None, error(404, f"No resource called {name}.")
    if not token_can(request.api_token, r.read) or (write and not (r.form and r.write and token_can(request.api_token, r.write))):
        return None, error(403, f"This token can't {'change' if write else 'read'} {name}.")
    return r, None


def _save(r, data, instance=None):
    if instance is not None:
        # PATCH: fields that aren't sent keep their value.
        current = r.form(instance=instance).initial
        data = {**{k: v for k, v in current.items() if v is not None}, **data}
    unknown = sorted(set(data) - set(r.form.base_fields))
    nested = sorted(k for k, v in data.items() if isinstance(v, (dict, list)) and k in r.form.base_fields)
    form = r.form(data, instance=instance)
    if unknown or nested or not form.is_valid():
        fields = {k: [str(e) for e in v] for k, v in form.errors.items()} if not (unknown or nested) else {}
        for k in unknown:
            fields[k] = ["Not a field you can set."]
        for k in nested:
            fields[k] = ["Send one value here: text, a number, true or false."]
        return None, error(400, "Some fields need fixing.", fields=fields)
    return form.save(), None


@with_token
def collection(request, name):
    if request.method not in {"GET", "POST"}:
        return error(405, "Use GET or POST.")
    r, problem = _resource(request, name, write=request.method == "POST")
    if problem:
        return problem
    if request.method == "POST":
        data = _body(request)
        if data is None:
            return error(400, "Send a JSON object.")
        obj, problem = _save(r, data)
        return problem or JsonResponse(r.serialize(obj), status=201)
    qs = r.queryset().order_by(*r.order)
    for param, lookup in r.filters.items():
        if request.GET.get(param):
            try:
                qs = qs.filter(**{lookup: request.GET[param]})
            except (ValueError, TypeError, ValidationError):  # a bad date or number in a filter
                return error(400, f"Can't use {param}={request.GET[param]}.")
    q = request.GET.get("q", "").strip()
    if q and r.search:
        match = Q()
        for f in r.search:
            match |= Q(**{f"{f}__icontains": q})
        qs = qs.filter(match)
    try:
        per_page = max(1, min(int(request.GET.get("per_page", PER_PAGE)), MAX_PER_PAGE))
    except ValueError:
        per_page = PER_PAGE
    page = Paginator(qs, per_page).get_page(request.GET.get("page"))
    return JsonResponse({"count": page.paginator.count, "page": page.number, "pages": page.paginator.num_pages,
                         "results": [r.serialize(o) for o in page]})


@with_token
def item(request, name, pk):
    if request.method not in {"GET", "PATCH"}:
        return error(405, "Use GET or PATCH.")
    r, problem = _resource(request, name, write=request.method == "PATCH")
    if problem:
        return problem
    obj = r.queryset().filter(pk=pk).first()
    if obj is None:
        return error(404, f"No {name} record {pk}.")
    if request.method == "PATCH":
        data = _body(request)
        if data is None:
            return error(400, "Send a JSON object.")
        obj, problem = _save(r, data, instance=obj)
        if problem:
            return problem
    return JsonResponse(r.serialize(obj))
