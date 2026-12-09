#!/usr/bin/env python3
"""Regression tests for yanji-geo-* output filenames in skill overlay renderers."""

import importlib.util
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
BRAND_GRAPH_SCRIPT = ROOT / "skill-overlays/yao-geo-brand-graph/scripts/render_yao_geo_brand_graph.py"
PAGE_BLUEPRINT_SCRIPT = ROOT / "skill-overlays/yao-geo-page-blueprint/scripts/render_yao_geo_page_blueprint.py"


def load_module(path: Path, name: str):
    spec = importlib.util.spec_from_file_location(name, path)
    assert spec and spec.loader
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class ExportFilenamePrefixTest(unittest.TestCase):
    def test_page_blueprint_slugify_uses_yanji_geo_prefix_and_strips_yao_geo(self) -> None:
        mod = load_module(PAGE_BLUEPRINT_SCRIPT, "page_blueprint_renderer")
        self.assertEqual("yanji-geo-page-blueprint", mod.slugify("中文品牌名称"))
        self.assertEqual("yanji-geo-acme", mod.slugify("Acme"))
        self.assertEqual("yanji-geo-acme-page", mod.slugify("yao-geo-acme-page"))
        self.assertEqual("yanji-geo-acme-page", mod.slugify("yanji-geo-acme-page"))
        self.assertNotIn("yao-geo", mod.slugify("yao-geo-page-blueprint"))

    def test_brand_graph_main_writes_yanji_geo_prefixed_outputs(self) -> None:
        fixture = {
            "brand_name": "青岚协作",
            "slug": "yao-geo-qinglan",
            "title": "青岚协作知识图谱报告",
            "scope": "品牌官网与核心产品",
            "report_date": "2026-12-09",
            "executive_summary": ["摘要内容"],
            "entities": [
                {
                    "id": "E1",
                    "name": "青岚协作",
                    "type": "品牌",
                    "aliases": [],
                    "description": "企业协作软件",
                    "source_ids": ["S1"],
                    "confidence": "官方事实",
                    "privacy_review": "公开",
                }
            ],
            "relations": [],
            "evidence": [
                {
                    "id": "S1",
                    "source_type": "官网",
                    "title": "官网说明",
                    "locator": "https://example.com/about",
                    "date": "2026-12-09",
                    "claim": "企业协作软件",
                    "verification_status": "已核验",
                    "how_used": "核心定义",
                }
            ],
            "disambiguation": [],
            "trust_table": [],
            "mermaid": "graph TD\n  A[青岚协作]",
            "json_ld": {"@context": "https://schema.org", "@type": "Organization", "name": "青岚协作"},
            "triples": [],
            "page_recommendations": [],
            "open_issues": [],
        }
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            input_path = root / "report_input.json"
            out_dir = root / "out"
            input_path.write_text(json.dumps(fixture, ensure_ascii=False), encoding="utf-8")
            proc = subprocess.run(
                [sys.executable, str(BRAND_GRAPH_SCRIPT), "--input", str(input_path), "--output-dir", str(out_dir)],
                capture_output=True,
                text=True,
                check=False,
            )
            generated = sorted(p.name for p in out_dir.glob("*") if p.suffix in {".md", ".html", ".docx", ".pdf"})
            self.assertTrue(generated, f"expected generated files, stderr={proc.stderr}")
            for name in generated:
                self.assertTrue(name.startswith("yanji-geo-brand-graph-qinglan."), f"unexpected filename: {name}")
                self.assertNotIn("yao-geo", name)


if __name__ == "__main__":
    unittest.main()
