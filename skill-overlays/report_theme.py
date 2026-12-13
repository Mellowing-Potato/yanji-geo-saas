"""Shared Yanji Stone-White & Deep-Pine theme tokens for skill-overlay renderers.

Single source of truth for HTML/PDF/DOCX palette, editorial typography, and
print-safe CSS rules across all skill-overlay report scripts.
"""
from __future__ import annotations

# Palette — mirrors public/geo-tokens.css (Stone White & Deep Pine).
PAPER = "#FFFFFF"
CANVAS = "#F8F8F7"
SURFACE = "#FFFFFF"
SURFACE_SUBTLE = "#F2F3F2"
INK = "#171A18"
INK_SECONDARY = "#484E4A"
MUTED = "#5E6560"
STONE = "#7D8580"
BRAND = "#2D5F4C"
BRAND_HOVER = "#214738"
BRAND_SOFT = "#E7F0EC"
BRAND_RING = "#BFD4CB"
LINE = "#DFE1DF"
LINE_SOFT = "#EAECEB"
LINE_STRONG = "#C9CECA"
ACCENT_WARM = "#8A6228"
DANGER = "#9E2F2F"

# Bare 6-digit hex colors (uppercase) for OOXML / WordprocessingML.
HEX_PAPER = "FFFFFF"
HEX_CANVAS = "F8F8F7"
HEX_SURFACE_SUBTLE = "F2F3F2"
HEX_INK = "171A18"
HEX_INK_SECONDARY = "484E4A"
HEX_MUTED = "5E6560"
HEX_BRAND = "2D5F4C"
HEX_BRAND_HOVER = "214738"
HEX_BRAND_SOFT = "E7F0EC"
HEX_LINE = "DFE1DF"
HEX_LINE_SOFT = "EAECEB"
HEX_LINE_STRONG = "C9CECA"

# RGB tuples for python-docx RGBColor.
RGB_BRAND = (45, 95, 76)
RGB_INK = (23, 26, 24)
RGB_MUTED = (94, 101, 96)

# Typography stacks.
FONT_SANS = (
    '"Inter", -apple-system, BlinkMacSystemFont, "Source Han Sans SC", '
    '"Noto Sans CJK SC", "PingFang SC", "Microsoft YaHei", Arial, sans-serif'
)
FONT_SERIF = (
    '"Source Han Serif SC", "Noto Serif CJK SC", "Songti SC", '
    '"STSong", Georgia, serif'
)
FONT_MONO = '"JetBrains Mono", "SF Mono", ui-monospace, Consolas, monospace'

# Canonical :root custom properties (print-safe solid colors, zero rgba).
ROOT_CSS_VARS = (
    f"--paper:{PAPER};"
    f"--canvas:{CANVAS};"
    f"--surface:{SURFACE};"
    f"--surface-subtle:{SURFACE_SUBTLE};"
    f"--ink:{INK};"
    f"--ink-secondary:{INK_SECONDARY};"
    f"--muted:{MUTED};"
    f"--stone:{STONE};"
    f"--brand:{BRAND};"
    f"--brand-hover:{BRAND_HOVER};"
    f"--brand-soft:{BRAND_SOFT};"
    f"--brand-ring:{BRAND_RING};"
    f"--line:{LINE};"
    f"--line-soft:{LINE_SOFT};"
    f"--line-strong:{LINE_STRONG};"
    f"--accent-warm:{ACCENT_WARM};"
    f"--danger:{DANGER};"
)

# Shared editorial polish snippet (CJK upright emphasis, print pagination).
EDITORIAL_POLISH_CSS = (
    "em{font-style:normal;font-weight:600;color:var(--brand)}"
    "thead{display:table-header-group}"
    "tr{break-inside:avoid;page-break-inside:avoid}"
    "h1,h2,h3,h4{break-after:avoid;page-break-after:avoid}"
)

REQUIRED_HTML_TOKENS = (BRAND, CANVAS, PAPER, INK)


def has_yanji_brand_tokens(html_text: str) -> bool:
    """Return True when rendered HTML carries Yanji Stone-White & Deep-Pine tokens."""
    normalized = html_text.upper()
    return all(token in normalized for token in REQUIRED_HTML_TOKENS) and "RGBA(" not in normalized
