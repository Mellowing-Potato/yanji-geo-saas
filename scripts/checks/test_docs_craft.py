"""Host-level craft guards for repository documentation excluded from Docker images."""
from __future__ import annotations

import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class DocsCraftTest(unittest.TestCase):
    def test_readmes_use_local_svg_logo_progressive_disclosure_and_zero_em_dashes(self) -> None:
        for name in ("README.md", "README.en.md"):
            text = (ROOT / name).read_text(encoding="utf-8")
            self.assertNotIn("\u2014", text, f"{name} must not contain U+2014 em-dash")
            self.assertNotIn("shields.io", text, f"{name} must not embed remote shields.io badges")
            self.assertIn("public/brand/yanji/v1/yanji-horizontal.svg", text, f"{name} must embed local SVG logo")
            self.assertGreaterEqual(text.count("<details>"), 3, f"{name} must fold secondary/historical details")

    def test_agents_md_stays_concise_and_archives_provenance_in_incidents_ledger(self) -> None:
        agents = (ROOT / "AGENTS.md").read_text(encoding="utf-8")
        incidents = (ROOT / "docs/incidents.md").read_text(encoding="utf-8")
        self.assertLess(len(agents.encode("utf-8")), 6000, "AGENTS.md should stay concise (<6 KB)")
        self.assertIn("docs/incidents.md", agents)
        self.assertIn("Seen 7×", incidents)
        self.assertIn("17c33ea", incidents)

    def test_install_agent_doc_explains_control_json_and_windows_access_denied_guardrails(self) -> None:
        doc = (ROOT / "docs/INSTALL-AGENT.md").read_text(encoding="utf-8")
        self.assertIn("run/control.json", doc)
        self.assertIn("YANJI_INSTANCE_ID", doc)
        self.assertIn("内部控制 RPC 端口", doc)
        self.assertIn("Access is denied.", doc)


if __name__ == "__main__":
    unittest.main()
