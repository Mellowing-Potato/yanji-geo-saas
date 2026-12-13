# 经验记录

本仓库的改动由 AI 编程助手编写、审查和合并。这里记录合并之后才发现的问题，助手开工前必读。

每天复盘一次当天合并的提交，只记三类：修完又返工的、不该合并的、验证太弱的。做对的也记，标成 Done right。

同一条经验在 3 个不同日期出现后，把精炼规则升入 `AGENTS.md` 的「审查要点」，完整提交证据归档至 `docs/incidents.md`，并从这里删除。

## 格式

```
**<一句话规则>**
- <哪个提交或 Issue 出的事，后果是什么>
- <修复的提交>
- Done right: <做对的例子>
- Seen N× (YYYY-MM-DD, YYYY-MM-DD).
```

## 记录

**分页或排序测试构造多条数据时，必须在初始化阶段锚定固定时间基准，不能在循环内调用 now() 计算偏移。**
- 修完又返工、验证太弱：`ee60778`（PR #35）新增的 `AiVisibilitySourceOverviewTest::createRun()` 在循环中调用 `now()->subSeconds($this->sequence++)`；当循环跨越整秒边界时，相邻两条记录获得相同的 `created_at` 秒级时间戳，导致按 `created_at desc, id desc` 分页顺序反转并偶发失败。该隐患随后在 PR #46 与 PR #48 的首轮 PostgreSQL 容器执行中再次偶发复现。
- 修复：`9ca09ec`（PR #42）与 `a3596bb`（PR #50，关闭 R11）分别在 `AiVisibilitySourceOverviewTest` 与 `KnowledgePaginationContractTest` 的 `setUp()` 初始化固定 `$this->anchorTime = CarbonImmutable::now()->startOfSecond()` 锚定偏移基准并在 `tearDown()` 清理测试时钟；PR #50 还新增跨整秒推进测试时钟的回归用例 `test_document_fixture_timestamps_stay_strictly_descending_across_second_boundaries()`（验证放回旧实现 `now()->subSeconds($index)` 会立即失败）。
- Done right：`ffe6813`（PR #48）新增的 `tests/Feature/ClientPeriodicReportTest.php` 第 49 行在 `setUp()` 即锚定 `CarbonImmutable::now('UTC')->startOfSecond()`，双架构两轮全绿通过。
- Seen 2× (2026-11-30, 2026-12-01).

**Python 用 importlib.util.find_spec 探测子模块前必须先确认父包存在，且单测要覆盖缺失可选依赖的纯标准库环境。**
- 验证太弱：`skill-overlays/yao-geo-explainer-builder/scripts/render_yao_geo_explainer_builder.py` 原先直接调用 `importlib.util.find_spec("fontTools.subset")`；在未安装 `fontTools` 的纯标准库环境中会直接抛出 `ModuleNotFoundError` 中断，未能进入 `review()` 写出 `quality-report.json`。既有 `tests/python/test_explainer_font_subset.py` 在文件顶层直接导入 `fontTools.ttLib.TTFont`，未覆盖缺失 `fontTools` 场景（本轮在无 `fontTools` 的宿主机运行该文件仍在模块导入阶段报错，说明它依赖容器环境运行）。
- 修复：`9366d59`（PR #41）改为先判断 `importlib.util.find_spec("fontTools") is not None` 再探测 `fontTools.subset`，并在 `tests/python/test_explainer_font_subset.py` 新增 `test_missing_fonttools_falls_back_cleanly_without_import_crash`（通过 `patch.dict(sys.modules, {"fontTools": None})` 锁定降级返回 `{}`）。
- Seen 1× (2026-11-30).

**独立前端模块与单测假桩必须对齐真实宿主入口（`window.GEO` 命名空间、共享方法名、参数顺序、请求体契约与视图加载钩子），不能按新代码的错误假设反向造假桩。**
- 验证太弱：`ab083f3`（PR #46）新增的 `public/geo-site-audit.js` 将 `GEO.downloadBlob(filename, blob)` 与 `GEO.downloadText(filename, text)` 参数写反（与 `public/geo-entry.js` 真实签名相反），真实浏览器把文件名字符串传入 `URL.createObjectURL` 抛 `TypeError` 导致 4 项下载全败；`tests/js/site-audit-client.test.mjs` 原先按错误顺序反向造桩掩盖了缺陷。
- 修完又返工、验证太弱：`v0.4.0` 端到端实机 QA 集中暴露了另外四类同类宿主契约漂移（均由各模块反向造假桩掩盖）：
  1. `public/geo-publication-checks.js` 首行绑定了不存在的 `window.GEO_WORKBENCH`、`GEO.apiFetch` 与 `GEO.byId`，在真实工作台 `window.GEO` 下静默退出致整个 GEO-08/08B 失效，而 `tests/js/publication-checks-client.test.mjs` 反向伪造了 `window: { GEO_WORKBENCH: GEO }` 与 `apiFetch`/`byId`。
  2. `public/geo-fact-cards.js` 的 `exportPublicFactCards()` 调用了不存在的 `GEO.buildHeaders(false)`（真实宿主为 `GEO.authHeaders()`），实机导出公开 JSON/Markdown 必报 HTTP 401，而 `tests/js/fact-cards-client.test.mjs` 反向伪造了 `buildHeaders`。
  3. `public/geo-fact-cards.js` 与 `public/geo-remediation.js` 直接向 `GEO.api` 传纯 JS 对象作为 `options.body`，部分 `geo-site-audit.js` 调用传 `JSON.stringify(...)` 未设 `Content-Type: application/json`，原 `public/geo-entry.js` 的 `apiWithSessionRetry()` 原样透传给 `fetch` 致浏览器发送 `"[object Object]"`、10 处写接口实机全报 HTTP 422；各模块单测直接 mock `GEO.api` 未经过真实 `apiWithSessionRetry()`。
  4. `public/geo-fact-cards.js` 与 `public/geo-publication-checks.js` 仅包裹 `renderProjectHome`，未通过 `GEO.registerViewLoader("projects", ...)` 注册视图返回刷新钩子，从 `#knowledge` 上传文档切回 `#projects` 后下拉框停留在旧快照。
- 修复：PR #76 逐项对齐真实宿主契约并补齐回归测试——`05b6f3a` 将 `geo-publication-checks.js` 与单测对齐至 `window.GEO`、`GEO.api`、`document.getElementById`、`state.session` 及 `projects` 视图加载器；`767c507` 改用 `GEO.authHeaders({ Accept: "*/*" })` 并锁定请求头断言；`13dc5b7` 修正 `geo-site-audit.js` 四处下载参数顺序并在测试假桩中显式校验首参为文件名字符串、次参为 Blob/文本；`79e1b96` 在共享 `apiWithSessionRetry()` 中自动序列化纯 JSON 对象（排除 `FormData`/`Blob`/`URLSearchParams`/`ArrayBuffer`/`ReadableStream`）并补全默认 `Content-Type: application/json`（`tests/js/workspace-startup.test.mjs`）；`57058d6` 为 `geo-fact-cards.js` 注册 `projects` 视图加载器并固定切回刷新回归。
- Done right：`5428cc9`（PR #48）的 `public/geo-periodic-report.js` 按 `GEO.downloadBlob(filename, blob)` 正确顺序调用，并在 `tests/js/periodic-report-client.test.mjs` 按真实 `(filename, blob)` 顺序固定校验。
- Seen 2× (2026-12-01, 2026-12-12).

**容器构建安装 Python 依赖时，传递依赖也要与随包清单对齐精确 == 锁版，并用自动化测试拦截未锁定的传递回退。**
- 修完又返工：`Dockerfile` 仅显式锁定 `python-docx==1.2.0`，未对齐 `licenses/portable-python.json` 已锁定的传递依赖 `lxml==6.1.3`；PyPI 上线缺少 Alpine Python 3.14 `musllinux_1_2` wheel 的 `lxml 6.2.1` 后，PR #45 与 PR #46 的双架构 `Tests` 工作流在 `php-runtime-base` 阶段回退源码编译并因缺少 `libxml2-dev`/`libxslt-dev` 构建失败。
- 修复：`c1f4926`（PR #47）在 `Dockerfile` 显式锁定 `'lxml==6.1.3'`，并新增 `scripts/checks/test_docker_python_pins.py` 校验 `Dockerfile` 全部 `pip install` 依赖均使用 `==` 精确锁版且与 `licenses/portable-python.json` 的 `lxml` 版本一致（用旧版 `Dockerfile` 复测确认新测试会拦截）。
- Seen 1× (2026-12-01).

**PHP 从自由文本提取 URL 并交给 `parse_url()` 前，必须先用 UTF-8 `/u` 正则截断全角标点与 Markdown 格式符，并对非 ASCII 字节做百分号编码，避免 PHP 8.5 破坏多字节 UTF-8。**
- 修完又返工：`v0.4.0` 便携版（PHP 8.5.13）实机生成含中文路径或全角括号紧邻链接的周期战报时，PHP 8.5 的 `parse_url()` 会将原始 UTF-8 中落在 `0x80–0x9F` 范围的字节替换为 `_`（如中文路径或全角右括号 `）` `0xEF 0xBC 0x89` 被破坏为非法 UTF-8），且原提取正则未在全角中文标点处截断、`AiVisibilityComparisonService` 对中文标点误用按字节裁剪的 `rtrim()`，导致抛出 `JsonEncodingException (Malformed UTF-8)` 报 HTTP 500；此外 AI 回答中 Markdown 粗体/斜体包裹链接（如 `**示例工具 (https://example.com)**`）未剥除尾部 `* _ ~ \``，导致括号匹配剥离失败、域名被污染为 `example.com)**` 流入第三方信源与未归类域名 Top 8。
- 修复：PR #76 的 `bfc4a20` 与 `c0eef64` 同步覆盖 `ClientPeriodicReportService`、`AiVisibilitySovCitationService` 与 `AiVisibilityComparisonService` 三处共用链路，改为全角标点截断 + UTF-8 `/u` 尾部清理（含 `* _ ~ \``）+ `mb_check_encoding(..., 'UTF-8')` + `parse_url()` 前非 ASCII 字节 RFC 3986 百分号编码，并在 `ClientPeriodicReportTest` 与 `ThirdPartySourceRulesTest` 新增中文路径、全角括号与粗体包裹链接回归用例。
- Seen 1× (2026-12-12).

**全局表单样式规则必须排除 `checkbox`、`radio`、`range` 等非文本控件，并用样式 AST 测试锁定边界。**
- 修完又返工：`public/geo-entry.css` 顶层裸写 `input { width: 100%; min-height: 40px }`，导致项目工作台新增的品牌事实卡导出复选框（`#factCardPublicExportCheck`）与官网体检 `llms.txt` 公开确认复选框（`#siteAuditLlmsConfirmPublic`）在真实浏览器被拉宽至 `644×40px` 严重错位。
- 修复：PR #76 `bf6f9c1` 将全局选择器改为 `input:not([type="checkbox"]):not([type="radio"]):not([type="range"])`，在 `public/geo-project-home.css` 用设计令牌固定复选框 16×16 尺寸，并在 `tests/js/ui-components.test.mjs` 新增 CSS AST 回归拦截裸 `input` 全宽/40px 规则。
- Seen 1× (2026-12-12).

**技能质量门禁同时存在结构化渲染与纯 Markdown 兜底两条路径时，校验逻辑必须覆盖兜底路径且绝不削弱结构化契约。**
- 修完又返工：`yao-geo-explainer-builder` 在无外部渲染管线的纯 Markdown 兜底模式下 `$intermediateData['structured']` 为空，但 `SkillSingleCallRunner` 仍直接调用 `coreAnswerCheck([])`，导致即便生成正文开篇已满足 80–120 字也恒判 `chars=0` 失败。
- 修复：PR #76 `9981235` 扩展 `SkillDeliveryAssembler::coreAnswerCheck()` 仅在 `$structured === []` 且非结构化渲染路径时从显式核心回答小节或开篇首段提取文本执行同一 80–120 字校验，保留结构化模式下缺失 `core_answer` 必拒与字数上下限门禁，并在 `SkillDeliveryAssemblerTest` 固定 4 组边界用例。
- Seen 1× (2026-12-12).
