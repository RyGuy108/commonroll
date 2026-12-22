"""The organization's colour: checking it reads well and deriving the two shades the stylesheet needs."""
import re

DEFAULT = "#7b1e2b"
_HEX = re.compile(r"^#[0-9a-fA-F]{6}$")


def parse(value):
    value = (value or "").strip()
    if not _HEX.match(value):
        return None
    return tuple(int(value[i:i + 2], 16) for i in (1, 3, 5))


def _luminance(rgb):
    def channel(c):
        c /= 255
        return c / 12.92 if c <= 0.03928 else ((c + 0.055) / 1.055) ** 2.4

    r, g, b = (channel(c) for c in rgb)
    return 0.2126 * r + 0.7152 * g + 0.0722 * b


def contrast_with_white(rgb):
    """WCAG contrast ratio of white text on this colour; 4.5 is the minimum for body text."""
    return 1.05 / (_luminance(rgb) + 0.05)


def _mix(rgb, other, amount):
    return "#" + "".join(f"{round(c + (o - c) * amount):02x}" for c, o in zip(rgb, other))


def shades(value):
    rgb = parse(value) or parse(DEFAULT)
    return _mix(rgb, rgb, 0), _mix(rgb, (0, 0, 0), 0.25), _mix(rgb, (255, 255, 255), 0.88)


# The plain mark shown until an organization uploads its own logo, drawn in its colour.
_MARK = """<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" role="img" aria-hidden="true">
  <rect x="2" y="2" width="28" height="28" rx="7" fill="#7b1e2b"/>
  <circle cx="12" cy="13" r="3.6" fill="#fffdfa"/>
  <circle cx="21" cy="14.2" r="2.8" fill="#fffdfa" opacity=".8"/>
  <path d="M5.5 25c.6-4.2 3.2-6.4 6.5-6.4s5.9 2.2 6.5 6.4z" fill="#fffdfa"/>
  <path d="M19.4 25c-.2-2-.9-3.6-2-4.9 1-.6 2.200-.9 3.6-.9 2.800 0 4.900 1.900 5.500 5.800z" fill="#fffdfa" opacity=".8"/>
</svg>"""


def default_mark(value):
    return _MARK.replace("#7b1e2b", shades(value)[0])
