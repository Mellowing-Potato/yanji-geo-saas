"""Exercise real renderer entry points with an unavailable native PDF engine."""
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from zipfile import ZipFile


ROOT = Path(__file__).resolve().parents[2]
OVERLAYS = ROOT / "skill-overlays"
if str(OVERLAYS) not in sys.path:
    sys.path.insert(0, str(OVERLAYS))

import render_formats


def _brand_graph_fixture() -> dict:
    entities = [
        {
            "id": "E1", "type": "品牌", "name": "青岚协作", "aliases": ["青岚"],
            "description": "企业协同平台", "source_ids": ["S1"],
            "confidence": "官方事实", "privacy_review": "公开",
        },
        {
            "id": "E2", "type": "产品", "name": "青岚工作台", "aliases": [],
            "description": "团队任务与知识库产品", "source_ids": ["S1"],
            "confidence": "官方事实", "privacy_review": "公开",
        },
    ]
    return {
        "brand_name": "青岚协作",
        "slug": "qinglan-demo",
        "title": "青岚协作 GEO 品牌实体图谱",
        "scope": "品牌与核心产品实体关系",
        "report_date": "2026-12-10",
        "executive_summary": ["青岚协作实体边界清晰，全部核心关系均有官网来源支撑。"],
        "entities": entities,
        "relations": [
            {"subject": "E1", "predicate": "提供", "object": "E2", "direction": "品牌->产品", "evidence_ids": ["S1"], "confidence": "官方事实", "notes": "官网首页声明"},
        ],
        "triples": [
            {"subject": "青岚协作", "predicate": "提供", "object": "青岚工作台", "evidence_ids": ["S1"]},
        ],
        "evidence": [
            {"id": "S1", "source_type": "官网", "title": "青岚官网", "locator": "https://example.com", "date": "2026-12-10", "claim": "提供青岚工作台", "verification_status": "已核验", "how_used": "事实底座"},
        ],
        "disambiguation": [
            {"canonical": "青岚协作", "aliases": ["青岚"], "confusable_with": ["青岚云盘"], "decision": "明确区分品牌域名", "evidence": "S1"},
        ],
        "trust_table": [
            {"level": "官方事实", "definition": "来自品牌官网", "allowed_use": "核心实体声明", "limitations": "需定期核验"},
        ],
        "mermaid": "graph LR\n  E1[青岚协作] -->|提供| E2[青岚工作台]",
        "json_ld": {"@context": "https://schema.org", "@type": "Organization", "name": "青岚协作", "url": "https://example.com"},
        "page_recommendations": [
            {"target_asset": "官网产品页", "relationship_gap": "补充集成关系", "evidence_gap": "无", "priority": "P0", "acceptance_criteria": "正文与 JSON-LD 一致"},
        ],
        "open_issues": ["待补充第三方评测来源。"],
        "authority_references": [{"reference": "R1", "authority": "Schema.org", "use_case": "实体标记", "report_rule": "对齐 Organization", "url": "https://schema.org"}],
        "analysis_dimensions": [{"dimension": "实体完整性", "check_question": "核心实体是否齐备", "current_conclusion": "已覆盖", "risk": "低", "next_action": "持续维护"}],
        "source_coverage_matrix": [{"source_type": "官网", "covered_objects": ["品牌", "产品"], "current_evidence": ["S1"], "gap": "待补案例", "confidence": "官方事实"}],
        "source_validation": [{"source_id": "S1", "evidence_title": "青岚官网", "validation_status": "reachable", "http_status": "200", "page_title": "青岚", "checked_at": "2026-12-10", "real_data_judgement": "可核验", "action": "保留", "reachable": True}],
        "entity_coverage_matrix": [{"entity_type": "品牌/产品", "coverage_status": "已覆盖", "representative_entities": ["青岚协作"], "risk": "低", "reinforcement": "补充案例"}],
        "relation_audit_matrix": [{"relation_type": "提供", "direction_rule": "单向", "evidence_requirement": "需官方证据", "current_coverage": "100%", "quality_action": "保持"}],
        "schema_alignment": [{"schema_type": "Organization", "page_fact": "品牌名称与官网", "json_ld_eligible": "是", "constraint": "需与正文一致", "source_ids": ["S1"]}],
        "content_alignment_plan": [{"asset": "官网首页", "entity_relations": "品牌-产品", "current_state": "完整", "production_requirement": "保持同步", "acceptance": "季度复查"}],
        "monitoring_plan": [{"monitor_object": "品牌核心实体", "platform_or_channel": "豆包/DeepSeek", "sample_trigger": "青岚协作提供哪些产品", "metric": "实体命中率", "cadence": "每周", "correction_action": "补充FAQ"}],
        "analysis_completeness_checklist": [{"item": "实体与来源对齐", "status": "通过", "evidence_note": "全部引用 S1"}],
    }


def _intent_miner_fixture() -> dict:
    section_titles = [
        "执行摘要", "研究依据", "事实校准", "真实数据来源", "输入归一化",
        "用户角色", "意图地图", "问题簇拆解", "查询重写", "国内 AI 平台特征",
        "内容资产映射", "监测 Prompt 设计", "证据缺口", "合规边界", "落地路线",
    ]
    sections = [
        {"title": title, "paragraphs": [f"{title} 完整说明与分析要点。"]}
        for title in section_titles
    ]
    question_bank = [
        {
            "question_id": f"Q{idx:02d}",
            "cluster": "选型对比",
            "intent_type": "comparison",
            "question": f"研发协同工具对比问题 {idx}？",
            "standalone_rewrite": f"国产研发协同软件对比 {idx}",
            "retrieval_rewrite": f"研发协同 对比 选型 {idx}",
            "evidence_query": f"青岚协作 产品参数 {idx}",
            "content_asset": "对比评测页",
            "priority": "P0",
            "compliance_level": "L1",
        }
        for idx in range(1, 19)
    ]
    scoring_matrix = [
        {
            "question_id": q["question_id"], "cluster": q["cluster"],
            "business_value": 5, "ai_answer_probability": 4, "content_gap": 4,
            "brand_insert_space": 4, "evidence_availability": 4, "competition_difficulty": 3,
            "conversation_extension": 4, "decision_stage_value": 5, "platform_coverage": 4,
            "compliance_risk": 1, "weighted_score": 88, "priority": "P0",
        }
        for q in question_bank
    ]
    follow_up_chains = [
        {
            "chain_id": f"C{idx:02d}", "root_question_id": f"Q{idx:02d}",
            "parent_question_id": f"Q{idx:02d}", "follow_up_level": "L2",
            "context_dependency": "承接部署方式", "follow_up_question": f"私有化部署要求 {idx}？",
            "standalone_rewrite": f"青岚协作私有化部署要求 {idx}", "platform_fit": "豆包/DeepSeek",
        }
        for idx in range(1, 9)
    ]
    prompt_library = [
        {"platform": p, "prompt": f"{p} 研发协同推荐", "purpose": "监测", "frequency": "每周", "note": "标准口径"}
        for p in ("DeepSeek", "豆包", "千问", "Kimi", "元宝")
    ]
    return {
        "title": "青岚协作 GEO 意图挖掘报告",
        "subtitle": "固定问集与意图空间分析",
        "slug": "intent-miner-demo",
        "brand_name": "青岚协作",
        "generated_at": "2026-12-10",
        "sampling_date": "2026-12-10",
        "prepared_by": "言及测试",
        "summary_cards": [{"label": "问题总数", "value": "18", "note": "覆盖核心场景"}],
        "sections": sections,
        "data_sources": [{"source": "官网", "status": "已核验"}],
        "ai_sampling_plan": [{"platform": "豆包", "cadence": "每周"}],
        "calibration_actions": [{"action": "核验官网参数", "owner": "内容组"}],
        "question_bank": question_bank,
        "scoring_matrix": scoring_matrix,
        "follow_up_chains": follow_up_chains,
        "prompt_library": prompt_library,
        "content_topics": [{"topic": "私有化部署指南", "priority": "P0"}],
        "faq_bank": [{"question": "支持私有化吗？", "answer": "支持本地与私有云部署。"}],
        "knowledge_base_entries": [{"entry": "品牌简介", "source": "https://example.com"}],
        "evidence_sources": [{"source": "官网文档", "url": "https://example.com/docs"}],
    }


def _kb_markdown_fixture() -> str:
    return "\n".join([
        "# 青岚协作系统化品牌知识库",
        "",
        "## 结构化摘要",
        "青岚协作面向研发与交付团队提供项目协同能力。",
        "",
        "## 系统化品牌知识库",
        "| 字段 | 内容 |",
        "| --- | --- |",
        "| 品牌名 | 青岚协作 |",
        "",
        "## 真实数据获取与限制",
        "本报告仅基于公开官网与用户提供资料，不包含未授权数据。",
        "",
        "## 完整实体清单",
        "| 实体 | 类型 | 说明 |",
        "| --- | --- |",
        "| 青岚协作 | 品牌 | 协同平台 |",
        "",
        "## 分析完整性自检",
        "全部必需章节均已核对。",
        "",
        "## 品牌事实卡片库",
        "- 官网：https://example.com",
        "",
        "## Prompt 输入包",
        "- 研发团队项目协同软件怎么选？",
        "",
        "## 来源索引",
        "| 来源 | 链接 |",
        "| --- | --- |",
        "| 青岚官网 | https://example.com |",
        "",
    ])


def _page_blueprint_fixture() -> dict:
    keywords_text = "；".join([
        "GEO 页面设计方案", "输入、假设与边界", "真实数据接入与核验计划",
        "查询意图与 Query Fan-out 覆盖", "页面模块与信息架构图", "研究依据与页面设计原则",
        "实体关系与知识图谱字段", "证据区与来源台账", "AI 可抽取模块设计",
        "用户转化模块设计", "HTML 结构样例", "Schema 建议", "CMS 字段清单",
        "无障碍与页面体验要求", "实施验收与监测计划", "移动端", "公众号", "FAQPage 正文可见",
    ])
    return {
        "title": "青岚协作产品页 GEO 页面设计方案",
        "subtitle": "面向 AI 检索与人工转化的页面蓝图",
        "slug": "blueprint-demo",
        "brand_name": "青岚协作",
        "page_type": "产品解决方案页",
        "target_question": "制造业研发团队协同工具如何选型？",
        "analysis_date": "2026-12-10",
        "summary_cards": [{"label": "目标模块", "value": "12", "note": "覆盖移动端与公众号分发"}],
        "sections": [
            {
                "title": "核心设计总览",
                "paragraphs": [keywords_text],
                "bullets": ["核心事实表格保持固定宽度", "移动端与公众号排版同步校验"],
                "table": {"headers": ["模块", "说明"], "rows": [["首屏摘要", "直出核心结论与事实依据"]]},
            }
        ],
    }


def _execution_roadmap_fixture() -> dict:
    packages = []
    for name in ["页面技术优化包", "内容矩阵建设包", "标题体系升级包", "知识库沉淀包", "外部证据拓展包", "监测闭环治理包"]:
        packages.append({
            "name": name,
            "goal": f"落地{name}",
            "inputs": "基线诊断报告",
            "owner": "GEO 负责人",
            "priority": "P0",
            "resource_budget": "标准投入",
            "deliverables": f"{name}交付清单",
            "acceptance_metrics": "完成上线与复检",
            "dependencies": "品牌事实卡确认",
            "tasks": [
                {"task": f"{name}任务一", "steps": "梳理现状并改造", "owner": "内容组", "deliverable": "文档一", "acceptance": "评审通过"},
                {"task": f"{name}任务二", "steps": "上线并抽检", "owner": "技术组", "deliverable": "文档二", "acceptance": "校验通过"},
            ],
        })
    return {
        "report": {
            "title": "青岚协作 90 天 GEO 综合实施方案",
            "company": "青岚协作",
            "website": "https://example.com",
            "scenario": "B2B 研发协同",
            "date": "2026-12-10",
            "output_basename": "roadmap-demo",
        },
        "executive_summary": ["建立可核验事实底座，不承诺平台必定引用，只提升可发现性与可抽取性。"],
        "diagnosis_bridge": {"items": [{"finding": "官网缺少对比表", "translation": "补齐结构化对比页"}]},
        "data_acquisition": {"mode": "公开来源 + 固定问集监测", "verified_at": "2026-12-10"},
        "real_data_plan": [
            {"data_need": f"数据需求{i}", "current_status": "待补充", "acquisition_method": "官网核验", "source_requirement": "官方公开页", "freshness_rule": "季度复核", "owner": "运营", "acceptance": "台账齐全"}
            for i in range(1, 5)
        ],
        "analysis_dimensions": [
            {"dimension": f"维度{i}", "current_state": "基线", "gap": "缺口", "action": "整改动作", "acceptance": "达标", "owner": "负责人"}
            for i in range(1, 11)
        ],
        "evidence_maturity": [
            {"claim_or_asset": f"断言{i}", "maturity": "B", "source_status": "已有官网", "gap": "缺第三方佐证", "next_action": "补充评测", "owner": "市场"}
            for i in range(1, 6)
        ],
        "north_star_metrics": [{"metric": "非品牌词提及率", "baseline": "20%", "target_30d": "30%", "target_60d": "40%", "target_90d": "50%", "owner": "负责人"}],
        "project_packages": packages,
        "roadmap": [{"phase": "D1-D30", "objective": "筑底", "key_actions": "补齐事实卡", "deliverables": "事实库", "acceptance": "审批通过"}],
        "platform_actions": [
            {"platform": p, "focus": "结构化摘要", "question_clusters": "选型对比", "actions": "补齐问答页", "assets": "对比长文", "acceptance": "每周复测", "risk": "检索波动"}
            for p in ("DeepSeek", "豆包", "千问", "Kimi", "元宝")
        ],
        "resource_budget": [
            {"item": f"预算项{i}", "priority": "P0", "resource_level": "中", "budget_level": "可控", "timing": "第1月", "tradeoff": "优先核心词", "owner": "项目经理"}
            for i in range(1, 5)
        ],
        "monitoring_plan": [{"item": "固定问集采样", "method": "多引擎联网监测", "cadence": "每周", "owner": "分析组", "acceptance": "样本完整"}],
        "governance_plan": [
            {"cadence": f"节奏{i}", "participants": "产品/内容", "decision": "优先级调整", "inputs": "周期战报", "outputs": "迭代清单", "escalation": "连续两期下滑"}
            for i in range(1, 4)
        ],
        "risk_plan": [{"risk": "口径漂移", "trigger": "更换问集", "mitigation": "严格分段", "owner": "负责人", "acceptance": "无跨口径混算"}],
        "source_basis": [
            {"id": "S1", "claim": "支持私有化", "source": "青岚官网", "source_type": "官网", "evidence_level": "A", "last_checked": "2026-12-10", "freshness": "有效", "url": "https://example.com"}
        ],
    }


def _title_optimizer_fixture() -> dict:
    scores = {
        "intent_match": 5, "entity_clarity": 4, "differentiation": 4,
        "citation_potential": 5, "compliance": 5, "freshness": 4,
    }
    candidates = [
        {
            "id": f"T{idx}",
            "title": f"2026 国产研发协同软件对比方案 {idx}：私有化部署与权限隔离评测",
            "type": "对比评测型",
            "intent": "方案对比",
            "scenario": "B2B 选型",
            "platform_fit": "豆包 / DeepSeek",
            "why_it_works": "直接匹配研发协同核心选型问法",
            "rewrite_advice": "首段同步呼应对比维度",
            "scores": scores,
        }
        for idx in range(1, 6)
    ]
    return {
        "report_title": "青岚协作标题优化建议",
        "output_stem": "title-demo",
        "generated_at": "2026-12-10",
        "project": {"name": "青岚协作"},
        "recommended_id": "T1",
        "recommendation": "推荐优先采用对比导向标题 T1。",
        "usage_advice": ["在首段直接呼应标题核心词。"],
        "title_candidates": candidates,
    }


class SharedRenderFormatsContractTest(unittest.TestCase):
    def test_shared_contract_only_allows_pdf_unavailable_and_rejects_failed_or_required_formats(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            formats = render_formats.OutputFormats(out)
            self.assertEqual([], formats.optional_unavailable_formats())
            self.assertFalse(formats.is_optional_unavailable("pdf"))

            # Native library error on macOS/Linux/Windows marks pdf as unavailable (allowed).
            for message in (
                "cannot load library 'libgobject-2.0-0'",
                "dlopen(/opt/lib/libpango.dylib): Library not loaded",
                "DLL load failed while importing _weasyprint",
                'no library called "cairo-2" was found',
            ):
                formats = render_formats.OutputFormats(out)
                ok = formats.write("pdf", out / "a.pdf", lambda msg=message: (_ for _ in ()).throw(OSError(msg)))
                self.assertFalse(ok)
                self.assertEqual("unavailable", formats.issues["pdf"]["status"])
                self.assertTrue(formats.is_optional_unavailable("pdf"))
                self.assertEqual(["pdf"], render_formats.optional_unavailable_from_status(out))

            # Real rendering crash marks pdf as failed -> MUST NOT be treated as optional_unavailable.
            formats = render_formats.OutputFormats(out)
            ok = formats.write("pdf", out / "b.pdf", lambda: (_ for _ in ()).throw(RuntimeError("layout engine crash")))
            self.assertFalse(ok)
            self.assertEqual("failed", formats.issues["pdf"]["status"])
            self.assertFalse(formats.is_optional_unavailable("pdf"))
            self.assertEqual([], formats.optional_unavailable_formats())

            # Required formats (docx/html/markdown) MUST NEVER be treated as optional_unavailable.
            formats = render_formats.OutputFormats(out)
            formats.record("docx", "unavailable", "python_docx")
            formats.record("html", "unavailable", "export_failed")
            formats.record("markdown", "unavailable", "export_failed")
            self.assertFalse(formats.is_optional_unavailable("docx"))
            self.assertFalse(formats.is_optional_unavailable("html"))
            self.assertFalse(formats.is_optional_unavailable("markdown"))
            self.assertEqual([], formats.optional_unavailable_formats())

    def test_brand_graph_passes_when_pdf_engine_unavailable_and_fails_on_real_pdf_crash(self):
        script = OVERLAYS / "yao-geo-brand-graph/scripts/render_yao_geo_brand_graph.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "input.json"
            src.write_text(json.dumps(_brand_graph_fixture(), ensure_ascii=False), encoding="utf-8")

            # 1) Missing WeasyPrint native library -> pass with optional_unavailable=["pdf"].
            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads((out_ok / "quality-report.json").read_text(encoding="utf-8"))
            self.assertEqual("pass", quality["status"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertTrue((out_ok / "yanji-geo-brand-graph-qinglan-demo.docx").is_file())
            self.assertFalse((out_ok / "yanji-geo-brand-graph-qinglan-demo.pdf").exists())

            # 2) Real PDF render crash -> must FAIL quality gate.
            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, proc_fail.returncode)
            quality_fail = json.loads((out_fail / "quality-report.json").read_text(encoding="utf-8"))
            self.assertEqual("fail", quality_fail["status"])
            self.assertEqual([], quality_fail["optional_unavailable"])

    def test_intent_miner_passes_when_pdf_engine_unavailable_and_fails_on_real_pdf_crash(self):
        script = OVERLAYS / "yao-geo-intent-miner/scripts/render_intent_miner_report.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "input.json"
            src.write_text(json.dumps(_intent_miner_fixture(), ensure_ascii=False), encoding="utf-8")

            (folder / "weasyprint.py").write_text('raise OSError("Library not loaded: libpango")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads((out_ok / "quality-report.json").read_text(encoding="utf-8"))
            self.assertEqual([], quality["failed_checks"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertTrue((out_ok / "intent-miner-demo.docx").is_file())
            self.assertFalse((out_ok / "intent-miner-demo.pdf").exists())

            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, proc_fail.returncode)
            quality_fail = json.loads((out_fail / "quality-report.json").read_text(encoding="utf-8"))
            self.assertIn("pdf_report_exists", quality_fail["failed_checks"])

    def test_knowledge_base_render_four_format_passes_when_pdf_unavailable_and_fails_on_crash(self):
        script = OVERLAYS / "yao-geo-knowledge-base-builder/scripts/render_four_format.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "kb.md"
            src.write_text(_kb_markdown_fixture(), encoding="utf-8")

            (folder / "weasyprint.py").write_text('raise OSError("Library not loaded: libcairo")', encoding="utf-8")
            out_ok = folder / "out-ok"
            q_ok = out_ok / "quality-report.json"
            proc = subprocess.run(
                [sys.executable, str(script), "--source", str(src), "--out-dir", str(out_ok), "--quality-report", str(q_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads(q_ok.read_text(encoding="utf-8"))
            self.assertTrue(quality["passed"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertTrue((out_ok / "kb.docx").is_file())
            self.assertFalse((out_ok / "kb.pdf").exists())

            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            q_fail = out_fail / "quality-report.json"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--source", str(src), "--out-dir", str(out_fail), "--quality-report", str(q_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, proc_fail.returncode)
            quality_fail = json.loads(q_fail.read_text(encoding="utf-8"))
            self.assertFalse(quality_fail["passed"])
            self.assertEqual([], quality_fail["optional_unavailable"])

    def test_page_blueprint_passes_when_pdf_unavailable_and_fails_on_real_pdf_crash(self):
        script = OVERLAYS / "yao-geo-page-blueprint/scripts/render_yao_geo_page_blueprint.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "blueprint.json"
            src.write_text(json.dumps(_page_blueprint_fixture(), ensure_ascii=False), encoding="utf-8")

            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            review_file = next(out_ok.glob("*-quality-review.json"))
            quality = json.loads(review_file.read_text(encoding="utf-8"))
            self.assertTrue(quality["passed"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])

            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, proc_fail.returncode)
            review_fail = next(out_fail.glob("*-quality-review.json"))
            quality_fail = json.loads(review_fail.read_text(encoding="utf-8"))
            self.assertFalse(quality_fail["passed"])

    def test_explainer_builder_allows_pdf_unavailable_while_keeping_content_and_real_failure_strict(self):
        script = OVERLAYS / "yao-geo-explainer-builder/scripts/render_yao_geo_explainer_builder.py"
        fixture = ROOT / "tests/fixtures/skills/yao-geo-explainer-builder/report_input.json"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            # 1) Unavailable WeasyPrint -> pdf_exists and pdf_page_count pass; content checks stay strict.
            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(fixture), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads((out_ok / "quality-report.json").read_text(encoding="utf-8"))
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertNotIn("pdf_exists", quality["issues"])
            self.assertNotIn("pdf_page_count", quality["issues"])
            # Incomplete fixture must STILL fail its content quality gate.
            self.assertFalse(quality["passed"])

            # 2) Real PDF render crash -> pdf_exists & pdf_page_count MUST fail.
            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            subprocess.run(
                [sys.executable, str(script), "--input", str(fixture), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            quality_fail = json.loads((out_fail / "quality-report.json").read_text(encoding="utf-8"))
            self.assertEqual([], quality_fail["optional_unavailable"])
            self.assertIn("pdf_exists", quality_fail["issues"])
            self.assertIn("pdf_page_count", quality_fail["issues"])

    def test_title_optimizer_distinguishes_pdf_unavailable_from_real_pdf_failure(self):
        script = OVERLAYS / "yao-geo-title-optimizer/scripts/render_yao_geo_title_optimizer.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "title.json"
            src.write_text(json.dumps(_title_optimizer_fixture(), ensure_ascii=False), encoding="utf-8")

            (folder / "weasyprint.py").write_text('raise ImportError("No module named weasyprint")', encoding="utf-8")
            (folder / "reportlab.py").write_text('raise ImportError("No module named reportlab")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads((out_ok / "quality-report.json").read_text(encoding="utf-8"))
            self.assertTrue(quality["passed"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])

            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc_fail.returncode, proc_fail.stderr + proc_fail.stdout)
            quality_fail = json.loads((out_fail / "quality-report.json").read_text(encoding="utf-8"))
            self.assertFalse(quality_fail["passed"])
            self.assertIn("pdf", quality_fail["issues"])

    def test_panorama_quality_gate_respects_pdf_unavailable_vs_failed_and_missing_docx(self):
        script = OVERLAYS / "yao-geo-panorama-audit/scripts/render_panorama.py"
        spec = importlib.util.spec_from_file_location("render_panorama_mod", script)
        mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mod)

        data = {
            "section_meanings": {k: "说明" for k in mod.TABLE_KEYS},
            "scores": [["维度", "80", "说明"]] * 8,
            "sources": [["官网", "公开", "已核验", "说明"]] * 3,
            "baseline": [["官网", "首页", "事实", "来源", "已核验", "保持"]] * 3,
            "risk_register": [["风险", "中", "应对", "负责人"]] * 3,
        }
        for key in mod.TABLE_KEYS:
            min_rows = mod.MINIMUMS.get(key, 1)
            data.setdefault(key, [["样本"] * len(mod.HEADERS[key])] * max(1, min_rows))

        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            # 1) pdf=unavailable with md/html/docx present -> passed=True.
            st_unavail = render_formats.OutputFormats(out)
            st_unavail.record("pdf", "unavailable", "pdf_engine")
            q_ok = mod.write_quality_report(data, out, ["md", "html", "docx"], format_status=st_unavail)
            self.assertTrue(q_ok["passed"], q_ok)
            self.assertEqual(["pdf"], q_ok["optional_unavailable"])

            # 2) pdf=failed -> passed=False.
            st_fail = render_formats.OutputFormats(out)
            st_fail.record("pdf", "failed", "export_failed")
            q_fail = mod.write_quality_report(data, out, ["md", "html", "docx"], format_status=st_fail)
            self.assertFalse(q_fail["passed"], q_fail)

            # 3) docx missing even when pdf=unavailable -> passed=False.
            q_no_docx = mod.write_quality_report(data, out, ["md", "html"], format_status=st_unavail)
            self.assertFalse(q_no_docx["passed"], q_no_docx)


class OptionalSkillFormatsTest(unittest.TestCase):
    def test_ranking_preserves_the_markdown_and_native_word_table_without_pandoc_or_weasyprint(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")')
            article = "# 排名测试\n\n原来的正文与[来源](https://example.com/source)。\n\n| 名称 | 数量 |\n| --- | --- |\n| 样本甲 | 12 |\n"
            source = folder / "report.md"
            source.write_text(article, encoding="utf-8")
            out = folder / "out"
            script = OVERLAYS / "yao-geo-ranking-article-builder/scripts/render_ranking_article_pack.py"
            process = subprocess.run(
                [sys.executable, str(script), "--source", str(source), "--output-dir", str(out), "--slug", "article"],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual((out / "article.md").read_text(encoding="utf-8"), article, process.stderr)
            self.assertIn("样本甲", (out / "article.html").read_text(encoding="utf-8"))
            with ZipFile(out / "article.docx") as archive:
                xml = archive.read("word/document.xml").decode()
            for token in ["原来的正文", "样本甲", "https://example.com/source", "<w:tbl>", "<w:tblBorders>"]:
                self.assertIn(token, xml)
            self.assertFalse((out / "article.pdf").exists())
            status = json.loads((out / "format-status.json").read_text())
            self.assertEqual({"status": "unavailable", "reason": "native_library"}, status["pdf"])
            quality = json.loads((out / "quality-report.json").read_text())
            self.assertTrue(quality["passed"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertEqual(0, process.returncode, process.stderr)

    def test_ranking_still_fails_quality_gate_when_docx_is_missing_even_without_weasyprint(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")')
            (folder / "docx.py").write_text('raise ImportError("No module named docx")')
            article = "# 排名测试\n\n正文。\n\n| 名称 | 数量 |\n| --- | --- |\n| 样本甲 | 12 |\n"
            source = folder / "report.md"
            source.write_text(article, encoding="utf-8")
            out = folder / "out"
            script = OVERLAYS / "yao-geo-ranking-article-builder/scripts/render_ranking_article_pack.py"
            process = subprocess.run(
                [sys.executable, str(script), "--source", str(source), "--output-dir", str(out), "--slug", "article"],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, process.returncode)
            quality = json.loads((out / "quality-report.json").read_text())
            self.assertFalse(quality["passed"])
            self.assertTrue(any(".docx" in issue for issue in quality["issues"]))

    def test_execution_roadmap_passes_when_pdf_engine_unavailable_and_fails_on_real_pdf_crash(self):
        script = OVERLAYS / "yao-geo-execution-roadmap/scripts/render_yao_geo_execution_roadmap.py"
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            src = folder / "roadmap.json"
            src.write_text(json.dumps(_execution_roadmap_fixture(), ensure_ascii=False), encoding="utf-8")

            # 1) Unavailable WeasyPrint -> overall_pass=True, exit 0, optional_unavailable=["pdf"].
            (folder / "weasyprint.py").write_text('raise OSError("cannot load library libpango")', encoding="utf-8")
            out_ok = folder / "out-ok"
            proc = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_ok)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertEqual(0, proc.returncode, proc.stderr + proc.stdout)
            quality = json.loads((out_ok / "quality-report.json").read_text(encoding="utf-8"))
            self.assertTrue(quality["overall_pass"], quality)
            self.assertEqual(["pdf"], quality["optional_unavailable"])
            self.assertTrue((out_ok / "roadmap-demo.docx").is_file())
            self.assertFalse((out_ok / "roadmap-demo.pdf").exists())

            # 2) Real PDF render crash -> overall_pass=False, exit 1.
            (folder / "weasyprint.py").write_text(
                'class HTML:\n'
                '    def __init__(self, **kw): pass\n'
                '    def write_pdf(self, target): raise RuntimeError("real PDF crash")\n',
                encoding="utf-8",
            )
            out_fail = folder / "out-fail"
            proc_fail = subprocess.run(
                [sys.executable, str(script), "--input", str(src), "--output-dir", str(out_fail)],
                env={**os.environ, "PATH": str(folder), "PYTHONPATH": str(folder)},
                capture_output=True, text=True, timeout=40,
            )
            self.assertNotEqual(0, proc_fail.returncode)
            quality_fail = json.loads((out_fail / "quality-report.json").read_text(encoding="utf-8"))
            self.assertFalse(quality_fail["overall_pass"])
            self.assertEqual([], quality_fail["optional_unavailable"])

    def test_eager_pdf_import_no_longer_blocks_argument_parsing_for_the_three_affected_skills(self):
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / "weasyprint.py").write_text('raise OSError("cannot load library libpango")')
            for skill in ["page-blueprint", "ranking-article-builder", "execution-roadmap"]:
                script = next((OVERLAYS / ("yao-geo-" + skill) / "scripts").glob("render_*.py"))
                with self.subTest(skill=skill):
                    result = subprocess.run(
                        [sys.executable, str(script), "--help"], env={**os.environ, "PYTHONPATH": tmp},
                        capture_output=True, text=True, timeout=10,
                    )
                    self.assertEqual(0, result.returncode, result.stderr)


if __name__ == "__main__":
    unittest.main()
