from django.shortcuts import render


def index(request, **kwargs):
    return render(request, "core/coming_soon.html", {"title": "finance".capitalize()})
