"""Regression guards ensuring all skill-overlay renderers share Yanji Stone-White & Deep-Pine."""
from __future__ import annotations

import json
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OVERLAYS = ROOT / "skill-overlays"
if str(OVERLAYS) not in sys.path:
    sys.path.insert(0, str(OVERLAYS))

import report_theme as theme

RENDERER_SCRIPTS = sorted(OVERLAYS.glob("*/scripts/render_*.py"))

# Legacy Kami ink-blue/parchment & pre-v0.1.3 palette hex values that must not reappear.
LEGACY_HEX_RE = re.compile(
    r"(#?1B365D|#?f5f4ed|#?faf9f5|#?3F7A61|#?F7F4ED|#?223E36|#?F4F0E6|#?D2C8BC|#?E8E5DA|#?E0DDD2|#?EEF2F7)",
    re.IGNORECASE,
)


class SkillOverlaysBrandThemeTest(unittest.TestCase):
    def test_shared_theme_module_declares_yanji_stone_pine_tokens(self) -> None:
        self.assertEqual("#2D5F4C", theme.BRAND)
        self.assertEqual("#F8F8F7", theme.CANVAS)
        self.assertEqual("#FFFFFF", theme.PAPER)
        self.assertEqual("#171A18", theme.INK)
        self.assertTrue(theme.has_yanji_brand_tokens(f":root{{{theme.ROOT_CSS_VARS}}}"))
        self.assertFalse(theme.has_yanji_brand_tokens(":root{--brand:#1B365D;--paper:#FFFFFF}"))
        self.assertFalse(
            theme.has_yanji_brand_tokens(f":root{{{theme.ROOT_CSS_VARS}}} .x{{color:rgba(0,0,0,.1)}}")
        )

    def test_all_ten_overlay_renderers_import_theme_and_drop_legacy_palettes(self) -> None:
        self.assertEqual(10, len(RENDERER_SCRIPTS), f"Expected 10 overlay renderers, got {RENDERER_SCRIPTS}")

        for script in RENDERER_SCRIPTS:
            source = script.read_text(encoding="utf-8")
            rel = script.relative_to(ROOT).as_posix()
            self.assertIn("import report_theme as theme", source, f"{rel} must import report_theme")
            self.assertNotIn("scroll-behavior", source, f"{rel} must not use scroll-behavior: smooth")
            self.assertNotRegex(
                source,
                r'eyebrow">Yao GEO |class="k">Yao GEO |"Yao GEO Content Refiner"',
                f"{rel} must use Yanji eyebrow label instead of upstream Yao GEO label",
            )

            for lineno, line in enumerate(source.splitlines(), start=1):
                stripped = line.lstrip()
                if stripped.startswith("#"):
                    continue
                if LEGACY_HEX_RE.search(line):
                    self.fail(f"{rel}:{lineno} still contains legacy palette hex: {line.strip()}")
                if "rgba(" in line.lower() and "not in" not in line and "rgba" not in line.split('"')[0].lower():
                    # Only explicit rgba-prohibition checks may mention rgba(.
                    if '"rgba("' not in line and "'rgba('" not in line:
                        self.fail(f"{rel}:{lineno} contains print-unsafe rgba(): {line.strip()}")

    def test_external_quality_contracts_remain_intact(self) -> None:
        explainer = (
            OVERLAYS / "yao-geo-explainer-builder/scripts/render_yao_geo_explainer_builder.py"
        ).read_text(encoding="utf-8")
        self.assertIn('"html_kami_fonts_packaged"', explainer)
        self.assertIn("subset_map = subset_fonts(html_doc, html_dir)", explainer)
        self.assertIn("/usr/share/fonts/noto/NotoSerifCJK-Regular.ttc", explainer)

        panorama = (
            OVERLAYS / "yao-geo-panorama-audit/scripts/render_panorama.py"
        ).read_text(encoding="utf-8")
        self.assertIn("def _normalize_pairs(", panorama)

    def test_rendered_panorama_and_title_reports_carry_deep_pine_tokens_and_pass_gates(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root_tmp = Path(tmp)

            pan_out = root_tmp / "panorama"
            subprocess.run(
                [
                    sys.executable,
                    str(OVERLAYS / "yao-geo-panorama-audit/scripts/render_panorama.py"),
                    "--input",
                    str(OVERLAYS / "yao-geo-panorama-audit/examples/lingxu-synthetic-panorama/report_input.json"),
                    "--output-dir",
                    str(pan_out),
                ],
                check=True,
                capture_output=True,
                text=True,
            )
            pan_html = (pan_out / "deliverables/html-package/index.html").read_text(encoding="utf-8")
            self.assertTrue(theme.has_yanji_brand_tokens(pan_html))
            self.assertNotIn("#3F7A61", pan_html)
            self.assertNotIn("#F7F4ED", pan_html)
            pan_quality = json.loads((pan_out / "quality-report.json").read_text(encoding="utf-8"))
            self.assertTrue(pan_quality["passed"], pan_quality)

            title_out = root_tmp / "title"
            subprocess.run(
                [
                    sys.executable,
                    str(OVERLAYS / "yao-geo-title-optimizer/scripts/render_yao_geo_title_optimizer.py"),
                    "--input",
                    str(OVERLAYS / "yao-geo-title-optimizer/examples/compact/report_input.json"),
                    "--output-dir",
                    str(title_out),
                ],
                check=True,
                capture_output=True,
                text=True,
            )
            title_html = next(title_out.glob("*.html")).read_text(encoding="utf-8")
            self.assertTrue(theme.has_yanji_brand_tokens(title_html))
            self.assertNotIn("#1B365D", title_html)
            self.assertNotIn("#f5f4ed", title_html.lower())
            title_quality = json.loads((title_out / "quality-report.json").read_text(encoding="utf-8"))
            self.assertTrue(title_quality["passed"], title_quality)


if __name__ == "__main__":
    unittest.main()
