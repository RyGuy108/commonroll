"""Helpers shared by the test suites."""
from django.contrib.auth.models import Group, User


def make_user(username="vol", role=None, password="a-long-test-password"):
    user = User.objects.create_user(username=username, password=password, email=f"{username}@example.com")
    if role:
        user.groups.add(Group.objects.get_or_create(name=role)[0])
    return user


def sign_in(client, user):
    """Sign in and mark two-factor as done, like a real session after the code step."""
    client.force_login(user)
    session = client.session
    session["two_factor_ok"] = True
    session["password_ok"] = not user.staff.must_change_password if hasattr(user, "staff") else True
    session.save()
    return client


def settings_form_data(org, **changes):
    """What the Settings form would post for `org` as it stands, with `changes` applied."""
    from .forms import TempleSettingsForm

    data = {}
    for name in TempleSettingsForm.Meta.fields:
        value = getattr(org, name)
        if isinstance(value, bool):
            if value:
                data[name] = "on"
        else:
            data[name] = "" if value is None else value
    for name, value in changes.items():
        if value is False:
            data.pop(name, None)
        else:
            data[name] = "on" if value is True else value
    return data
