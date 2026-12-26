# 版本变化

## v0.6.4（2026-12-26，目标版本准备中，尚未打标发布）— GEO 新手上手体验全面重构、业务大白话文案、手动建草稿闭环、阶段抽屉修复与预览截图刷新

> 本节为目标版本 `v0.6.4` 的发布前准备记录；正式版本标签、四平台免 Docker 便携包与双架构 Docker 镜像尚未发布，`portable/release-pin.json` 与文档下载入口仍保留在已发布的 **`v0.6.3`**，待 `v0.6.4` 正式发行流全绿并通过校验后再统一切换。

- **GEO 新手上手引导、业务大白话文案与关键闭环优化（PR #105 · `bb32cef`）**：
  - 项目首页默认折叠 6 项进阶运营与交付工具箱（`#projectAdvancedToolbox`，去除内层重复折叠），顶栏新增持久「上手指南」入口与 4 步引导弹窗；窄屏（≤960px）项目阶段进度条改为 3×2 可读网格（≤360px 为 2 列），修复新增引导按钮后 `390×844` 顶栏重叠（`.topbar-logo` 保持 `128px`）。
  - 模型配置精简预设表单、折叠高级参数并补充各供应商 API Key 获取指引；侧栏「未配模型」提醒更清晰。
  - 技能工作区新增新手快速入口提示与空微动作折叠；`yao-geo-content-refiner` 改用项目文章接口 `/api/v1/projects/{project}/articles` 挂载下拉选择器（保留手动输入兜底，严格模式使用 `replaceChildren()`）。
  - 文章库新增不调用模型的「手动建草稿」表单（含只读权限拦截、防连点、跨项目/租户迟到响应丢弃与失败保留输入）；统一空态与提示文案为「提交审核通过后」，保存成功提示包含文章标题 `《标题》`。
  - 发布页突出双路径引导；手动发布无启用人设时提供管理员一键创建默认「品牌官方账号」入口；无已审核/已发布文章时提示前往文章库审核并保留 `project_id`；`#accountSel` 无匹配账号时展示按角色区分的 `#sec-settings` 快捷跳转（自动展开表单并同步人设/平台），保存账号后立即刷新 `#sec-new` 账号下拉并按请求序号丢弃乱序响应。
  - 替换工作台内部编号（`GEO-03`/`05`/`08`/`08B`）及监测分群原始英文括号术语为业务大白话，保留严谨口径说明在次级提示中；同时将中英文 `README` 预览截图（`docs/images/project-workbench.png`、`docs/images/doubao-monitoring.png`）刷新为 `1440×1100` 最新本地预览示例图（零元数据 chunk）。
- **项目阶段抽屉直达报告链接修复（PR #106 · `f08da46`）**：修正 `public/geo-workbench-ux.js` 原先误绑不存在的 `#projectHomeStageRail` 为真实 `#pjStageRail`，补齐 `tenant:user:project` 作用域与请求序号防迟到覆盖，并在 `#projectStageDrawerBody` 上挂带幂等戳的 `MutationObserver`，重渲染时自动恢复「本阶段已完成的报告 → 查看报告」与「最近产出时间」（附固定红绿回归测试）。

**本轮已跑（PR #105、PR #106 与真机实测）：** PR #105（`bb32cef`）与 PR #106（`f08da46`）合入 `main` 前均通过全部 **6/6 云端检查**（双架构 `Tests` + 三平台 `Portable Runtime Verification` + `PR Body Check`；其中 PR #106 的 `Tests (linux/amd64)` 首轮因上游字体许可下载瞬时 `HTTP 503` 失败，仅重跑失败任务后通过）；在 macOS Apple Silicon 隔离全栈实例（`199ae1b` + 本机真实 Magpie / 火山方舟 / 阿里云百炼 Key，未触碰日常实例）完成全链路实测：桌面免登与上手指南、Magpie `0.1.7410` 目录探测、火山 1024 维文本向量化与检索（`vector_score: 0.71`）、Magpie 视觉 OCR 识别纯图片扫描 PDF（`812` tokens，`118` 字）、Magpie 文生图（`1024×1024`、`96.77s`）、真实 `意图挖掘` 执行（`3,237` tokens）、手动建草稿→M1 体检 `76`→M3 真实轻改 `85`（`11,631` tokens）→一键定稿→手动发布空账号自动刷新、豆包真实联网监测（`5,874` tokens、`3` 条信源）及阿里云百炼 `qwen3.7-plus` 防伪造门禁（返回 `search_performed=false` 诚实标为失败未计入分母），以及 `390×844` 移动端阶段网格核验。

**未跑 / 待验收：** `v0.6.4` 正式打标发行流（含四平台免 Docker 便携包、双架构 Docker 镜像与公开安装入口验收）；修复后的 `#pjStageRail` 阶段抽屉浏览器二次点击复核；发版后经公开入口从 `v0.6.3` 升级至 `v0.6.4` 现场复核；以及延续待验收项（混元/千帆/智谱/Kimi/OpenAI 5 家引擎真实付费联网调用、`PUB-02`/`PUB-03` 其余国内渠道真实账号验收、飞书/钉钉/企微真实 Webhook 投递、带杀毒软件 / WorkBuddy 沙箱 Windows 个人机跨版本升级、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器手工点击）。

## v0.6.3（2026-12-24，已发布）— 首次全流程诊断 14 项实测修复、项目切换器与目录卡片重构及国产 4 大主流 AI 联网监测引擎接入

已通过 [GitHub Release v0.6.3](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.3) 正式发布，对应构建源 `66dcbb54dd302e6f577d42e903ae7b7b7eba8687`，统一 `SHA256SUMS` 摘要为 `2b160e67e00b48ca2983a05dde5640278a18d54023d60e053f01c683aea3ce71`；`v0.6.2`、`v0.6.0`、`v0.5.0`、`v0.4.3`、`v0.4.2`、`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **首次客户全流程实战诊断 14 项缺陷与 3 项细节修复（PR #100 · `8e3136d`）**：修复草稿态意图挖掘报告问集预填、生效品牌事实卡计数与全库/16 题监测计数解耦及来源去重；小样本 SOV 警示同时覆盖导出战报与页内周期战报预览；过滤品牌词与竞品候选噪声并强化竞品建议有据可依；新增无独立官网客户支持（`no_independent_website`）并修正复选框排版对齐；同口径监测映射友好中文引擎名并保留完整短配置标识；新增招聘/征信信源分类（`recruitment_credit`）；多引擎固定问集保留完整名称并拆分非品牌泛搜词与品牌词命中率；清洗意图挖掘 `analysis_date` 占位符、中文化综合诊断标题、过滤非事实型草稿、补充穿透漏斗引导提示、按项目作用域隔离可见性历史、折叠次要高级面板，并在繁忙队列执行期间维持心跳健康度。
- **项目切换器与「全部项目」目录卡片交互重构（PR #101 · `639cda6`）**：彻底移除左侧项目切换下拉底部指向模糊的单项「项目设置」，补充项目列表与底部操作区分隔线、当前选中项底色高亮与完整项目名悬停提示；新增 `public/geo-project-directory.js` 在「全部项目」每张项目卡片直接提供「设置」与管理员专属「删除」快捷入口，强化「项目设置」与「删除项目」面板中的完整目标项目名确认，并在离开目录路由时清理残留状态消息。
- **国产 4 大主流 AI 官方联网搜索监测引擎接入（PR #102 · `4cf4729`）**：新增 `AbstractChatSearchVisibilityAdapter` 与腾讯混元（`hunyuan`）、百度千帆（`qianfan`）、智谱清言（`bigmodel`）、月之暗面 Kimi（`moonshot`）4 个官方联网搜索适配器，单批默认最大引擎数由 `4` 提升至 `7`（合法区间 `1..8`）；为每个供应商锁定严格 HTTPS 官方域名白名单（无通配符、无 IP 字面量）并保持未知结果绝不自动重发与 `composite_score === null` 原则，同时在 `/visibility` 表单接入 7 家引擎动态预设切换与校验。
- **发版前代码评审两项阻断修复（PR #103 · `66dcbb5`）**：(1) 扩展 `SafeOutboundHttpClient::allowDesktopOfficialTargetFakeIp()`，新增 `isOfficialVisibilityHost()` 精确核对 `config('geo.visibility.provider_allowed_hosts')` 中非通配、非 IP 的官方监测主机（严格限定 `PortableDesktopAccess::enabled()`、HTTPS 443 且不含任何真实私网地址），修复便携单人桌面模式开启 TUN Fake-IP 代理时保存或调用混元/千帆/Kimi 报 HTTP 422 拦截的问题；(2) 为 `ClientDiagnosisReportRenderer::friendlyEngineName()` 与 `ClientPeriodicReportExporter::friendlyEngineLabel()` 补全混元、千帆、智谱与 Kimi 的友好中文名称映射，避免客户版 HTML 诊断报告与周期战报出现原始英文供应商代码。

**本轮与正式发行 CI 已跑：** PR #100（`8e3136d`）、PR #101（`639cda6`）、PR #102（`4cf4729`）与 PR #103（`66dcbb5`）合入 `main` 前均通过全部 **6/6 云端检查**；正式 [发行流 #51556659647](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647) 第 2 轮仅重跑失败任务后全部 **14 项任务全绿通过**（第 1 轮中 **13/14** 项任务一次全绿通过，仅 `Verify Published Reader Installation on macOS (interrupted)` 因 GitHub `macos-15` 公共池排队 15 分钟超时取消且 0 步执行；第 2 轮 40 秒补齐通过）：双架构完整测试与依赖审计（SQLite + PostgreSQL + 全量 `npm run test:js`）、四平台原生组包与冷安装验收（含 `macos-arm64`）、原生双架构 GHCR 镜像与多架构清单、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356193)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369352930)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369355249)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356130)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `2b160e67e00b48ca2983a05dde5640278a18d54023d60e053f01c683aea3ce71`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.6.2` 历史 17 项资产保留状态均已独立下载核对通过；macOS Apple Silicon 隔离桌面 Chrome（纯合成 `example.com` 数据，未触碰本机生产数据）已完成 PR #100 修复、PR #101 项目切换器与目录卡片设置/删除交互，以及 PR #102 4 家国产引擎表单预设切换的浏览器复验。

**未跑 / 待验收：** 腾讯混元、百度千帆、智谱清言、月之暗面 Kimi 与 OpenAI 5 家监测引擎的真实付费联网 API 调用验收；发版后经公开入口从 `v0.6.2` 跨版本升级至 `v0.6.3` 现场复核；真实付费 LLM 重跑诊断提示词、真实公网客户官网与外链抓取及历史延续待验收项。

## v0.6.2（2026-12-24，已发布）— 客户版诊断与周期战报、多引擎推荐排位与问集健康度、官网盲区与事实穿透漏斗、出站解码加固及桌面实测阻断修复

已通过 [GitHub Release v0.6.2](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.2) 正式发布，对应构建源 `6c15c2de318392e85df7fd58982c3cb4eb4e8ed4`，统一 `SHA256SUMS` 摘要为 `1dc93e7a8217c9f07cb24d86dc72ec31ddf9c08ec49db4c81a4d62c86f34446e`（替代此前因 GitHub `macos-15` 公共池排队超时未完成资产发布的 `v0.6.1` `#51069508069`，累计包含 `v0.6.1` 筹备内容 PR #88 · `deaa6fa` 与 `release.yml` 原生双架构 Docker 构建 `84abcaa`）；`v0.6.0`、`v0.5.0`、`v0.4.3`、`v0.4.2`、`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **客户版诊断与周期战报导出及跨项目素材隔离（PR #94 · `c635d95`）**：新增 `ClientDiagnosisReportRenderer`、`ClientPeriodicReportExporter::toClientHtml()`、`client-html` 与 `?audience=client` 导出入口，统一将遗留 `GEO MVP Analysis` 展示文案归一化为「综合诊断」，向诊断报告注入已落库监测证据，并移除 `SkillExecutionController::enrichBriefFromMaterials()` 中跨项目随机兜底素材逻辑；同步补充前端导出按钮与诚实失败提示。
- **品牌事实卡公网穿透漏斗看板（PR #93 · `fa2aaf5`，`PR-2B`）**：新增零模型费、零出站请求的 `BrandFactPenetrationFunnelService` 与只读端点 `GET /api/v1/projects/{projectId}/fact-cards/penetration-funnel`，对齐生效品牌事实卡在官网体检、按来源去重的外链复核（不可验证链接单列）与 AI 幻觉核查三面的穿透瓶颈，兼容旧版快照（缺 `presence` 返回 `null` 不伪造 0%），并在 `#projectFactCardsSection` 新增零内联样式 `#factPenetrationModule`。
- **官网「图片化 / 重脚本盲区」与事实卡纯文本覆盖率检测（PR #92 · `f9cbb59`，`PR-2A`）**：扩展 `PageFactExtractor::extractForTechnicalAudit()` 输出 `media_and_density` 与 `heavy_html_low_text` / `image_heavy_low_alt` 盲区标记，扩展 `BrandFactPageConsistencyService::evaluate()` 输出正向 `presence` 覆盖率并修复千分位数值误报，落盘至官网体检、Markdown 导出及 GEO-08 `PublicationDriftCheckService`。
- **GEO-07 问集健康度护栏、商业表头兼容与意图挖掘一键预填（PR #91 · `cd32663`，`PR-1B`）**：新增纯确定性问集健康度分级与软告警、`AiVisibilityQuestionSetTableCodec` 商业导出表头别名兼容与缺品牌列预判，以及只读预填接口 `GET /api/v1/projects/{projectId}/visibility/question-sets/from-intent-execution/{executionId}`（0 模型费、0 写库、默认勾选非品牌泛搜题）。
- **确定性推荐位次与未配置竞品发现（PR #90 · `6c754e5`，`PR-1A`）**：新增 `AiVisibilityAnswerRankingExtractor`（0 模型调用）计算首推率 / Top-3 率 / 平均位次（纯段落体诚实回退 `first_mention_order`）并抽取未配置高频推荐品牌（不自动计入 SOV 分母），前端支持一键预填至竞品配置草稿。
- **有界 gzip/deflate 出站解压、错误映射与依赖安全升级（PR #89 · `18910fc`）**：增强出站有界 gzip/deflate 解压与 Fake-IP CNAME 暴露，明确映射 `unsupported_encoding`，在 `#result/{id}` 视图补齐 M1/M4 面板挂载代码，并最小升级 `pypdf`（`7.0.1 → 7.2.0`，修复 `CVE-2026-150312`），同步 `Dockerfile`、`licenses/portable-python.json` 与 `THIRD_PARTY_NOTICES.md`。
- **发版前桌面浏览器实测阻断修复（PR #95 · `79547ca`）**：在 `main`（`c635d95`）隔离桌面 Chrome 实测中拦下并修复两处真实缺陷：(1) `ClientPeriodicReportExporter::renderSafeLink()` 新增 `$emptyText` 参数，修复客户版周期战报已登记官网时误把「暂未登记独立官网」当作链接文本的问题；(2) 在 `window.GEO` 导出 `renderResultPageLoaded` / `showResultPageNotice` 并统一经 `GEO.*` 派发，修复 `#result/{id}` 文章视图 M1/M4 面板在真实浏览器中未挂载的宿主契约漂移，同时补充 `showResultPageNotice` 清理包装与两套红绿回归测试。

**本轮与正式发行 CI 已跑：** PR #89–#95 均在合入 `main` 前通过全部 **6/6 云端检查**；正式 [发行流 #51351791776](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776) 第 2 轮仅重跑失败任务后全部 **14 项任务全绿通过**（第 1 轮中 8/8 实际执行任务一次通过，`Assemble & Verify macos-arm64 Portable Release` 因 GitHub `macos-15` 公共池排队 15 分钟超时取消；第 2 轮补齐 `macos-arm64` 组包、资产发布与四项公开入口验收）：双架构完整测试与依赖审计（SQLite + PostgreSQL + 全量 `npm run test:js`）、四平台原生组包与冷安装验收（含 `macos-arm64`）、原生双架构 GHCR 镜像与多架构清单、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205300)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205335)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205229)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205160)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `1dc93e7a8217c9f07cb24d86dc72ec31ddf9c08ec49db4c81a4d62c86f34446e`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.6.0` 历史 17 项资产保留状态均已独立下载核对通过；macOS Apple Silicon 隔离桌面 Chrome（`127.0.0.1:8098` + `file://`，`1440×900` 与 A4 `794×1123`，纯合成 `example.com` 数据，未触碰本机 `127.0.0.1:8000`）已完成 PR-2A/2B、PR #94 导出与综合诊断视图、PR-1A/1B 可见性页及 PR #95 两处修复的端到端视觉与交互复验（零控制台报错、零横向溢出、零意外写入）。

**未跑 / 待验收：** 发版后经公开入口从 `v0.6.0` 跨版本升级至 `v0.6.2` 现场复核；真实付费 LLM 重跑新版诊断提示词、真实公网客户官网与外链抓取；以及历史延续待验收项（`PUB-02`/`PUB-03` 其余国内渠道真实账号验收、带杀软 Windows 个人机跨版本升级、OpenAI 真实付费联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器手工点击）。

## v0.6.1（2026-12-22，未正式发布，已由 `v0.6.2` 替代）— `v0.6.0` 便携真机阻断修复、第三方直连模型自动发现、桌面 TUN Fake-IP 安全兼容与上游安全升级

> 本节所列改动已累计并入 `v0.6.2`；此前 `v0.6.1` 标签发行流（`#51069508069`）因 GitHub `macos-15` 公共池排队超时取消而未完成正式资产发布，`portable/release-pin.json` 与文档下载入口仍保留在已发布的 **`v0.6.0`**。

- **前端真机缺陷与交互修复（PR #88 · `deaa6fa`）**：修复便携桌面单人模式 `#content-library` 的 `MutationObserver` 无限循环卡死（P0），过滤文章轻改抽屉自身面板变更，同项目切回 `#projects` 时保留 GEO-04 的 M1 可抽取度体检结果，去除顶栏独立「换 Logo」按钮（保留「个人设置」中的完整品牌/Logo 配置），并完善图文草稿缺失绑定账号或账号停用时的按钮禁用与错误提示。
- **第三方直连模型自动发现、阿里云百炼 Token Plan 适配与全局 Key 输入体验（PR #88 · `deaa6fa`）**：新增 `DirectModelDiscoveryService` 与 `POST /api/v1/ai-keys/models` 发现端点（不跨工作区读取已存 Key、响应绝不回显明文 Key）；贴入 API Key 自动识别供应商与可用端点并收敛为单一下拉框，仅同步未配置的视觉/文生图槽位而不覆盖已有配置；全部 5 个模型槽位统一增加 `已输入 N 位` 实时计数与一键清空 `×`。
- **便携桌面单人模式 TUN Fake-IP 安全兼容与官网体检 `sameAs` 继承（PR #88 · `deaa6fa`）**：新增 IPv6 Fake-IP（`fdfe:dcba:9876::/48`）识别；仅在 `PortableDesktopAccess::enabled()`、HTTPS 443（模型预设按配置端口）、非 IP 字面量、精确匹配内置官方模型预设或内置 `PublicationPlatform` 域名且不含任何真实私网/回环/元数据/ULA/映射/过渡地址时放行并优先公网或 IPv4 Fake-IP，全程保持完整 TLS CA 与主机名校验；多租户模式与非白名单域名仍 100% 拦截。同时让 GEO-04 在显式入参为空时继承项目 M2 `official_same_as`。
- **浏览器扩展 `0.7.0` 稀土掘金草稿修复（PR #88 · `deaa6fa`）**：在空编辑器守卫中剥离 CodeMirror 5 / DraftJS 零宽字符 `\u200B`，移除掘金静态「自动保存」文案误匹配，并优化 CodeMirror 文本框聚焦粘贴。
- **上游依赖安全升级与临时单条 `pip-audit` 豁免（PR #88 · `deaa6fa`）**：最小升级 `laravel/reverb`（`v1.10.2 → v1.15.0`，MIT）与 `league/commonmark`（`2.10.12 → 2.11.1`，BSD-3-Clause），同步 `THIRD_PARTY_NOTICES.md` 全部 128 项锁定依赖；针对上游尚无修复版的 `pillow 13.0.0` `CVE-2026-137940`（`GHSA-rr9w-vmjp-9cg9`，`fixed_in: []`，本仓零 `PIL.ImageMath` 调用），在 `.github/workflows/tests.yml` 添加精确单条临时豁免 `--ignore-vuln CVE-2026-137940`，待 `pillow>=13.1.0` 发布并锁版后移除。

**本轮已跑（PR #88 与真机实测）：** PR #88（合并提交 `deaa6fa`，head `abaea27`）在合入 `main` 前通过全部 **6/6 云端检查**：双架构 `Tests`（`linux/amd64` 9m41s、`linux/arm64` 12m10s；覆盖 SQLite 2,139 / PostgreSQL 555 / 全量 `npm run test:js` 含 `direct-model-discovery.test.mjs` / `composer audit --locked` 0 advisories / `npm audit --package-lock-only` 0 vulnerabilities / `pip-audit` 含单条临时豁免）、3 项 `Portable Runtime Verification` 与 `PR Body Check`；macOS Apple Silicon 隔离便携测试实例（`mode=desktop`，TUN 开启）已完成非 Magpie 第三方直连文本模型轻改（保存新版本自动退回 `draft`）、稀土掘金全新 Markdown 草稿自动绿灯回读 + 人工发布 + `PUB-04` 公开链接回填，以及内置官方发布平台 `GEO-08` 只读基线快照实测。

**未跑 / 待验收：** `v0.6.1` 正式打标发行流（12 项任务，含四平台便携包、双架构 Docker 镜像与四项公开标准安装入口）；发版后经公开入口从 `v0.6.0` 跨版本升级至 `v0.6.1` 现场复核；以及历史延续待验收项（`PUB-02`/`PUB-03` 其余国内渠道真实账号验收、带杀软 Windows 个人机跨版本升级、OpenAI 真实付费联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器手工点击）。

## v0.6.0（2026-12-18，已发布）— GEO 内容工作台 v2.0 原生实证能力闭环（M0–M5）、本机 Magpie 轻改实测与依赖安全升级

已通过 [GitHub Release v0.6.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.0) 正式发布，对应构建源 `e7b7786717fb9379a90630cb8cfce9e179c0b5cc`，统一 `SHA256SUMS` 摘要为 `9b74a442557740cc176b9816abdbec09b6b9894355e3200cfca27300fa9dbc7d`；`v0.5.0`、`v0.4.3`、`v0.4.2`、`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **M0–M1 上游技能底座修正与零模型费 GEO 就绪度确定性体检（PR #87 · `3fa0f80`）**：在不动 `resources/skills/upstream-lock.json` 与 `AiVisibilityEntityConfigService` 监测口径哈希前提下，修正多引擎监测能力提示词边界；新增 `ArticleGeoReadinessAnalyzer`（四维加权、段落直接作答就绪率硬封顶、8 大证据块、RAG 六步漏斗、版本前后对比与品牌事实卡一致性确定性核查）、`GET /api/v1/articles/{id}/geo-readiness`、`POST /api/v1/articles/geo-readiness/preview` 与 `public/geo-article-readiness.js`，并联动站点诊断 GEO-04 卡片与 GEO-03 内容翻新摘要。
- **M2 项目内容实体档案、L1/L2 引语库与全写作真值注入（PR #87 · `3fa0f80`）**：新增 `ProjectContentEntityProfileService`、`ProjectWritingGroundTruthBuilder`、`GET/PUT /api/v1/projects/{id}/content-entity-profile` 与 `public/geo-entity-profile.js`，在项目主页维护 Organization/WebSite/`sameAs`/ContactPoint 与 L1/L2 具名引语白名单，并将生效品牌事实卡与实体档案自动注入全写作与接力链路（共享一致快照）；同步落地对比/榜单两段式正文附录剥离与 `JsonLdConsistencyAnalyzer` 一致性核验。
- **M3 原生「轻改 vs 深改」双轨内容改写工作流（PR #87 · `3fa0f80`）**：新增 `2026_12_18_000001_create_article_polish_claims_table` 迁移、`ArticleGeoQuickPolishService`、`ArticlePolishCheckpoint`、`ArticleQuickPolishController` 与 `public/geo-article-polish.js`；轻改严格执行 `claim → quick-polish → seen` 付费幂等确认与未知结果冻结不重发，生成前后就绪度对比与事实卡复核预览而不覆写原稿，确认 `apply`（0 额外模型费）对已发布/已审文章强制退回 `draft` 并保存新版本快照（绝不自动发布）；深改保持 `auto_execute=false` 零费用预填跳转「内容优化」技能。
- **M4 结构化标题包、站内防蚕食查重与独立站 Publish Meta / JSON-LD `@graph`（PR #87 · `3fa0f80`）**：新增 `TitleGeoEvaluator`、`ArticlePublishMetaBuilder`、`GET /api/v1/articles/{id}/publish-meta`、`public/geo-title-packages.js` 与 `public/geo-article-publish-meta.js`；标题库与标题报告输出 6 字段标题包、中英等宽字数评价、同项目非回收站文章防蚕食预警（相似度 `>= 0.65`）与零费用写作/新建草稿移交；独立站元数据面板仅基于项目实体档案、署名作者与正文确定性生成 `Organization/WebSite/Person/Article/HowTo/FAQPage` `@graph` 与 `<head>` 片段（零编造、`</script>` XSS 安全转义、剪贴板诚实失败回退），国内三方渠道复制正文保持零 JSON-LD 混入。
- **M5 真机浏览器走查缺陷修复、测试隔离与上游安全升级（PR #87 · `13aeb83` / `196f519` / `dd3238a`）**：
  - 真实浏览器走查拦下并修复多版本文章抽屉 `MutationObserver` 微任务死循环卡死、打开抽屉重复请求 `/publish-meta` 及未选项目查重误显 `无站内撞题` 3 项前端缺陷（补齐不动点与去重 JS 回归测试）；
  - 修复 `AutomationDynamicInputTest` / `TaskOrchestrationTest` / `GeoMvpWorkflowTest` / `GeoAnalysisReliabilityTest` 的 `reports` 磁盘跨用例隔离；
  - 最小化升级 `composer.lock` 中 `guzzlehttp/guzzle`、`symfony/*`（6 项）与 `vlucas/phpdotenv` 修复上游安全通告（`composer audit --locked` 与 `npm audit --package-lock-only` 均为 0 漏洞），同步对齐 `THIRD_PARTY_NOTICES.md` 全部 128 项依赖。

**本轮与正式发行 CI 已跑：** PR #87（`3fa0f80`，head `dd3238a`）在合入 `main` 前通过全部 6/6 云端检查；正式 [发行流 #50216533673](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673) 全部 **12 项任务一次全绿通过**（无重跑）：双架构完整测试与依赖审计（SQLite + PostgreSQL + 全量 `npm run test:js`）、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452687)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452723)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452688)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452739)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `9b74a442557740cc176b9816abdbec09b6b9894355e3200cfca27300fa9dbc7d`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.5.0` 历史 17 项资产保留状态均已独立下载核对通过；macOS Apple Silicon 本机隔离实例（`127.0.0.1:8099`）已完成 5 条核心交互路径真实浏览器走查，并接入本机 Magpie（`0.1.6606` / `qwen-token-plan/qwen3.8-flash`）完整实测路径 2 真实模型轻改预览（`90 → 97`、冲突 `1 → 0`）→ 确认保存 `v3`（自动退回 `draft`，0 额外模型费）→ `v2 ↔ v3` 就绪度对比 → `v3` 独立站 `@graph` 元数据渲染。

**未跑 / 待验收：** 非 Magpie 第三方直连文本模型轻改实测、真实个人机通过公开入口从 `v0.5.0` 升级至 `v0.6.0` 的桌面体验复核，以及历史延续待验收项（国内渠道真实账号验收、带杀软 Windows 个人机跨版本升级、OpenAI 真实付费联网调用等）。

## v0.5.0（2026-12-15，已发布）— 国内开放信源发布链路、浏览器草稿助手 `0.7.0`、用户确认公开链接回传与全流程自测体验升级

已通过 [GitHub Release v0.5.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.5.0) 正式发布，对应构建源 `fb8ae161ca89b763fd7d6cbd8c2c87f3c7c06fc3`，统一 `SHA256SUMS` 摘要为 `97fe4e22e13f4895f9cbe9a7c1f6329cb9a3ca5883deaca919efa19d5f1c36cd`；`v0.4.3`、`v0.4.2`、`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **按平台一键复制与浏览器助手统一适配器框架（`PUB-01b` / `PUB-01c`，PR #83 · `373457e`）**：新增 `PublicationCopyFormatter`、`GET /api/v1/manual-publications/{id}/copy-payload` 与 `public/geo-publication-copy.js`，按目标平台生成可直接粘贴格式（微信公众号内联样式 HTML、头条/百家号/搜狐号/网易号通用富文本、CSDN/稀土掘金/腾讯云开发者社区原生 Markdown），严格遵循剪贴板接口可用性核验与诚实失败提示；新增 `browser-extension/src/adapter-framework.js` 与 `image-boundary.js`，收敛知乎/微博桥接与 worker、统一 `PROBE` 版本/实例绑定与 `published: false` 草稿回执，补齐公开 HTTPS / 最多 20 张 / 拒绝内网与危险标签图片边界。
- **第一批 5 家国内图文渠道浏览器草稿助手（`PUB-02`，PR #84 · `28f7074`，实验适配）**：新增 `GraphicBrowserDraftService`、`browser-draft` API、`public/geo-browser-drafts.js`（微信公众号浏览器草稿与现有官方 API 并存）与扩展 5 平台适配器（今日头条、微信公众号、搜狐号、网易号、百家号），坚持只保存草稿、发布按钮黑名单与写入回读校验；上述 5 渠道均标注实验适配，待逐个真实账号验收。
- **第二批 5 家垂直渠道与用户确认后回传公开链接（`PUB-03` / `PUB-04`，PR #85 · `cc09638`）**：扩展 `0.7.0` 浏览器助手（权限保持仅 `storage`）支持 CSDN、稀土掘金、腾讯云开发者社区原生 Markdown 草稿、知乎回答草稿与小红书图文笔记预填（均为实验适配）；新增 `POST /api/v1/manual-publications/{id}/backfill-public-url`、`public/geo-public-url-backfill.js` 与扩展只读公开页检测器，使用者在目标平台手动公开发布并打开公开文章页后，经 `user_confirmed=true` 人工确认与 `PublicationPlatform::acceptsPublishedUrl` 严格校验回填真实公开链接，自动衔接 GEO-08 漂移复核与 GEO-08B 回链漏斗（未拿到真实公开链接绝不登记为已发布）。
- **端到端真机自测缺陷修复与 9 项工作台交互升级（PR #85 · `b95f179`..`60d4612` & PR #86 · `a704aa5`）**：
  - 修复本机便携免登入口直进工作台、知识库重复点选文件不清空已上传列表、工具调用期间隐藏误导性 `已记录 0 次模型调用 · 0 tokens`、日期输入框点击即弹选择器、新建发布单自动切到详情与风险扫描可读摘要、稀土掘金 CodeMirror 草稿写入与预览归一化回读校验；
  - 落地 9 项全流程自测交互改进（PR #86）：代理 Fake-IP（`198.18.0.0/15`）出站拦截附带可操作中文排障指引（贯穿 GEO-08/GEO-04/URL 导入与知识库抓取，安全边界零放松）、发布单终态隐藏过时推进提示、草稿态开放一键复制并新增顶部一键「开始发布（进入进行中）」及便携单人模式一键「确认定稿」（保留风险闸门、审计流转与多人审稿模式）、扩展检测不到公开文章页时引导跳出发布成功过渡页（如 `/published`）、质量门禁拦截产物提供零额外扣费「预填修正要求重生成」与严格草稿态「转存为文章库草稿」（修复真实 DOM `NodeList` 兼容）、素材页「AI 生成配图」/「批量生成标题」升级为次按钮并补充空态直达入口、多段落提示卡纵向堆叠与统一 `billing_pending` 措辞、GEO-08 复核时间改本地时区并中文化平台名，以及裸 URL 与紧随中文标点间自动补空格避免掘金等平台把标点吞进超链接。

**本轮与正式发行 CI 已跑：** PR #83（`373457e`，`Tests` [#49210853574](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853574) / `Portable Runtime Verification` [#49210853558](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853558)）、PR #84（`28f7074`，[#49241643239](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49241643239) / [#49241643283](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49241643283)）、PR #85（`cc09638`，[#49468069993](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49468069993) / [#49468069761](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49468069761)）与 PR #86（`a704aa5`，[#49480079348](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49480079348) / [#49480079426](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49480079426)）均在合入 `main` 前一次性通过全部 6/6 检查；正式 [发行流 #49482553668](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668) 全部 **12 项任务一次全绿通过**（无重跑）：双架构完整测试与依赖审计（SQLite + PostgreSQL + 全量 `npm run test:js`）、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459396)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459367)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459450)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459337)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `97fe4e22e13f4895f9cbe9a7c1f6329cb9a3ca5883deaca919efa19d5f1c36cd`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.4.3` 历史 17 项资产保留状态均已独立下载核对通过；macOS Apple Silicon 本机 Chrome 隔离实例（`127.0.0.1:8010`）已完成以本产品真实走通「知识库导入 → 品牌事实卡 → 科普解释文章生成 → AI 配图 → 发布单草稿/一键复制 → 稀土掘金草稿写入与人工公开发布 → 扩展公开链接回传（`PUB-04`）→ GEO-08B 登记与 GEO-08 代理 Fake-IP 排障提示」全流程自测，以及 PR #86 全部 9 项交互改动的真机浏览器逐项核验。

**未跑 / 待验收：** 稀土掘金 `60d4612` 预览归一化自动绿灯回读的二次全新草稿现场复验与关闭本机 TUN 代理后的公网 GEO-08 真实回链抓取；`PUB-02`（今日头条、微信公众号浏览器草稿、搜狐号、网易号、百家号）与 `PUB-03` 其余 4 渠道（CSDN、腾讯云开发者社区、知乎回答、小红书图文笔记）的真实账号现场实测；以及历史延续待验收项（带杀软/沙箱 Windows 个人机跨版本升级、OpenAI 真实联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验）。

## v0.4.3（2026-12-14，已发布）— 便携版无壳层调度器 `yanji:scheduler`、控制端点超时与身份报错解耦及 AI 助手排障护栏

已通过 [GitHub Release v0.4.3](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.4.3) 正式发布，对应构建源 `703427c6df0fbcef9772c7e907e6d5ccd3910e85`，统一 `SHA256SUMS` 摘要为 `b441caa7eaf67c2996d091a0966d1c347e6d10ca0365c61a41b94ec7a0d844cc`；`v0.4.2`、`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **便携版无壳层调度器循环 `yanji:scheduler`（`ba07136`）**：新增 `App\Console\Commands\PortableSchedulerCommand`，并将 Windows 与 Unix 便携托管器（`portable/src/Supervisor.php`）的调度器进程由 Laravel `schedule:work` 切换为 `yanji:scheduler`。启动时立即进程内写入首次 `ops:heartbeat` 心跳（无需等待整分钟边界），每个整分钟经 `proc_open(..., ['bypass_shell' => true])` 直接按参数数组拉起各到期 Artisan 任务，彻底消除 Windows 下 `cmd.exe` 二次嵌套执行被安全软件/Defender 或沙箱拦截报 `Access is denied.` 的问题；完整保留 `YANJI_UPGRADE_HOLD` 维护门过滤与 `withoutOverlapping()` 互斥释放，并在启动子进程前锚定 `$since` 消除同秒心跳竞态。
- **托管器控制端点超时/断连与身份错误解耦及脱敏启动诊断（`ba07136`）**：新增 `Supervisor::classifyControlReply()`，严格区分 `stop` 控制端点超时（标注内部控制端口与网页端口不同）、进程退出断连（回退至 `assertNoOrphans()` 核验 `services.lock`）与真实路径身份不匹配（明确说明 `control.json` 的 `instance` 为实例目录路径 SHA-256，与 `.env` 的 `YANJI_INSTANCE_ID` 无关）；将 Unix 控制读超时由 3 秒放宽至 5 秒；启动失败或超时时附带未就绪服务及脱敏日志尾部摘录，Windows 命中 `Access is denied.` / 拒绝访问时给出明确的安全软件放行指引。
- **AI 助手排障红线文档与全套回归测试（`ba07136`）**：在 `docs/INSTALL-AGENT.md` 明确 `run/control.json` 的 `instance`（路径哈希）与 `port`（随机内部控制 RPC 端口）语义，禁止智能体手改内部文件或盲杀进程；新增 `PortableSchedulerCommandTest`、`PortableSupervisorControlAndDiagnosticsTest`、升级 `PortableCrossVersionUpgradeTest` 并补充 `scripts/checks/test_docs_craft.py` 守门断言。

**本轮与正式发行 CI 已跑：** 代码提交 `ba07136` 与构建源 `703427c6df0fbcef9772c7e907e6d5ccd3910e85` 在打标前通过双架构 `Tests`（[#49215921699](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49215921699) / [#49218831774](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49218831774)）与 3/3 `Portable Runtime Verification`（[#49215921723](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49215921723)，含原生 Windows x64 冷装与 `yanji:scheduler` 验收）。正式 [发行流 #49220622262](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262) 全部 **12 项任务一次全绿通过**（无重跑）：双架构完整测试与依赖审计、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304057)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303937)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303986)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304008)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `b441caa7eaf67c2996d091a0966d1c347e6d10ca0365c61a41b94ec7a0d844cc`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.4.2` 历史 17 项资产保留状态均已独立下载核对通过。

**未跑 / 待验收：** 真实带杀毒软件 / WorkBuddy 沙箱的 Windows 个人电脑现场跨版本升级复测；以及 `v0.4.2` 延续的待验收项（便携跨版本升级保留自定义 Logo、新版阅读/导出/10 份技能报告桌面与 PDF 目视抽检、7 个新增平台真实账号链接格式核对、OpenAI 真实联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验）。

## v0.4.2（2026-12-14，已发布）— 自托管品牌与 Logo 自定义、全链路石白深松阅读与交付统一、便携 CLI 升级、R12 修复与国内 7 平台登记底座

已通过 [GitHub Release v0.4.2](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.4.2) 正式发布，对应构建源 `1a6aa2243bc7e8965a28228b9d5cf8b4211541b3`，统一 `SHA256SUMS` 摘要为 `eea3188972d8f54b8892feac611a5d76f28d0e16b4d0cb32634b4f350657979b`；`v0.4.1`、`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **自托管与便携实例自定义品牌与 Logo（`442161f`）**：新增 `2026_12_13_000001_add_branding_columns_to_instance_and_tenants` 迁移与 `BrandingService`，支持实例级与工作区级自定义品牌名和 Logo（仅允许 PNG/WebP/JPG、≤ 2 MB，经 `finfo` MIME 与 `getimagesizefromstring` 魔数/尺寸校验，严格拒绝 SVG 与伪造文件），文件存于 `Storage::disk('local')`（随便携备份/恢复与跨版本升级保留），内部路径对序列化隐藏；新增租户品牌 API、平台审计实例品牌 API、公开实例 Logo 只读路由（`nosniff`）、顶栏快捷入口与个人设置表单（`public/geo-branding.js`）及 `CustomBrandingTest` / `branding-client.test.mjs` 回归测试。
- **全链路阅读排版、对外交付物与 10 份技能报告统一「石白 + 深松 `#2D5F4C`」（`176a91b`、`4663478`、`464b245`、`46104c6`、`de80078`）**：
  - 修复工作台阅读区 `h2/h3/h4` 字阶折叠与 `font-synthesis: none` 下中文 `<em>` 隐身缺陷，新增 `--md-type-article-h2` 与纯 `ease-out` 动效令牌，清除 `transition: all` / `ease-in-out` / 弹性过冲与装饰性粗左边框，将 `geo-login.css` 与 `geo-reading.css` 纳入 `scripts/ui-component-audit.mjs` 静态门禁，统一顶栏 `20×20` 图标；
  - `WeChatArticleExporter` 清理旧 Tailwind 亮蓝与冷灰、改为正体中文 `<em>` 与三线表；`ClientPeriodicReportExporter` 升级为纯白纸出版物风格、三线表与安全 A4 打印断页；
  - 新增 `skill-overlays/report_theme.py` 单一事实源，将全部 10 份技能覆盖层报告渲染脚本（含旧版松墨青禾 `render_panorama.py` 与 9 份 Kami 脚本）统一收口至言及石白深松色板、中文微字距/标点悬挂、三线表与无 `rgba()` 打印安全规则（完整保留 `html_kami_fonts_packaged`、`subset_fonts` 与 `_normalize_pairs` 外部契约）；
  - 精简重构中英文 `README` 与 `AGENTS.md`（历史提交证据归档至 `docs/incidents.md`），新增 `tests/js/reading-and-delivery-craft.test.mjs`、`tests/python/test_skill_overlays_brand_theme.py` 与宿主机 `scripts/checks/test_docs_craft.py` 守门测试。
- **便携版 CLI 交互体验升级（`208293b`）**：新增 `portable/src/CliOutput.php` 并接入 `portable/yanji.php`：`yanji help` 保留首行 `yanji start | stop ...` 概要契约并按功能分组对齐（纯几何符号、无 Emoji）；`yanji status` 与 `yanji doctor` 新增 `--json` / `--pretty` 互斥开关，非 TTY 管道与 `--json` 严格输出纯 JSON，交互式 TTY 或 `--pretty` 渲染可读终端视图并遵循 `NO_COLOR`、`TERM=dumb` 与 Windows VT100 检测。
- **缺陷修复、依赖安全与国内发布底座一期（PR #79 `92ee518`、PR #80 `87d7647`、PR #81 `3ebdf31`、PR #82 `0a496fd`）**：
  - 修复 R12 官网技术体检在 `GEO.downloadBlob` 与 `GEO.downloadText` 均缺失时跳过下载却误报成功的缺陷，补充原生 `URL.createObjectURL` 回退与双守卫回归测试；
  - 升级 `laravel/pint` 至 `v1.32.3` 修复 `GHSA-x3fj-vxgr-g763`；
  - 落地 `PUB-01a`：在 `PublicationPlatform` 与 `ManualPublicationAccount::PLATFORMS` 新增今日头条、百家号、搜狐号、网易号、CSDN、稀土掘金、腾讯云开发者社区及严格公开文章 URL 校验规则（仅支持人工发布记录与回链登记，不代表自动发布）；
  - 合并沉淀 PR #53 与 `v0.4.1` 实机 QA 复盘经验至 `LESSONS.md` 与 `AGENTS.md`。

**本轮与正式发行 CI 已跑：** 构建源 `1a6aa2243bc7e8965a28228b9d5cf8b4211541b3` 在合入及打标前通过双架构 `Tests`（[#49193993091](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49193993091)）与 3/3 `Portable Runtime Verification`（[#49193993041](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49193993041)，覆盖 `442161f` 新迁移与 `VERSION=0.4.2`）。正式 [发行流 #49196857156](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156) 全部 **12 项任务通过**（其中 `Verify Published Reader Installation on macOS (fresh)` 首轮 `#151356119780` 因 `installed_services_status_failed` 失败，重跑失败任务后 `#151357885734` 通过）：双架构完整测试与依赖审计、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357885734)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887670)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887583)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887039)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `eea3188972d8f54b8892feac611a5d76f28d0e16b4d0cb32634b4f350657979b`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 `v0.4.1` 历史 17 项资产保留状态均已独立下载核对通过。

**未跑 / 待验收：** 便携版跨版本升级保留自定义 Logo 现场实机复验；新版公众号/周期战报/10 份技能报告与深松阅读排版在真实桌面浏览器及 PDF 阅读器的目视抽检；7 个新增国内平台真实账号公开链接格式核对；以及既有待验收的 OpenAI 真实联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验。

## v0.4.1（2026-12-12，已发布）— `v0.4.0` 端到端实机 QA 阻断修复补丁版

已通过 [GitHub Release v0.4.1](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.4.1) 正式发布，对应构建源 `833a7aec15bc523e2da42f8953b941109d1e74d1`，统一 `SHA256SUMS` 摘要为 `e361f7ad7a3bad640cc347450de7455bf32f6013ec3e46611d4e8713b6032e94`；`v0.4.0`、`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **品牌事实卡、趋势纠偏与全局表单交互修复（PR #76 · `57058d6`、`79e1b96`、`bf6f9c1`、`767c507`）**：在 `public/geo-fact-cards.js` 注册 `projects` 视图加载器，使知识库上传文档后切回项目工作台即时刷新 AI 抽取文档下拉框；在共享 `apiWithSessionRetry()` 中自动序列化纯对象 JSON 请求体并补齐默认 `Content-Type: application/json`（保持 `FormData`/`Blob` 等原生对象不变），修复品牌事实卡与趋势纠偏 10 处写接口 HTTP 422；排除复选框/单选框受全局 `input { width: 100%; min-height: 40px }` 拉伸破版；修正事实卡公开导出误调不存在的 `GEO.buildHeaders` 改为真实 `GEO.authHeaders`，修复导出公开 JSON/Markdown 必报 HTTP 401。
- **官网 GEO 体检导出与 GEO-08/08B 发稿回链模块修复（PR #76 · `13dc5b7`、`05b6f3a`）**：修正 `public/geo-site-audit.js` 中 4 处 `GEO.downloadBlob(filename, blob)` 与 `GEO.downloadText(filename, text)` 参数顺序，修复官网体检 Markdown / JSON / Schema / `llms.txt` 下载抛 `createObjectURL` 异常；将 `public/geo-publication-checks.js` 从不存在的 `window.GEO_WORKBENCH` 对齐到真实 `window.GEO`、`GEO.api` 与 `document.getElementById` 并注册 `projects` 视图加载器，恢复批量公开链接登记、四态回链漏斗与只读漂移复核。
- **PHP 8.5 周期战报 UTF-8 兼容、第三方信源主机名清洗与解释型文章兜底校验修复（PR #76 · `bfc4a20`、`c0eef64`、`9981235`）**：在周期战报与信源引用提取服务中截断全角标点、改用 UTF-8 `/u` 正则并在调用 `parse_url()` 前对非 ASCII 字节做 RFC 3986 百分号编码，修复便携版 PHP 8.5 环境下含中文路径或中文括号紧邻链接时生成周期战报报 HTTP 500；清理 Markdown 加粗/斜体包裹链接残留的 `)**` 尾标点，避免污染第三方信源与未归类域名 Top 8；扩展 `SkillDeliveryAssembler::coreAnswerCheck()` 仅在无外部渲染管线的纯 Markdown 兜底模式（`$structured === []`）下提取开篇核心回答执行同一 80–120 字校验，不削弱结构化渲染契约与字数闸门。

**本轮与正式发行 CI 已跑：** PR #76（`1ab6ef5`）与 PR #77（`34d1282`）合并前均通过 GitHub Actions 全部 6/6 检查（双架构 `Tests`：Linux amd64/arm64 SQLite + PostgreSQL 全量 PHPUnit、`npm run test:js`、依赖漏洞审计与镜像许可校验；双架构 Linux 11 技能便携渲染验证；原生 Windows x64 便携构建与冷装恢复验收；`PR Body Check`）。正式 [发行流 #48941491854](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854) 全部 **12 项任务通过**（首轮因 QEMU 模拟 `linux/arm64` 执行 `npm ci` 偶发超时触发重跑失败任务后全绿）：双架构完整测试与依赖审计、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734169)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734161)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734213)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734194)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `e361f7ad7a3bad640cc347450de7455bf32f6013ec3e46611d4e8713b6032e94`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.4.0` 历史 17 项资产保留状态均已独立下载核对通过；macOS Apple Silicon 本机独立桌面浏览器（`1440×900`）已完成 9 步端到端 GEO 闭环实测与 9 处修复前后复验（含 1024 维 MD/CSV/URL/XLSX 入库、品牌事实卡 AI 抽取/审批/导出、真实公网官网只读体检与 3.4 节事实冲突检出、16 问火山方舟豆包 + 阿里云百炼 `qwen3.7-plus` 32 次联网并排采样与 `composite_score === null` 核验、8 类信源分布与自定义归类、零费用确定性幻觉核查与纠偏简报、三大微动作零静默扣费预填、真实解释型文章 + `1024×1024` AI 配图阅读抽屉与 DOCX/HTML/MD 导出、3 条真实公开链接回链漏斗及离线周期战报 HTML 零 CSP/零报错/零溢出）。

**未跑 / 待验收：** OpenAI 真实付费联网调用；真实飞书 / 钉钉 / 企业微信线上机器人 Webhook 接收验收；跨天定时巡检自动触发；以及历史待验收的 Linux amd64 Docker 完整手工业务流程、Windows 本机桌面浏览器手工点击与未验收外部发布渠道。

## v0.4.0（2026-12-11，已发布）— 高频 GEO 运营工作台闭环：信源自定义规则、发稿回链漏斗与前后对照、官网×事实卡校验、技能分层微动作与受控定时巡检

已通过 [GitHub Release v0.4.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.4.0) 正式发布，对应构建源 `9115d395bd82a8c37a4681fc7824dbe1c67d78de`，统一 `SHA256SUMS` 摘要为 `a849c014c223151ca2d009f27e8488e2b03a21e7ca36dfe999a1a150584e3950`；`v0.3.1`、`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **交付质量、依赖安全与高频资料入库升级（PR #64 `4aba679`、PR #65 `4ace346`、PR #66 `9fc3c1e`）**：完成 `v0.3.1` 后 P0/P1 交付质量修复与 UI/UX 细化，同步升级 Composer 锁文件修复 Carbon 安全通告；知识库新增 `PPTX` / `XLSX` / `CSV` 客户资料直接解析入库；固定问集上限扩展至 100 题并支持 CSV/XLSX 导入导出（含公式注入防护）；新增基于项目知识库材料抽取待审品牌事实卡草稿（仅草稿，须人工审批与补全证据后才生效）。
- **多平台第三方信源分布图、中国全行业信源规则与项目自定义规则底座（GEO-02B · PR #67 `d3e739b`、PR #69 `9363d3c`）**：建立 8 类第三方信源分布图与「自营 / 第三方 / 竞品」分层，深化中国全行业默认信源词库；新增项目级自定义域名归类覆盖（`ProjectSourceRuleService` 与 `/api/v1/visibility/source-rules`）及「未归类高频域名 Top 8」一键收编，底层规则结构保持多国家、多行业开放可扩展，并同步冻结至客户周期战报。
- **官号/垂媒发稿回链追踪、四态漏斗、批量公开链接录入与发稿前后同问集对照（GEO-08B · PR #67 `d3e739b`、PR #70 `e75befa`、PR #71 `2a9a548`）**：支持发稿公开链接与 AI 检索参考 / 正文引用归因、批量快捷粘贴公开 URL 登记与平台自动识别、四态收录漏斗（`正文已引用` / `检索已参考` / `已发布待收录` / `抓取受限待复核`，严格排除草稿）；新增基于公开链接登记时间的同一固定问集版本「发稿前最近一期 vs 发稿后最新一期」引用对照（缺少任一侧基线时诚实标 `comparable=false`，附非因果相关性声明）。
- **客户周期复盘战报 C 位升级、多引擎共识/分歧与独立走势（GEO-06 / GEO-01 · PR #68 `2529d1b`）**：不可变客户周期战报冻结导出第三方信源地图、发稿回链归因与品牌事实防漂移摘要；多引擎并排对比新增单引擎提及率、共识/分歧（`partial_engine_divergence`）筛选及同问集独立走势（`composite_score` 恒为 `null`，严禁跨引擎加权总分）。
- **官网 GEO 体检项目级权重开关与官网×品牌事实卡一致性核查（GEO-04 × GEO-05 · PR #70 `e75befa`、PR #71 `2a9a548`）**：项目主页新增官网体检适用度权重开关（`core` 核心必做 / `reference` 按需参考）；官网只读体检在抓取页面正文与 `JSON-LD` 时，以零额外模型费用自动对照本项目生效品牌事实卡（`ProjectBrandFactCard::isActiveGroundTruth()`），检出禁用误述、数值漂移或过期事实并同步写入 Markdown 导出 3.4 节。
- **技能运营分层与三大高频运营微动作零静默扣费预填（GEO-10 · PR #72 `2f672aa`）**：在技能注册表与工作台将技能清晰分为「高频运营动作（周/日级）」与「战略诊断大报告（月/季级）」（支持 `GET /api/v1/skills?tier=`）；新增只读预填接口 `GET /api/v1/projects/{projectId}/micro-actions/candidates`，一键生成「分歧题补位草稿」「零费用事实冲突勘误包（FAQ + 官网勘误段 + `FAQPage` JSON-LD）」与「平台信源适配改写」表单预填，严格保持 `auto_execute=false`、零静默扣费与人工确认闸门。
- **预算受控的定时周期巡检与仅异动告警（GEO-09 · PR #73 `9f845b1`）**：新增 `project_monitoring_schedules` 与 `project_monitoring_alerts` 表、`geo:monitoring-tick` 调度命令及项目主页巡检面板（默认关闭）；支持周/双周定时策略，多引擎采样入队前双重锁定项目单次硬上限与工作区当日硬上限（超限 0 入队），检测到未解决未知监测尝试（`reconciliation_required`）达到阈值立即自动熔断暂停（绝不自动重发）；零模型费复核公开链接漂移；仅在出现同口径提及率显著波动、分歧题、品牌事实冲突或外链异常时生成站内告警，可选飞书/钉钉/企业微信/通用 HTTPS Webhook（加密存储脱敏回显，严格经 `SafeOutboundHttpClient::withEnforcement()` 发送）。

**本轮与正式发行 CI 已跑：** PR #64–#74 合并前均逐一通过 GitHub Actions 6/6 检查（双架构 SQLite 2,033 项与 PostgreSQL 553 项 PHPUnit + 全量 `npm run test:js`、双架构 Linux 11 技能便携渲染验收、原生 Windows x64 便携构建与冷装恢复验收及 `PR Body Check`）、隐私/C1–C3 扫描与 `composer audit --locked`（0 已知漏洞）。正式 [发行流 #48805360892](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892) 共 12 项任务中 **11 项通过**：双架构完整测试与依赖审计、四平台原生组包与冷安装验收（含 `macos-arm64`）、双架构 GHCR 镜像、17 项正式资产上传，以及三项公开标准安装入口验收（[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010344)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010325)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010579)）；线上发布的 `SHA256SUMS`（14 项条目，1,511 字节，SHA-256 `a849c014c223151ca2d009f27e8488e2b03a21e7ca36dfe999a1a150584e3950`）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.3.1` 历史 17 项资产保留状态均已独立下载核对通过。

**未跑 / 待验收：** 发行流 #48805360892 的 `Verify Published Reader Installation on macOS (fresh)`（[#150112005845](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112005845)）因 GitHub `macos-15` 公共池排队 15 分钟未分配宿主机而超时取消（未执行步骤），保留为待补跑；真实中国多行业客户项目在桌面浏览器中的端到端手工走查；真实付费外部模型与多引擎联网 API 在线调用；真实飞书 / 钉钉 / 企业微信线上机器人 Webhook 接收验收；真实公网客户官网与外链抓取验收；以及历史待验收的 Linux amd64 Docker 完整手工业务流程、Windows 本机桌面浏览器与未验收外部发布渠道。

## v0.3.1（2026-12-10，已发布）— 多引擎自动适配默认模型、百炼主力模型升级、文章抽屉配图缩略图、Markdown 渲染与统一导出前缀

已通过 [GitHub Release v0.3.1](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.3.1) 正式发布，对应构建源 `b9ad225fb121a440156802146433a3c98744e662`，统一 `SHA256SUMS` 摘要为 `ae0c2462c060cabf72c285cb1546430d9b36848bcfdd2da7fb3eeac6f87281c5`；`v0.3.0`、`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **Magpie 筛选排序与全槽位默认配置体验优化（PR #60 · `b0ac895`、`b2b60ba`）**：过滤 Magpie 对话目录中的视频、语音、重排与向量等非对话项并对 `auto` 与旗舰模型做确定性推荐排序；本机连接 Magpie 后按零推理调用自动启用文本、识图、生图及已发现的 1024 维向量模型（保留已有第三方直连与已停用槽位）；为全厂商与 5 类槽位补充官方默认模型预填（含更新火山方舟默认模型为 `doubao-seed-2-0-lite-260428`），已保存密钥框采用安全掩码并在未改动/未填 Key 时禁用提交与测试按钮。
- **多引擎监测默认模型自动适配、阿里云百炼主力模型升级与上游错误脱敏透出（PR #61 · `e6e8e43`）**：新增/编辑官方联网监测连接时 `model` 与 `base_url` 改为可选，支持「仅选厂商 + 填 API Key」直接保存并自动适配默认模型与官方 HTTPS 地址（保留分供应商主机白名单、非法模型格式 422 校验及改地址强制新 Key 边界）；对齐千问官方文档将 `dashscope` 默认模型升级至 `qwen3.7-plus`（文本/识图/联网监测）、`qwen-image-3.0-pro`（生图）与 `qwen3.7-text-embedding`（1024 维向量，同步纳入 `ModelSources` 白名单并保留 `text-embedding-v4/v3` 兼容）；修复 `DashScopeResponsesVisibilityAdapter` 与 `OpenAiResponsesVisibilityAdapter` 吞掉上游 `error.code/message` 与 `incomplete_details.reason=max_output_tokens` 的问题，经 `OperationalTextRedactor` 脱敏透出。
- **代理 Fake-IP 拦截提示与上游 4xx 错误翻译（PR #60 · `b230a9a`）**：保持 `app/Services/Outbound/` 对 `198.18.0.0/15` 等保留网段的严格拦截不变，检测到本机代理 TUN 解析为 `198.18.x.x` Fake-IP 时附带可操作中文排障提示；在 `ModelEndpointClient` 中将上游 4xx 错误码翻译为脱敏中文提示。
- **阅读抽屉 AI 配图缩略图、Markdown 渲染与核查/路由修复（PR #60 · `2bfdcd4`、`8ea551b`；PR #61 · `b12bb69`、`45314e9`、`1693521`）**：文章正文升级为安全 GFM 表格渲染并清洗多引擎并排对比摘要中的原始 Markdown 标记；文章阅读抽屉经共享 `GEO.renderDrawerImageGrid` / `hydratePrivateImageElements` 渲染私有鉴权 AI 配图缩略图并支持点击查看原图；价格类事实卡核查前剥离日历日期与标题序号消除误报，离线战报 `<meta>` CSP 移除 `frame-ancestors` 消除控制台警告；补齐 `manual-publications/{id}` 数字路由约束；修复便携版排名文章无可选 PDF 引擎时的优雅降级与结构化表格转换。
- **全模块导出文件名统一 `yanji-geo-` 前缀（PR #61 · `c71b2f2`）**：新增 `App\Services\Reports\ExportFilename`，将文章导出、周期战报、站点体检、可见性批次、事实卡、技能产出包及前端独立下载回退文件名统一为 `yanji-geo-` 前缀（保留 `llms.txt` 协议文件名不变）。

**本轮与正式发行 CI 已跑：** 上述全部 PR（#60–#62）合并前均通过 GitHub Actions 双架构 `Tests`（PR #61 见 [Run #48335646098](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48335646098)，Linux amd64/arm64 SQLite + PostgreSQL 全量 PHPUnit 与完整 `npm run test:js`）、3/3 `Portable Runtime Verification`（[Run #48335646367](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48335646367)，含双架构 Linux 11 技能验证与 Windows x64 原生冷装/恢复验收）及 `PR Body Check`；正式 [发行流 #48345938547](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408854)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408728)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408720)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408767)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.3.0` 历史资产保留状态已独立下载核对通过；macOS Apple Silicon 本机隔离预览已配合本机 Magpie、火山方舟豆包与阿里云百炼 `qwen3.7-plus` 实测通过：AI 实景配图（`qwen-image-3.0-pro`）私有鉴权访问与阅读抽屉缩略图渲染、仅填百炼 Key 自动适配保存、豆包 vs 百炼 3 题（6/6）真实联网并排对比及摘要 Markdown 清洗、两轮同口径豆包趋势复测与含上期基线的第 2 期离线 HTML 战报零 CSP 报错。

**未跑 / 待验收：** Windows / Linux 实机桌面手工点击流程与特定智能体产品现场交付；OpenAI Responses 真实付费联网调用；全模块 `yanji-geo-` 导出按钮在真实浏览器中的逐一点击下载复验；以及历史待验收的 Linux amd64 Docker 完整手工业务流程与未验收外部发布渠道。

## v0.3.0（2026-12-08，已发布）— 品牌事实卡与幻觉核查、趋势纠偏与发布后漂移复核、Magpie 多模态协议升级、AI 文生图与工作台体验优化

已通过 [GitHub Release v0.3.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.3.0) 正式发布，对应构建源 `c0a2b721db4e441ece8105fc729f472cc7dacadf`，统一 `SHA256SUMS` 摘要为 `c0162aa16586ee1407bc815a039b9de2db41157d05e8af40d0b30ceffb3b9d1e`；`v0.2.0`、`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **品牌事实卡与确定性幻觉核查（GEO-05 · PR #55）**：新增项目级品牌事实卡（主语/谓语/值/数值单位/别名/常见误述、自报与第三方证据分层、有效期与人工审批、公开脱敏导出）及零额外模型费的确定性规则幻觉核查（官网域名、数字单位、资质与禁用误述；严格区分未覆盖、待核实与疑似错误，人工最终确认），与 R5 向量重建和 R6 工作区清空联动。
- **趋势纠偏与内容翻新闭环（GEO-03 · `3cea0ff`）**：基于同口径两期监测差异、单期零覆盖缺口及 GEO-05 幻觉冲突，建立结构化内容纠偏任务单（`project_remediation_briefs`）、文章版本/`yao-geo-content-refiner` 预填关联（零自动扣费、绝不自动发布）与不可变复测对照快照（`project_remediation_retests`，口径变更强制分段并附非因果免责声明）。
- **发布后可抓取与事实漂移复核（GEO-08 · PR #56）**：对已确认公开的发布链接（排除草稿、排队/失败与仅含 `draft_url` 记录）经 `SafeOutboundHttpClient`（≤2MB、≤3 跳、路由限流）执行只读抓取，核查 HTTP 状态、`noindex`、`canonical`、正文指纹变化与生效品牌事实卡确定性漂移；401/403/429 及登录墙/验证码诚实标为 `unverifiable_blocked` 绝不误判内容消失，快照表 `project_publication_checks` 严格不可变并支持一键转入 GEO-03 待审翻新简报。
- **Magpie 多模态协议完整适配与多槽位统一绑定（PR #57）**：
  - 新增双库迁移将 `model_connection_profiles` 与 `model_slot_bindings` 的 `slot` 扩展至 `text` / `vision` / `embedding` / `image`（保留既有数据、唯一索引与复合外键）；
  - `LocalMagpieAuthorization` 与 `MagpieRequestScope` 安全读取 `~/.config/magpie/settings.json` 自定义端口（拒绝符号链接、限制 64KB、异常回退 `3425`），支持 `/v1/models?kind=image`、`?kind=embedding`、`/v1/images/generations`、`/v1/embeddings` 与同源资源访问；
  - `MagpieGateway` 过滤非对话目录项，为 `auto` / `<provider>/auto` 路由组从同供应商多模态子模型推断识图能力，提供缓存目录即时回显与 `postImage()` 客户端明确拒绝（400/403/404/422）单次回退（5xx/超时未知结果绝不重发）；
  - 新增 `POST /api/v1/ai-keys/magpie/apply-all` 一键同时启用文本、识图与生图（默认保留已有第三方直连），第三方直连支持同供应商同 Base URL 安全复用文本 Key，并支持 Magpie 1024 维向量模型。
- **解除模型能力人为上限与参数兼容（PR #57）**：对 `auto` / `*/auto` 路由自动省略不支持的 `temperature` 等可选采样参数；移除发往 Magpie、连接测试与标题生成的人为 `max_tokens` 低额截断，放宽直连与联网监测默认上限至 `32768` 与响应体读取上限至 `16MB`；遇 HTTP 400 明确拒绝的可选参数自动剥除并重试一次（5xx/超时未知结果绝不重发）。
- **AI 文生图配图闭环与私有鉴权预览（PR #57）**：新增 `ImageGenerationService`、`POST /api/v1/materials/images/generate` 与 `GET /api/v1/materials/images/{image}/file`（跨租户 404、`Cache-Control: private`、`nosniff`），默认请求 `b64_json` 并支持 `data:` URI 与 240s 超时，删除素材同步清理本地私有文件；新增迁移将 `image_libraries.storage` 扩展至 `varchar(255)` 兼容 PostgreSQL 严格长度校验；前端以带 `Authorization` 头的 `fetch` + `Blob URL` 渲染生成预览、图片库缩略图与原图下载。
- **桌面无闪屏入场与工作台核心体验修复（PR #57）**：便携本机模式首次进入在 `#connectingState` 原地交换 `/api/v1/auth/local-start` 会话，消除 `/ -> /login -> /local-start -> /` 闪屏；阶段抽屉直接展示本阶段已完成报告与直达按钮；报告页内置防 XSS Markdown 表格/标题/列表渲染器并在无目录时撑满阅读区避免宽表截断与右侧留白；`GeoResearch` 质量校验改为检核研究结构覆盖而非强制外部 URL；区分正常执行中进度与异常待核验提示，精简技能表单与新建项目引导。
- **安全与工程治理（`63c1b9e`、PR #54、`cf35b9e`、`aa93c08`、`d4c257f`）**：升级 `laravel/framework` 至 `v13.45.0` 修复 CVE-2026-142611；新增 Issue / PR 模板与 `PR Body Check` 守门（R3）；完成 `app/Services` 活跃引用核对（R4）与 R9/R10 路线图同步；统一仓库引用至 `Mellowing-Potato/yanji-geo-saas`。

**本轮与正式发行 CI 已跑：** 上述全部 PR（#54–#58）与 `3cea0ff` 合并前均通过 GitHub Actions 双架构 `Tests`（Linux amd64/arm64 SQLite 1,981 项 / 16,501 断言、PostgreSQL 536 项 / 5,443 断言及完整 `npm run test:js`）与 3/3 `Portable Runtime Verification`；正式 [发行流 #48020478894](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469159)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469219)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469278)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469236)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.2.0` 历史资产保留状态已独立下载核对通过；macOS Apple Silicon 本机隔离预览（`127.0.0.1:8001`）配合本机 Magpie 已现场实测免登闪屏消除、`apply-all` 一键启用、真实意图挖掘推理（10,470 tokens）及 `b64_json` 文生图 1.21 MB PNG 入库。

**未跑 / 待验收：** 最后三次 UI 微调的桌面浏览器二次目视复验；实机 Windows / Linux 桌面图形界面手工流程与特定智能体产品现场交付；真实付费第三方（非 Magpie）文生图/向量/多引擎联网搜索 API 调用与公网客户文章实抓验收；以及历史待验收的 Linux amd64 Docker 完整手工业务流程与未验收外部发布渠道。

## v0.2.0（2026-11-30，已发布）— 多引擎 AI 可见性监测、同口径 SOV/信源挖掘、客户周期战报、官网技术体检与知识库代际重建

已通过 [GitHub Release v0.2.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.2.0) 正式发布，对应构建源 `bf0fa771ceb5eccfe365765e84570995848862e1`，统一 `SHA256SUMS` 摘要为 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`；`v0.1.3`、`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **多引擎 AI 可见性监测一期（BYOK，GEO-01 · PR #49）**：抽象官方联网搜索适配器契约，在保留并兼容既有火山方舟/豆包（`volces`）槽位的基础上，新增**阿里云百炼/通义（`dashscope`）**与 **OpenAI（`openai`）** 官方 Responses `web_search` 适配器；新增多监测连接表与脱敏管理界面，支持多引擎勾选、事务锁每日调用硬上限（含 `reconciliation_required` 未知尝试）、连接变更/停用后排队任务 0 外发终止、独立 `GET /responses/{id}` 未知回执恢复及同问题并排对比视图（明确标注“供应商联网 API 采样，无跨引擎综合评分”）。全部适配器经 `SafeOutboundHttpClient` 与分供应商 HTTPS 主机白名单强隔离并纳入 `OutboundEntryPointGuardTest` 守护。
- **固定问集、意图分层与可比采样（GEO-07 · PR #42）**：新增不可变问集版本与研究/对比/购买、品牌词/非品牌词分层管理，按 `(question_set_version_id, config_version)` 严格切分同口径分母概览，单列失败、待核对与缺失率，支持发起前预算确认与 CSV/JSON 分母导出（含防公式注入转义）。
- **竞品声量（SOV）与高频信源挖掘（GEO-02 · PR #45）**：基于本项目已入库回答与来源做零额外模型费的确定性统计；支持人工确认品牌/竞品别名与官方独立域名，严格区分「检索参考（`retrieval_sources`）」与「可对齐正文引用（`answer_citations`）」，零样本标“无样本”不伪装 `0%` 市占率，附可回溯原文证据与机会清单。
- **一键客户周期战报（GEO-06 · PR #48）**：在项目工作台新增不可变周期战报快照（模型层 `updating()` 禁止原地篡改），确定性聚合当期同口径监测指标、已完成技能、官网体检与真实已公开链接（草稿单列绝不冒充已发布），支持同口径跨期对比守卫与私有鉴权单文件 HTML（严格 CSP `script-src 'none'` 与全量转义）/ 防公式注入 CSV / JSON 导出（0 次额外模型调用）。
- **轻量客户官网 GEO 技术体检（GEO-04 · PR #46）**：基于 `SafeOutboundHttpClient` 与只读抓取能力，提供单 URL 及同源 `robots.txt` / `sitemap` 确定性诊断，按 RFC 9309 最长路径区分搜索检索爬虫与模型训练爬虫规则、核验 `noindex`/canonical 与 JSON-LD 页面可见事实一致性，支持导出修复代码片段、Markdown/JSON 诊断及可选实验交付 `llms.txt` 草案（不建站、不自动改客户官网、零模型费）。
- **知识库代际影子重建与一键清空（R5 · PR #43 / R6 · PR #40）**：更换 1024 维向量模型时可保留全部已有材料并启动后台代际影子重建（支持 SQLite JSON 与 PostgreSQL `pgvector`），切换完成前继续使用原模型与原代际检索、未知结果暂停不重发、全部就绪后原子切换；新增带 `knowledge_purge_epoch` 屏障与 HMAC 二次确认的工作区级知识材料一键清空（仅清空当前工作区材料，保留项目、文章、模型 Key 与用量记录）。
- **科普解释长文质量契约与早止损（R7 · PR #41）**：统一 4 段结构化生成契约与早期质量止损，补充真实本地 Python 渲染器端到端回归，未放宽既有长度/研究依据门禁，失败产物仍保留供复核。
- **安全边界修复、退场清理与构建稳定性（PR #35–#39、#47、#50）**：修复跨工作区运营接口、机器令牌缓存、监测配置快照、上传幂等与项目来源统计等缺陷；移除历史 CMS/主题包/公开线索表单/旧 `/workbench` 外壳并同步 `NOTICE` 与 `licenses/ported-files.json`；锁定 Dockerfile `lxml==6.1.3` 修复 Alpine Python 3.14 源码回退构建失败；锚定 `KnowledgePaginationContractTest` 时钟基准消除跨整秒分页抖动（R11）。

**本轮与正式发行 CI 已跑：** 上述全部 PR（#35–#51）合并前均通过 GitHub Actions 双架构 `Tests`（Linux amd64/arm64 SQLite + PostgreSQL 全量 PHPUnit 与 `npm run test:js`）及 3/3 `Portable Runtime Verification`；正式 [发行流 #46419550958](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610481)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610432)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610451)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610514)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh`、`install-local.ps1` 及 `v0.1.3` 历史资产保留状态已独立下载核对通过；本收尾 PR 另行运行全部 `scripts/checks` Python 守门单测、便携素材单测、`npm run test:js`、隐私及 C1–C3 扫描、`composer audit --locked`、`npm audit --package-lock-only` 与 `git diff --check`。

**未跑 / 待验收：** 真实桌面浏览器手工点击、焦点流转与窄屏视觉走查；特定智能体产品现场交付；火山方舟 / 阿里云百炼 / OpenAI 真实付费联网搜索 API、真实外部向量模型重建与付费 LLM 长文在线调用；客户真实公网官网在线抓取验收；以及历史待验收的 Linux amd64 Docker 完整手工业务流程与未验收第三方发布渠道。

## v0.1.3（2026-11-27，已发布）— 跨平台同入口无感升级、智能体后台保活与工作台视觉/引导升级

已通过 [GitHub Release v0.1.3](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.1.3) 正式发布，对应构建源 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，统一 `SHA256SUMS` 摘要为 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`；`v0.1.2`、`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **根治跨版本重跑安装命令报“覆盖拒绝”问题（macOS / Windows / Linux 全平台）**：普通用户或智能体在已有旧版实例的电脑上运行标准一行安装命令、仓库根 `install.cmd` / `install.ps1` / `install.sh` 或本地 `install-local.sh` / `install-local.ps1` 时，自动检测已初始化的合法言及实例并转入 `Upgrade::run()` 完整安全升级流程（停写自动备份 `.yanji-recovery-*/instance.zip`、切换新版本、执行数据库迁移并校验就绪、异常自动回滚至原版本与原数据），不再报错要求手工拼接 `yanji upgrade --manifest ...`；同版本重跑在线命令亦跳过重复下载大包直接启动。非言及目录、损坏缺库实例及显式冲突参数继续严格拒绝。
- **根治 macOS / Linux 与 Windows 智能体命令退出后后台服务被回收或挂起问题**：
  - **macOS / Linux**：`Supervisor::start()` 改为标准双 `fork` + `setsid` + `SIGHUP` 忽略，使后台托管器立即脱离调用方进程树归属系统初始化进程（macOS `launchd` / Linux `init`），并在 `exec` 前关闭全部继承自智能体宿主的非标准管道文件描述符（`FD >= 3`），防止智能体工具等待管道 EOF 卡死超时或关闭终端时连带终止服务（保留内部 `services.lock` 共享租约继承）。
  - **Windows**：`Platform::spawnDetachedWindows()` 升级为三级脱离策略（优先 `CreateProcessW` `CREATE_BREAKAWAY_FROM_JOB`，若智能体沙箱 Job Object 禁止 breakaway 则通过 WMI `Win32_Process.Create` 在宿主 `KILL_ON_JOB_CLOSE` 作业对象外以当前用户身份拉起无窗口后台托管器，受限环境回退标准 `CreateProcessW`），解决智能体单步命令结束后后台服务变回 `stopped` 的问题。
- **补充极简智能体路由指引**：在 `AGENTS.md` 顶部与 `README.md` 明确区分“协助用户安装/更新”与“二次开发”，用户仅发送仓库链接与“帮我安装”时，智能体可直接走免 Docker 标准入口完成首次安装或跨版本升级。
- **全站素白与深松视觉收敛、首次上手 3 步引导与模型分段配置**：全站设计令牌统一收口为素白底面 + 单一中性墨阶 + 深松绿主色，同步更新品牌 SVG 与顶栏 `GEO` 标识；优化 `/local-start` 本机启动恢复页 3 步流程预览与命令一键复制；重构 `#aikeys` 模型配置页，突出必填文本模型的供应商直连 / 本机 Magpie 分段切换（保留双侧未保存草稿）并将 1024 维向量、视觉与豆包监测归入可折叠摘要卡；新增首次建项目 3 步引导、Day-1 首个技能启动卡、32 寸宽屏居中布局与报告阅读页字阶抽屉排版。
- **URL 导入可读短链直达源站与分析概览改版**：知识库 URL 导入列表展示可读域名与首末路径摘要，点击安全直达原始网页；分析概览升级为 Tremor 风格 KPI 指标卡、双序列 AreaChart（区分主趋势与虚线基线）、Donut + CategoryBar 占比条与 BarList 排行。
- **Symfony 安全更新**：升级 `symfony/http-foundation`、`symfony/http-kernel`、`symfony/mailer` 与 `symfony/routing` 至 `v8.1.12` 并同步第三方许可声明，`composer audit --locked` 零已知漏洞。

**本轮与正式发行 CI 已跑：** 新增 `PortableCrossVersionUpgradeTest` 与便携单元测试、136 项 `scripts/checks` Python 检查、全量前端 `npm run test:js`、`composer audit --locked`、`npm audit --package-lock-only`、隐私及 C1–C3 检查、`git diff --check`。正式 [发行流 #45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833) 的 12 项任务全部通过：双架构完整测试与依赖审计（SQLite 与 PostgreSQL/Redis 隔离套件）、四平台原生组包和冷安装验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075059)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074992)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075043)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074933)）；线上发布的 `SHA256SUMS` 摘要（14 项条目）与纯 7-bit ASCII `get-yanji.ps1`（5753 字节）、`get-yanji.sh`（1317 字节）及 `v0.1.2` 历史清单保留状态已另行下载核对通过。

**未跑 / 待验收：** 真实 Windows / macOS 桌面环境与特定智能体产品现场复测、四平台完整 GUI 人工点击验收、Linux amd64 Docker 完整手工业务流程、网页连接后的 Magpie 模型激活与真实推理、真实外部账号发布仍待实测。

## v0.1.2（2026-11-26，已发布）— 本机 `127.0.0.1` 零门槛直进与 Windows / 智能体开箱即用修复

已通过 [GitHub Release v0.1.2](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.1.2) 正式发布，对应构建源 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，统一 `SHA256SUMS` 摘要为 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`；`v0.1.1` 与 `v0.1.0` 的历史标签与资产保持不变。

- **本机单人模式直接打开本地地址即进工作台**：便携单人实例（仅监听 `127.0.0.1`）不再要求必须持有未消费的一次性启动票据才能进入；直接在本机任意浏览器访问 `http://127.0.0.1:<端口>`，或遇到旧启动票据被后续 `open` 顶替/消费时，前端与后端均自动建立或复用唯一本机工作区会话。完整保留仅回环监听、`Origin` / `Host` / `Sec-Fetch-Site` 同源防跨站校验、拒绝外部反代转发、Cookie+Token 绑定及 Docker/账号模式登录。
- **本机代理误转发明确排障指引**：当本机代理软件或浏览器插件转发 `127.0.0.1` 并注入 `Forwarded` / `X-Forwarded-*` / `X-Real-Ip` 头时，服务端继续严格拒绝（403）并返回 `proxy_detected` 错误码，页面直接提示将 `127.0.0.1` 设为直连/绕过本地地址，不再误报“授权链接已过期或已使用”。
- **修复中文 Windows PowerShell 5.1（GBK）引导解析与代理下载**：`make-release-bootstrap.py` 生成的 `get-yanji.ps1` 改为纯 7-bit ASCII 源码配合 `\uXXXX` 运行时解码，彻底消除无 BOM 脚本在中文 GBK（CP936）及 `irm | iex` 单字节编码下的引号吞噬解析报错；`get-yanji.ps1`、`scripts/install-local.ps1` 与新增根脚本均优先调用系统内置 `System32\curl.exe`（强制 `=https`）并在 `.NET` 回退路径自动接入 `HTTPS_PROXY` 环境变量及系统代理。
- **加固 Windows 快捷方式注册与新增仓库根目录一键入口**：`DesktopEntry` 在无交互桌面外壳（`Shell.Application` 不可用）时自动回退至进程内 `IPersistFile::Load` 核验快捷方式，并在 OneDrive 桌面等不支持 NTFS 硬链接的目录回退至不覆盖已有文件的 `[IO.File]::Move`。仓库根目录新增 `install.ps1`、`install.cmd` 与 `install.sh`（读取 `portable/release-pin.json` 固定摘要，已安装同版本时免重复下载直接启动并打开工作台），方便克隆仓库的普通用户与通用智能体开箱执行。

**本轮与正式发行 CI 已跑：** 本地全量 PHPUnit 共运行 1833 项（1832 项通过、1 项因平台条件跳过，共 13777 项断言，并将新增回归置于旧代码上确认失败）、全量前端 `npm run test:js` 与 `npm run build`、135 项 `scripts/checks` Python 检查（含新增 GBK/CP1252 引号回退对照、纯 ASCII 断言、`curl.exe` HTTPS 参数与根安装器复用/防篡改测试）、隐私及 C1–C3 检查、`git diff --check`。正式 [发行流 #45768018488](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488) 的 12 项任务全部通过：双架构完整测试与依赖审计、四平台原生组包和验收、双架构 GHCR 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468654)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468642)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468597)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468596)）；线上发布的 `SHA256SUMS` 摘要与纯 7-bit ASCII `get-yanji.ps1`（5753 字节）另行下载核对通过。

**未跑 / 待验收：** 真实 Windows 中文桌面环境（含代理与智能体代理安装）手工点击复核、四平台完整 GUI 人工验收、Linux amd64 Docker 完整手工业务流程、网页连接后的 Magpie 模型激活与真实推理、真实外部账号发布仍待实测。

## v0.1.1 通用智能体安装与本机打开（同版本修复重发，已发布）

版本号保持 `0.1.1`，已通过仓库标准安装入口同版本修复重发，正式资产与标签对应构建源 `6f797567dd18833412f1a6e0ff4c139129106949`。本轮清单 SHA-256 为 `85a34baa058f0957c74915962c40db4f72d2fd28fd76d14a072e7d4e5294ddda`；下方 2026-11-25 历史修复的 `6896e919` / `51e9…` 记录仅用于历史对照，不是当前安装摘要。普通使用者和智能体共用标准在线入口，也可先下载同一正式发行的安装文件再本地安装。

- 本机单人实例生成绑定当前实例的固定双击入口，Windows 提供桌面和开始菜单快捷方式，macOS 提供双击文件，Linux 提供应用入口；继续由原本机启动器启动服务并完成访问授权，不在快捷方式保存凭据。
- 增加只读 `onboarding` 交付状态和显式 `entry` 修复命令，供任意具备本机执行能力的智能体使用。严格区分初始化、服务健康、入口状态与待人类浏览器确认，不将裸地址、HTTP 200 或启动器退出成功视为使用验收完成。
- 本机授权页区分未授权、失效链接与连接异常，提供只复用当前 Cookie 的重新检查；保留一次性授权不重试、固定跳转和迟到响应保护，普通指引使用本机入口，命令仅留在高级排障。
- 随包提供单一通用智能体安装协议，按执行和观察能力交付，保留服务器账号模式，不按智能体品牌开例外或搬运私有启动授权。

**实现阶段已跑：** 本地默认完整 JS 测试与前端构建通过；入口、只读交付及既有相关 PHP 测试共 110 项全部通过，829 项断言、0 跳过（启用 `--fail-on-skipped`）。本机原生入口用例实际执行临时假启动器，验证成功与故意失败，不启动用户服务或浏览器；Windows 原生检查复现了复杂目标路径被拒绝及长参数写入被截为 1023 字符，现改为固定系统程序和受校验的本机脚本，使快捷方式参数保持较短，并通过原生 Unicode Shell 接口创建和保存入口；参数与脚本都完整、严格比对，长度按 UTF-16 代码单元计算。旧实现的对应回归失败；新实现已通过下述 Windows 原生 CI。33 项相关授权/安装/租户路由 Feature 测试（1551 断言）、49 项脚本/源码检查、旧 CLI 与缺少启动器检查的回归对照通过；页面旧代码及移除迟到响应守卫的对照失败，锁定修复行为。过期票据测试固定时钟，保留精确 120 秒断言；受控跨秒对照中旧测试失败、新测试通过。

**原生 CI 已跑：** Windows [原生验收流 #45665229256](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45665229256/job/139385482871) 的构建、完整冷安装与恢复、源码及打包后入口夹具均通过。两轮入口夹具各实际执行 2 项入口文件用例与 4 项桌面/开始菜单快捷方式用例，覆盖中文父目录与文件名、首次/重复注册、描述检查、成功与故意失败、中文/英文错误提示、完整参数与私有脚本的当前实例绑定；不调用用户服务或浏览器。完整冷安装另行验证只读 schema 1 交付状态、不含凭据、恢复后入口绑定新实例，并继续要求浏览器确认。

**正式发行与公开入口已跑：** 本轮 [发行流 #45737825566](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566) 的 12 项任务全部通过，覆盖双架构测试/审计、四平台原生组包验收、双架构镜像、正式资产发布，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649102537)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649099554)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649101890)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649100868)）。构建源为 `6f797567dd18833412f1a6e0ff4c139129106949`。公开入口使用默认目录和 8000 端口，核对本次构建、只读交付状态、免账号 Cookie、工作区受保护 API，以及拒绝匿名和无 Cookie 绑定的令牌；不扩大为真实 GUI、特定智能体产品或模型推理验收。 正式 17 项资产、14 项清单条目、5 个小资产的实际下载字节、固定引导脚本 URL/摘要及双架构镜像另行核对；`v0.1.0` 资产按本轮发布前后对照保持不变。

**验收复跑记录：** 本轮首场 Mac 中断接续任务只输出 `unexpected_acceptance_failure`，未保留具体失败阶段，不能确认其原因；保持正式资产和原有断言重跑后，四场公开标准命令均通过。另以受控时钟回归复现了自动浏览器消费授权与只读快照的竞争，验收脚本增加只读稳定等待及脱敏阶段代码。[第一次独立复验](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45742865421) 的 Windows 接续场景在首次授权读取阶段失败，仅记录文件不可读取，未确认具体原因。验收读取随后增加与 PHP 同构的原生共享锁及固定错误分型；[补强后的独立复验](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45744612636) 对同一批正式资产再跑 Mac/Windows 全新与接续四场，均已通过，全部原有只读、Cookie/API 与拒绝断言保留。131 项脚本回归通过，旧读取逻辑在新增独占写锁对照中失败；这些验收改动未重新打包正式资产，也不作为真实 GUI 结论。

**未跑 / 待验收：** 真实 Windows/macOS 图形桌面双击、特定智能体产品的实际系统浏览器交付、无快捷方式与失败恢复的人类使用体验、Linux 图形桌面、真实模型/Magpie 推理和真实外部内容发布仍未跑。自动化安装与会话/API 验收不替代这些项目；历史结果不作为本轮 GUI 结果。

## v0.1.1 安装修复重发（2026-11-25）

版本号保持 `v0.1.1`，已重建并替换正式安装文件、统一清单及对应引导脚本，下载地址不变。新清单 SHA-256 为 `51e92778fce0c1c2caae9cdf72c650b055623e8c57f1897dddc34ded18b8230a`，标签与发行文件对应构建源 `6896e919`；首次发行的旧摘要不再适用于重发文件。

- 修复 Unix 安装器下载提示中的 Unicode Shell 变量边界，使用 `${name}` 明确变量名，避免 macOS 系统 Shell 在 UTF-8 locale 下于包下载前退出。
- 旧安装若仅留下空密钥配置与空数据库、没有初始化或工作区绑定，重新执行普通安装命令即可接续本机免登录初始化；已有密钥、数据、绑定或显式账号模式不自动切换。
- 补充脚本直调与真实生成的 bootstrap 假 HTTPS 回归，覆盖旧本地包验收漏掉的远程下载分支；保留清单、安装脚本、归档与包内文件的完整校验。
- 正式资产上传后，在独立的全新 macOS 构建机器上验证公开的一行安装入口，分别覆盖全新安装与旧版空配置中断后的重试，并检查服务就绪和工作区会话/API 访问。两种场景均已通过实际公开下载、默认目录与端口安装、服务就绪及免登录工作区 Cookie/API 验收；未使用额外安装参数。

**本轮已跑：** 49 项脚本/源码检查、44 项恢复单元测试（253 断言）与 22 项原运行时测试（104 断言）通过；旧代码在 7 个恢复正例中要求交互，收紧前的判断在 9 个数据库边界用例中失败。Unix 下载旧版/修复版对照与损坏材料拒绝检查通过。正式重发 [发行流 #45594562303](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303) 的 10 个任务全部成功：两架构分别通过 1784 项完整 PHP 测试（13304 断言）及 353 项 PostgreSQL/Redis 相关测试（2524 断言）、JS 与依赖审计、四平台组包和原生验收、双架构镜像、17 项资产上传，以及两项 Mac 公开标准命令验收（全新安装与旧版中断重试）。公开 17 项资产摘要、5 个小文件实际下载字节及双架构镜像索引另行核对通过。

**未跑 / 待验收：** 四平台完整 GUI 人工点击、Windows 桌面浏览器、Linux amd64 Docker 完整手工业务流程及网页 Magpie 激活和真实推理；两项公开入口自动化不替代这些验收。

## v0.1.1 首次发行记录（2026-11-25）— 本机免登录与网页连接 Magpie

**补充安装边界：** v0.1.1 的八项发布任务与本地包验收通过是历史事实，但未覆盖生成引导脚本经 HTTPS 下载平台包的读者入口；不能据此称该入口已验收。

`v0.1.1` 已通过 [GitHub Release v0.1.1](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.1.1) 首次发布；首次发行的旧清单摘要为 `543a9e4227b9a0ecb7534ec50568e15e7f066e6dfa9f2e3a73131118431f23a3`，不能用于本次修复后的文件。首次发行 CI 证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735)）。`v0.1.0` 的历史资产和摘要保持不变。

- 全新便携实例默认无需填写邮箱、设置密码或手动登录，由本机启动器授权打开工作台，新增 `yanji open`；保留仅本机回环访问、正常会话鉴权和独立工作区。已有账号实例和显式账号模式继续使用原登录方式，不覆盖账号与数据。
- 本机单人模式提供网页「连接本机 Magpie」入口，检测服务身份与版本、准备当前用途的连接并读取模型目录，无需手填工作区 ID 或执行授权命令。已有不同连接和未保存内容保留，选模型、保存和切换来源仍由使用者明确操作，不自动发出推理请求。
- 安装入口补充下载、校验、初始化及等待服务就绪的进度提示；传统账号模式补充输入说明与格式错误后的重填提示。Docker 上手步骤明确先克隆并进入仓库目录。
- 本机设置页不再展示登录邮箱、账号密码、注销流程或内部权限代码；Docker 自部署继续保留，由使用者自行管理，不提供收费或中心化服务。
- 修复便携包更新后仍显示旧界面的问题：公共 JS/CSS 的缓存版本改用文件内容摘要，避免归档时间归一化或同大小文件替换时继续命中旧缓存。
- 本机浏览器启动通过当前系统用户私有的启动文件交接短时授权，系统浏览器打开命令只接收本地文件地址，授权票据不进入进程参数或安装日志；新增自动化用 `--no-browser`（PowerShell 安装器为 `-NoBrowser`），仅跳过打开浏览器。

**自动化范围：** 本机全量 PHP 共运行 1740 项，1739 项通过、1 项因平台条件跳过，共 13032 项断言；默认 `npm run test:js` 通过。正式发行 CI 与四平台本轮验收结果为另一项证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735)）。本机自动化不代替原生浏览器或真实模型验收。

**维护者候选验收：** Apple Silicon Mac 上的候选包安装、更新、免登录打开工作台，以及网页检测本机 Magpie 服务并读取模型目录，已由维护者反馈确认。当前来源截图仍为第三方直连；本轮未据此确认 Magpie 模型激活、真实账号可用性或实际推理通过。

**未跑 / 待验收：** 四平台正式发行包的完整 GUI 人工验收尚未完成，Windows 本机桌面浏览器和 Linux amd64 Docker 完整手工业务流程仍待验收；新增网页 Magpie 连接后的模型激活与真实推理未跑。其他真实外部账号发布边界见 [README](README.md#已验证与待验证)。

## v0.1.0（2026-11-24）— 首个正式自部署与免 Docker 便携版

已通过 [GitHub Release v0.1.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.1.0)（发布流 [#45369285542](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45369285542)）发布四平台免 Docker 便携包、对应源码/重链接材料、统一 `SHA256SUMS` 与双架构 Docker 镜像（`linux/amd64` + `linux/arm64`）；版本号记录在 [VERSION](VERSION)。

- 新增免 Docker 四平台便携运行时（`macos-arm64`、`windows-x86_64`、`linux-x86_64`、`linux-aarch64`），内置自建无 AGPL FrankenPHP 1.13.6 + PHP 8.5.13 + Python 3.12.16 + 开源字体，提供固定摘要的一键引导脚本 `get-yanji.sh` / `get-yanji.ps1` 与 `yanji` / `yanji.cmd` 托管命令。
- 本地邮箱和密码登录、初始化管理员、独立工作区与会话管理。
- 工作区分别配置文本、视觉、1024 维向量和豆包监测模型（支持第三方直连与可选本机 Magpie）；Key 加密保存。
- 直接接入模型供应商，记录调用次数、tokens、耗时与结果；未知结果不自动重发。
- Docker 包含网站、后台任务、定时任务和 PostgreSQL/pgvector；安装脚本支持重复执行。
- 浏览器草稿助手按实例地址生成；知乎纯文本草稿完成真实同步验收。
- 修复模型配置表单标签错位、保存一个配置影响其他未保存配置的问题；改善豆包连接测试提示。
- 保留项目、知识材料、技能报告、内容、渠道、分析、线索和主题包功能。
- 提供 Apache-2.0 许可、上游和依赖声明、四平台对应源码/重链接材料、贡献与安全说明、公共 CI 定义。
- 更新 Symfony、Vite、pip、Brotli（`v1.2.1`）、PDF 解析和渲染依赖以修复已知漏洞。WeasyPrint 70 与 pypdf 7.0.1 属于安全修复升级，已重新验证报告生成。

已验证范围和未完成事项见 [README](README.md#已验证与待验证)。未承诺所有外部平台账号或付费模型均通过真实验收；Linux amd64 Docker 完整手工业务流程及 Windows 本机桌面浏览器手工复核仍待补充。
