# 路线图

维护者确认过的待办，按顺序做。AI 编程助手每次只领最上面一个未完成的事项，一个事项一个 PR；做完在同一个 PR 里把它勾掉。未列在这里的功能不要自行添加。

未交付的事项不作可用承诺。

## 公开推广之前

- [ ] **R1 首个版本 v0.1.0**：补版本号和更新日志；核对 Linux amd64 的安装和主要流程，把 README 里 amd64 的验证状态改成实际结果。版本标签由维护者本人推送，助手不打标签。
  - 已发布 `v0.1.0`（含双架构 Docker 镜像与四平台免 Docker 便携包，原生 `linux-x86_64` 便携全链路已通过）；剩余 Linux amd64 Docker 的完整手工安装及主要业务流程实测，取得结果后更新验证状态并关闭本项。
- [x] **R2 上手说明**：README 增加三分钟上手流程、SEO/GEO 检索结构与界面截图位置说明；新增英文 README（`README.en.md`），内容与中文版一致，不新增承诺。
- [x] **R3 Issue 与 PR 模板**：缺陷、功能建议两个 Issue 模板和一个 PR 模板；PR 模板把“跑过的检查”和“没跑的检查”设为必填。
  - 已新增 `.github/ISSUE_TEMPLATE/{bug_report.yml,feature_request.yml,config.yml}`、`.github/PULL_REQUEST_TEMPLATE.md`、`scripts/checks/pr_body.py`、`.github/workflows/pr-body-check.yml` 及对应纯标准库回归测试 `scripts/checks/test_templates_and_pr_body.py`；本地模板/校验单测、YAML 语法与隐私/C1–C3 检查已通过，GitHub 网页端表单渲染与真实 PR 触发待推仓开 PR 后实测确认。
- [x] **R4 清理停用代码**：README 已说明没有充值和订购功能。核对 `app/Services` 下计费和旧账号对接相关目录是否仍被引用；确认无引用的删除，仍被引用的在 PR 里列出引用位置，不强行删除。
  - 已全量核对 `app/Services/Billing/`（13 个文件：BYOK 模型用量记录与未知调用结果防重发/恢复链）、`app/Services/Account/AccountDeletionService.php`（本地账号注销与 `geo:account-purge` 每日排程）及 `app/Services/Auth/LocalAccounts.php`（本地账号与会话/便携认证），15/15 均存在真实生产代码引用；旧商业计费与旧外部账号绑定已无业务实现残留（`c1`–`c3` 静态扫描 0 命中），全 `app/Services/` 目录 0 个零引用类文件。依本项要求不强行删除，完整引用位置已列于提交与 PR 说明中。

## 功能

- [x] **R5 更换向量模型时保留材料**：更换向量模型后可对已有材料重新向量化，不必先删除再导入。重新向量化期间和失败后，检索不能混用两个模型的向量。
  - 已随 PR #43（`7f43f55`）实现双库（SQLite JSON / PostgreSQL `pgvector`）代际影子表 `knowledge_chunk_embeddings`、令牌绑定确认、原子切换、`paused_unknown` 未知不重发及与 R6 清空纪元联动；双架构自动化测试与 JS 回归已通过，真实外部付费向量 API 与桌面浏览器手工走查待验收。
- [x] **R6 知识库一键清空**：在知识库页面清空当前工作区的全部已入库材料，需要二次确认，只影响当前工作区。
  - 已随 PR #40（`a057fc6`）实现工作区级知识材料清空协调器（`knowledge_purge_epoch` 屏障、HMAC 二次确认令牌与严格锁序），保留空知识库壳、项目、文章、模型 Key 与用量记录；双架构自动化测试与 JS 回归已通过，桌面浏览器手工走查待验收。
- [x] **R7 长文报告质量**：解释型长文未通过长度和研究依据检查的问题。先用测试固定当前失败的检查项，再改生成流程；失败结果仍然保留，不记为可交付。
  - 已随 PR #41（`22a67e3`）统一 4 段科普解释文质量契约、早期止损与真实本地 Python 渲染器端到端回归，未放宽既有长度/证据/门禁断言且失败产物仍完整保留；真实外部付费 LLM 在线生成待验收。
- [x] **R8 检查器豁免边界回归测试**：固定公开地址允许、同一行其他禁用内容仍拒绝、非豁免内容仍拒绝三例；载入 `d96302d^` 时公开地址例失败。linked worktree 的 `.git` 指针和未跟踪的框架生成物不当作源码，已跟踪文件及本地 `.env` 仍检查。
- [x] **R9 发布上传脚本回归测试**：针对 `17c33ea` 的上传步骤，用假 `gh` 在无远端配置的临时仓库验证显式仓库选择、已有版本上传、创建后上传、瞬断后重试和持续失败时最多 4 次后非零退出；至少无仓库上下文与瞬断两例在旧版脚本上失败。测试不得使用真实令牌、发送外部请求或创建真实发行。
  - 已随 `e055a09` 将发布上传步骤抽离为 `scripts/runtime/publish-portable-release.py` 并新增离线回归 `scripts/checks/test_portable_release_publish.py`（使用假 `gh` 与无远端临时仓库，覆盖显式 `--repo`、已有版本先备份后上传、新建后上传、首次瞬断重试及持续失败 4 次后报错退出，无真实令牌与网络请求）；本轮静态核对代码与断言，宿主机 Python 3.9.6 未重跑该 Python 3.11+ 单测，留待 CI Python 3.12 执行。

- [x] **R10 复制链接缺失浏览器接口时不得误报成功**：`e666261` 新增、`9042903` 保留的 URL 导入详情复制处理，在 `navigator.clipboard` 不存在时仍提示“已复制”。先用真实处理器固定接口缺失、`writeText` 拒绝及成功三种情况；缺失或拒绝时提供手动复制提示，只有确实完成复制才提示成功。接口缺失用例必须在当前旧实现上因误报成功而失败；不改动源站直达、详情查看及协议过滤边界。
  - 已随 `156ebaf`（PR #35）在 `public/geo-entry-url-import-detail.js` 校验 `typeof clipboard?.writeText === "function"` 并在 `tests/js/url-import-link-summary.test.mjs` 固定接口缺失、方法缺失/不可调用、`writeText` 拒绝、异步成功及成功后失败回退用例；本轮实跑 `node tests/js/url-import-link-summary.test.mjs` 6/6 通过，并在内存还原旧 `navigator.clipboard?.writeText` 确认缺失接口会误报“已复制”；真实桌面浏览器手工点击未跑。
- [x] **R11 固定分页测试的时间基准**：`tests/Feature/KnowledgePaginationContractTest.php:129` 的 `document()` 仍在循环中调用 `now()->subSeconds($index)`，存在与 `AiVisibilitySourceOverviewTest`（`9ca09ec` 修复前）相同的跨整秒时钟排序抖动隐患。在 `setUp()` 锚定固定 `CarbonImmutable` 时间基准，保留全部既有分页、跨项目与跨租户边界断言。
- [x] **R12 官网技术体检缺失下载接口时不得误报成功**：`public/geo-site-audit.js` 的导出参数顺序已随 PR #76（`13dc5b7`）修复，但第 871–877 行在具备 `fetch` 且 `GEO.downloadBlob`、`GEO.downloadText` 均缺失时仍会跳过实际下载并执行 `showStatus(..., "已导出 ...", "success")` 返回 `true`（2026-12-12 Node VM 复现确认返回 `true` 且显示 `已导出 yanji-geo-site-audit-701.md。`），且 `tests/js/site-audit-client.test.mjs` 尚未覆盖下载接口缺失与 `navigator.clipboard.writeText` 拒绝场景。补充原生 `URL.createObjectURL` 回退或显式失败提示，并用回归测试锁定上述边界（新测试在当前旧实现上必须失败）。
  - 已在 `public/geo-site-audit.js` 的 `downloadAuditExport()` 中补充原生 `URL.createObjectURL` + `<a>` 下载回退（`finally` 释放 ObjectURL）与前置/请求后双重下载接口缺失守卫（缺接口或抛错时显示 `danger` 失败提示并返回 `false`，绝不误报“已导出”）；在 `tests/js/site-audit-client.test.mjs` 新增 5 组回归边界（接口全缺失、请求中途消失、原生 `URL.createObjectURL` 回退、`GEO.downloadBlob` 抛错、`navigator.clipboard.writeText` 拒绝）；放回旧版 `public/geo-site-audit.js` 复测确认新用例因返回 `true` 误报成功而失败，新代码 9/9 及全量 `npm run test:js` 通过；真实桌面浏览器手工点击待验收。
- [x] **GEO-05 品牌事实卡与幻觉确定性核查（一期）**：新增项目级品牌事实卡（主语/谓语/值/数值单位/别名/常见误述、自报与第三方证据分层、有效期与人工审批、公开脱敏导出）、零额外模型费用的确定性规则幻觉核查（官网域名、数字单位、资质与禁用误述；未提及=未覆盖、证据不足=待核实、疑似错误由人工最终确认）、与 R5 向量重建/R6 工作区清空联动，以及项目主页独立工作区面板与回归测试；本轮已通过前端 JS 回归与隐私/C1–C3 静态检查，合并最新 `main` 后由双架构 CI 重跑全套双库自动化（SQLite + PostgreSQL），真实桌面浏览器手工走查与真实外部监测样本现场复核待验收。
- [x] **GEO-03 趋势纠偏与内容翻新闭环**：基于同口径两期监测差异（同 `question_set_version_id` + `config_version`）、单期零覆盖缺口及 GEO-05 幻觉冲突（`Schema::hasTable` 探测联动），建立结构化内容纠偏任务单（`project_remediation_briefs`）、文章版本/`yao-geo-content-refiner` 预填关联（零自动扣费、绝不自动发布）与不可变复测对照快照（`project_remediation_retests`，口径变更强制分段并附带非因果免责声明）。前端补齐项目主页 `#projectRemediationSection` 与独立模块 `public/geo-remediation.js`（工作区与请求序号防迟到覆盖、`safeHttpUrl` 防护）；已随 `3cea0ff` 通过双架构 CI（#47591681891，含双库 `ContentRemediationLoopTest` 与全套 JS/Python 检查），真实桌面浏览器手工点击与付费模型复测未跑。
- [x] **GEO-08 发布后可抓取与事实漂移复核**：对本项目已确认公开的发布链接（排除草稿、排队/失败及仅含 `draft_url` 记录）经 `SafeOutboundHttpClient`（≤2MB、≤3 跳、路由限流）执行只读抓取，核查 HTTP 状态、`noindex`、`canonical`、正文指纹变化与 GEO-05 生效品牌事实卡确定性漂移（零额外模型调用）；401/403/429 与登录墙/验证码诚实标为 `unverifiable_blocked` 绝不误判内容消失，快照表 `project_publication_checks` 严格不可变，并支持一键转入 GEO-03 待审翻新简报（不自动改写文章发布状态）。本轮已通过前端 JS 回归与隐私/C1–C3 静态检查，双库 PHPUnit（`PublicationDriftCheckTest`）待推送 PR 后由双架构 CI 执行，真实桌面浏览器手工点击与公网客户文章实抓未跑。
- [x] **GEO-02B 多平台第三方信源分布图与中国全行业自定义信源规则底座**：已随 PR #67（`d3e739b`）与 PR #69（`9363d3c`）落地 8 类第三方信源分布图、深化中国全行业默认信源词库、项目级自定义域名归类规则覆盖（`ProjectSourceRuleService`）与未归类高频域名一键收编，并同步冻结至客户周期战报；双架构 CI（SQLite + PostgreSQL + JS + 四平台便携验证）已全绿通过，真实桌面浏览器手工点击未跑。
- [x] **GEO-08B 发稿回链四态漏斗、批量公开链接录入与发稿前后同问集对照 & GEO-04 权重开关与官网×事实卡一致性核查**：已随 PR #70（`e75befa`）与 PR #71（`2a9a548`）落地发稿回链四态漏斗、批量公开 URL 快捷登记、同一固定问集「发稿前 vs 发稿后」引用对照（附非因果免责声明）、项目级 `site_audit_priority`（`core` / `reference`）权重开关，以及官网只读体检×生效品牌事实卡零模型费一致性核查；双架构 CI 已全绿通过，真实桌面浏览器与公网实抓未跑。
- [x] **GEO-10 技能运营分层与三大高频运营微动作零静默扣费预填**：已随 PR #72（`2f672aa`）将技能清晰分为「高频运营动作（周/日级）」与「战略诊断大报告（月/季级）」，并上线只读预填接口与三大高频微动作（分歧题补位草稿、零费用确定性事实冲突勘误包、平台信源适配改写），严格保持 `auto_execute=false` 与零静默扣费；双架构 CI 已全绿通过，真实桌面浏览器手工走查与付费模型执行未跑。
- [x] **GEO-09 预算受控的定时周期巡检与异动告警**：已随 PR #73（`9f845b1`）新增周/双周项目定时巡检策略与站内告警表、`geo:monitoring-tick` 调度命令、项目与工作区双层预算硬上限冻结、未决未知尝试自动熔断暂停（绝不自动重发）、零模型费外链漂移复核及经 `SafeOutboundHttpClient` 投递的可选飞书/钉钉/企微/通用 HTTPS Webhook；双架构 CI 已全绿通过，真实桌面浏览器与真实外部 Webhook 接收未跑。

## v0.5.0 国内发布渠道（维护者 2026-12-13 确认，按顺序开发）

按国产 AI 搜索（豆包 / 元宝 / DeepSeek / 通义 / Kimi / 文心）常引用的开放信源排序。浏览器助手始终只保存草稿，公开发布由使用者完成；任何渠道适配在真实账号逐个实测前不写成可用。

- [x] **PUB-01 发布底座**：分三步提交（自动化测试与 `v0.5.0` 本机稀土掘金一键复制/扩展链路已通过；其余目标平台粘贴与完整跨平台实机加载待验收）。
  - [x] **PUB-01a 平台注册表与公开链接校验**：在 `PublicationPlatform` 与 `ManualPublicationAccount::PLATFORMS` 增加今日头条、百家号、搜狐号、网易号、CSDN、稀土掘金、腾讯云开发者社区；为每个新平台固定公开文章链接格式，拒绝编辑器、后台、主页和带会话参数的地址；用固定测试锁定前后端与语言包三处平台清单一致。仅支持人工发布记录与回链登记，不代表自动发布。
    - 已随 PR #82（`0a496fd`）合入 `main` 并通过双架构 `Tests`（`#49044099746`）；稀土掘金公开链接格式已完成真机公开发布核验，其余 6 个新增平台真实账号公开链接格式实测待验收。
  - [x] **PUB-01b 按平台一键复制**：发布单按目标平台生成可直接粘贴的格式（公众号内联样式 HTML、头条/百家号/搜狐号/网易号通用富文本、CSDN/掘金/腾讯云社区原生 Markdown），剪贴板接口缺失或被拒时提示手动复制，不误报成功。
    - 已随 PR #83（`373457e`）合入 `main` 并通过双架构 `Tests`（[#49210853574](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853574)）与 `Portable Runtime Verification`（[#49210853558](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853558)），PR #86（`e182ee6`）补充裸 URL 与中文标点间距保护及草稿态可见入口；已在 macOS Chrome 实测稀土掘金原生 Markdown 一键复制与剪贴板故障注入，其余平台真实编辑器粘贴实测待验收。
  - [x] **PUB-01c 浏览器助手适配器框架**：把知乎、微博两个现有脚本收敛为共用实例绑定、版本校验与草稿回执的适配器结构，补齐带图草稿的图片处理边界；不新增平台、不改变“只保存草稿”的约束。
    - 已随 PR #83（`373457e`）合入 `main` 并通过双架构 CI（[#49210853574](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853574) / [#49210853558](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49210853558)），已在 macOS Chrome 开发者模式加载解包扩展实测 `PROBE` 握手、版本校验与草稿流转；知乎/微博真实账号带图草稿实测待验收。
- [ ] **PUB-02 第一批图文渠道草稿助手**：今日头条、微信公众号（浏览器草稿，与现有官方接口并存）、搜狐号、网易号、百家号；每个平台需真实账号验收后才勾选。
  - 已随 PR #84（`28f7074`）合入 `main` 并通过 6/6 CI（`Tests` [#49241643239](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49241643239) / `Portable Runtime Verification` [#49241643283](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49241643283)）；后端 `GraphicBrowserDraftService` / `browser-draft` API、前端 `public/geo-browser-drafts.js`（微信公众号与现有官方接口并存）及扩展 5 平台适配器均已合入且标注实验适配；以下 5 个渠道真实账号现场验收均尚未执行，保持未勾选：
    - [ ] 今日头条真实账号草稿实测
    - [ ] 微信公众号浏览器草稿真实账号实测（与官方接口并存验证）
    - [ ] 搜狐号真实账号草稿实测
    - [ ] 网易号真实账号草稿实测
    - [ ] 百家号真实账号草稿实测
- [ ] **PUB-03 第二批垂直渠道**：CSDN、稀土掘金、腾讯云开发者社区（Markdown 草稿）、知乎回答草稿、小红书图文笔记草稿预填。
  - 已随 PR #85（`cc09638`）合入 `main` 并通过 6/6 CI（`Tests` [#49468069993](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49468069993) / `Portable Runtime Verification` [#49468069761](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49468069761)）；稀土掘金真机草稿写入已跑通且针对 CodeMirror 预览归一化补丁 `60d4612` 待二次全新草稿自动绿灯复验，其余 4 个渠道真实账号现场验收均尚未执行，全部 5 项保持未勾选：
    - [ ] CSDN Markdown 草稿真实账号实测
    - [ ] 稀土掘金 Markdown 草稿真实账号实测
    - [ ] 腾讯云开发者社区 Markdown 草稿真实账号实测
    - [ ] 知乎回答草稿真实账号实测
    - [ ] 小红书图文笔记草稿预填真实账号实测
- [ ] **PUB-04 发布后回传公开链接**：使用者在平台完成公开发布后，由浏览器助手在用户确认后回填真实公开链接到发布单，衔接 GEO-08 漂移复核与 GEO-08B 回链漏斗；未拿到真实公开链接不登记为已发布。
  - 已随 PR #85（`cc09638`）与 PR #86（`a1b3359`）合入 `main` 并通过 6/6 CI；后端 `POST /api/v1/manual-publications/{id}/backfill-public-url`（强制 `user_confirmed=true` 与 `PublicationPlatform::acceptsPublishedUrl` 严格校验）、前端 `public/geo-public-url-backfill.js` 及 `0.7.0` 扩展只读公开页检测器（权限保持仅 `storage`）已在 macOS Chrome 完成稀土掘金真实公开发布页公开链接回传与 GEO-08B/GEO-08 联动验收；其余平台真实公开发布页回传验收尚未执行，保持未勾选。

## TASK-002 便携部署（本地开发顺序）

维护者授权以下分项按列出顺序开发；保留 Docker 部署、开发流程和现有功能。完成代码及自动化不等于各平台已经实测，也不替代 R1 的 Linux amd64 安装验收。

- [x] **P4 SQLite**：实例独立配置；1024 维检索覆盖全部合格切片并拒绝坏向量；并发记账可恢复锁冲突，模型调用未知结果不得自动重发。
- [x] **P5 渲染与材料入库**：Python/技能/字体路径配置化，随包内置 Python 3.12.16 与开源字体；11 个实际渲染入口在 macOS arm64、原生 Windows x64 与双架构 Linux 通过（无宿主机 Python）；缺可选 PDF 引擎或 Poppler 明确降级与提示。
- [x] **P2/P3 安装与托管**：跨平台本地安装入口（`install-local.sh` / `install-local.ps1` 与固定摘要引导脚本）；macOS/Linux/Windows Web、独立 PHP CLI 队列和调度器托管；一致快照备份恢复、改密、升级；在 macOS arm64 实机与原生 Windows x64 CI 通过独立冷实例隔离、404 护栏、超时接替、热停排水及分钟心跳。
- [x] **P6 模型接入**：保留双模型及第三方直连；本机 Magpie 探测默认拒绝、显式授权且按实际工作区合并配置；macOS arm64 便携版真实浏览器已核对 `#aikeys` 双入口。
- [ ] **P1/P7 发布验收**：已完成无 Mercure/Vulcain Web 运行时自建（macOS arm64、Linux aarch64/x86_64、Windows x64，Brotli 升至 1.2.1）、14 项 C 依赖 CVE 核对、随包 Python/字体审计及发布工作流（`.github/workflows/release.yml`）全绿发行 `v0.1.0`（四平台原生冷安装验收含 `linux-x86_64` 均已通过）；Intel Mac (`macos-x64`) 不纳入首批范围；剩余 Windows 本机桌面浏览器手工复核。

## 等待维护者实测

- [ ] **v0.5.0 国内开放信源发布链路、浏览器草稿助手 `0.7.0`、用户确认公开链接回传与全流程自测体验升级（目标版本准备中，尚未打标发布）**：汇合 PR #83（`373457e`，`PUB-01b` 按平台一键复制与 `PUB-01c` 统一适配器框架）、PR #84（`28f7074`，`PUB-02` 第一批 5 家图文渠道草稿实验适配）、PR #85（`cc09638`，`PUB-03` 第二批 5 家垂直渠道实验适配、`PUB-04` 用户确认公开链接回传与 8 项端到端真机自测修复）及 PR #86（`a704aa5`，9 项全流程自测交互改进，覆盖代理 Fake-IP 中文排障指引、发布单一键开始发布/单人快速定稿/草稿复制、质量门禁零扣费重试与转存草稿、素材页生图入口强化、GEO-08 本地时区/中文化与裸 URL 标点间距修复）。上述 4 个 PR 均已通过 6/6 双架构 CI 与原生 Windows 便携验收，macOS Chrome 隔离实例已完成稀土掘金全流程发布回链与 9 项交互改动的逐项真机实测；`portable/release-pin.json` 与下载入口仍保持在 `v0.4.3`，待正式打标并完成 12 项发行流后切换。**尚未执行：** `v0.5.0` 正式打标发行流（含 `macos-arm64` 与四项公开入口）、稀土掘金 `60d4612` 自动绿灯二次复验与非 TUN 代理下公网 GEO-08 实抓、`PUB-02`（5 渠道）与 `PUB-03` 其余 4 渠道真实账号验收，以及历史延续待验收项；不因自动化 CI 通过而勾选本项。

- [ ] **v0.4.3 便携版无壳层调度器 `yanji:scheduler`、控制端点超时与身份报错解耦及 AI 助手排障护栏（v0.4.3 已发布，剩余真实 Windows 个人机与延续实测见下）**：针对 Windows 真实升级过程中 `schedule:work` 经 `cmd.exe` 二次套壳被安全软件/沙箱拦截报 `Access is denied.` 导致启动心跳超时回滚，以及 `stop` 超时被误报为身份不匹配诱发 AI 助手误判 `run/control.json` 问题，已在 `ba07136` 新增 `App\Console\Commands\PortableSchedulerCommand`（启动即写入首次心跳、到期任务经 `bypass_shell => true` 直接拉起、保留 `YANJI_UPGRADE_HOLD` 与 `withoutOverlapping()`），拆分 `Supervisor::classifyControlReply()` 超时/断连/身份错误并补充脱敏启动日志摘录与 `Access is denied.` 放行提示，并在 `docs/INSTALL-AGENT.md` 固化 `control.json` 与 `.env` 字段红线。构建源 `703427c6df0fbcef9772c7e907e6d5ccd3910e85`，清单 SHA-256 `b441caa7eaf67c2996d091a0966d1c347e6d10ca0365c61a41b94ec7a0d844cc`；[发行流 #49220622262](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262) 全部 **12 项任务一次全绿通过**（无重跑，覆盖双架构测试/审计、四平台便携打包与冷装验收、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.4.3`。**尚未执行：** 真实带杀软/WorkBuddy 沙箱的 Windows 个人电脑跨版本升级现场复测，以及 `v0.4.2` 延续待验收项；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **v0.4.2 自托管品牌与 Logo 自定义、全链路石白深松阅读/交付统一、便携 CLI 升级与 R12 修复（v0.4.2 已发布，剩余桌面与真实平台实测见下）**：汇合 `442161f`（实例/工作区自定义 Logo 与品牌名，含新迁移、`BrandingService` 魔数/MIME 校验与租户隔离）、`176a91b`..`de80078`（阅读面字阶与正体中文 `em`、纯白出版物风格公众号/周期战报、10 份 `skill-overlays/` 报告渲染器统一深松 `#2D5F4C`、便携 CLI `yanji help / status / doctor` 升级及 `README`/`AGENTS.md` 收口）、PR #80（`laravel/pint` `v1.32.3` 修复 `GHSA-x3fj-vxgr-g763`）、PR #81（R12 官网体检下载缺失接口诚实失败修复与原生回退）及 PR #82（`PUB-01a` 国内 7 平台登记与公开链接校验底座）。构建源 `1a6aa2243bc7e8965a28228b9d5cf8b4211541b3`，清单 SHA-256 `eea3188972d8f54b8892feac611a5d76f28d0e16b4d0cb32634b4f350657979b`；[发行流 #49196857156](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156) 全部 **12 项任务通过**（其中 `Verify Published Reader Installation on macOS (fresh)` 首轮 `#151356119780` 因 `installed_services_status_failed` 失败，重跑后 `#151357885734` 通过；覆盖双架构测试/审计、四平台便携打包与冷装验收、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.4.2`。**尚未执行：** 便携版跨版本升级保留自定义 Logo 现场复验、新版阅读/导出/10 份技能报告的桌面浏览器与 PDF 阅读器目视抽检、7 个新增平台真实账号链接格式核对，以及既有待验收的 OpenAI 真实联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成剩余现场实测后关闭。

- [ ] **v0.4.1 端到端实机 QA 阻断修复补丁版（v0.4.1 已发布，剩余跨平台桌面、OpenAI 与 Webhook 实测见下）**：汇合 PR #76（`1ab6ef5`）修复的 `v0.4.0` 桌面实机端到端 QA 9 项缺陷（事实卡文档下拉框刷新、`apiWithSessionRetry` 纯对象 JSON 序列化、复选框样式、事实卡导出 `GEO.authHeaders`、官网体检 4 项下载参数顺序、GEO-08/08B `window.GEO` 命名空间绑定、PHP 8.5 `parse_url()` 中文路径/全角标点周期战报 500、Markdown 加粗链接主机名清洗及解释型文章纯 Markdown 兜底核心回答校验）。构建源 `833a7aec15bc523e2da42f8953b941109d1e74d1`，清单 SHA-256 `e361f7ad7a3bad640cc347450de7455bf32f6013ec3e46611d4e8713b6032e94`；[发行流 #48941491854](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854) 全部 **12 项任务通过**（含双架构测试/审计、四平台便携打包与冷装验收、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.4.1`；macOS Apple Silicon 本机独立桌面浏览器（`1440×900`）已完成 9 步端到端 GEO 闭环实测与 9 处修复前后复验。**尚未执行：** OpenAI 真实付费联网调用、真实飞书/钉钉/企业微信 Webhook 投递、跨天定时自动巡检，以及既有待验收的 Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验；不因正式发布、自动化 CI 或 macOS 单机实测通过而勾选本项，待维护者完成剩余现场实测后关闭。

- [ ] **v0.4.0 高频 GEO 运营工作台闭环（v0.4.0 已发布，剩余桌面、真实 API 与 Mac 全新公开入口补跑见下）**：汇合 PR #64–#66（P0/P1 质量与安全修复、PPTX/XLSX/CSV 入库、100 题问集导入导出、品牌事实卡 AI 草稿抽取）、PR #67–#69（第三方信源分布图、中国全行业词库与项目自定义信源规则、客户周期战报 C 位块与多引擎共识/分歧/独立走势）、PR #70–#71（发稿回链四态漏斗/批量录入与发稿前后同问集对照、官网体检权重开关与官网×事实卡一致性核查）、PR #72（技能运营分层与三大高频微动作零静默扣费预填）及 PR #73（预算受控定时周期巡检、未知结果熔断与仅异动站内/安全 Webhook 告警）。构建源 `9115d395bd82a8c37a4681fc7824dbe1c67d78de`，清单 SHA-256 `a849c014c223151ca2d009f27e8488e2b03a21e7ca36dfe999a1a150584e3950`；[发行流 #48805360892](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892) 中 **11/12 项任务通过**（含双架构测试/审计、四平台便携打包与冷装验收、双架构镜像、17 项正式资产及 Mac 中断接续 + Windows 全新/中断三项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.4.0`。**尚未执行：** `Verify Published Reader Installation on macOS (fresh)`（[#150112005845](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112005845)）因 GitHub `macos-15` 公共池排队 15 分钟超时取消待补跑；2–3 个真实中国行业客户项目的桌面浏览器全链路手工走查、真实付费外部多引擎/大模型调用、真实飞书/钉钉/企业微信 Webhook 投递、真实公网客户官网/外链抓取，以及既有待验收的 Linux amd64 Docker 手工流程与 Windows 本机桌面浏览器核验；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **v0.3.1 多引擎自动适配、百炼主力模型升级、抽屉配图缩略图、Markdown 渲染与统一导出前缀（v0.3.1 已发布，剩余桌面与真实 API 实测见下）**：汇合 PR #60（Magpie 推荐排序与全槽位默认预填、代理 Fake-IP 排障提示与上游 4xx 翻译、便携版排名文章 PDF 降级与结构化表格转换、文章/监测 Markdown 渲染、价格核查日期误报消除、路由校验与离线战报零 CSP 警告）及 PR #61（多引擎监测仅填 Key 自动适配默认模型、百炼升级至 `qwen3.7-plus` / `qwen-image-3.0-pro` / `qwen3.7-text-embedding`、Responses 上游错误脱敏透出、并排对比摘要 Markdown 清洗、文章阅读抽屉私有 AI 配图缩略图及全模块导出统一 `yanji-geo-` 前缀）。构建源 `b9ad225fb121a440156802146433a3c98744e662`，清单 SHA-256 `ae0c2462c060cabf72c285cb1546430d9b36848bcfdd2da7fb3eeac6f87281c5`；[发行流 #48345938547](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547) 的 12 项任务全部通过（含双架构测试/审计、四平台便携打包、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.3.1`；macOS Apple Silicon 本机隔离预览已实测本机 Magpie `qwen-image-3.0-pro` 生图与抽屉缩略图、火山方舟豆包 + 阿里云百炼 `qwen3.7-plus` 3 题（6/6）真实联网并排对比、两轮豆包同口径复测与含上期基线的第 2 期离线 HTML 战报。但 Windows/Linux 实机桌面手工点击、特定智能体产品现场交付、OpenAI 真实付费联网调用与全模块导出按钮手工复验均**尚未执行**；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **v0.3.0 品牌事实卡、趋势纠偏、发布漂移复核、Magpie 多模态协议升级与 AI 文生图闭环（v0.3.0 已发布，剩余桌面与第三方付费 API 实测见下）**：汇合 GEO-05 品牌事实卡与幻觉确定性核查（PR #55）、GEO-03 趋势纠偏与内容翻新闭环（`3cea0ff`）、GEO-08 发布后可抓取与事实漂移复核（PR #56）、PR #57（便携桌面无闪烁入场、Magpie 自定义端口与四槽位多模态协议适配、解除人为输出上限、AI 文生图配图与私有鉴权预览、阶段抽屉结果列表、Markdown 表格阅读区及表单引导优化）、R3 Issue/PR 模板守门（PR #54）及 Laravel `v13.45.0` 安全更新（CVE-2026-142611）。构建源 `c0a2b721db4e441ece8105fc729f472cc7dacadf`，清单 SHA-256 `c0162aa16586ee1407bc815a039b9de2db41157d05e8af40d0b30ceffb3b9d1e`；[发行流 #48020478894](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894) 的 12 项任务全部通过（含双架构测试/审计、四平台便携打包、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.3.0`；macOS Apple Silicon 本机隔离预览已配合本机 Magpie 实测免登闪屏消除、`apply-all` 一键启用、真实意图挖掘推理与 `b64_json` 文生图入库。但最后三次 UI 微调的桌面二次目视复验、Windows/Linux 实机桌面手工点击、特定智能体产品现场交付、真实付费第三方（非 Magpie）文生图/向量/多引擎 API 调用与公网客户文章实抓验收均**尚未执行**；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **v0.2.0 核心 GEO 交付能力与安全加固（v0.2.0 已发布，剩余桌面与真实 API 实测见下）**：汇合安全与隔离缺陷修复（PR #35）、历史 CMS/主题包/线索表单/旧 `/workbench` 退场与 Apache-2.0 基线冻结声明（PR #36–#39）、R6 知识库一键清空（PR #40）、R7 科普长文质量契约与早止损（PR #41）、GEO-07 固定问集/意图分层/可比采样与分母导出（PR #42）、R5 更换向量模型代际影子重建与原子切换（PR #43）、GEO-02 竞品声量 SOV 与双列信源挖掘（PR #45）、GEO-04 轻量客户官网 GEO 只读技术体检（PR #46）、Dockerfile `lxml==6.1.3` 锁定（PR #47）、GEO-06 不可变客户周期战报 HTML/CSV/JSON 导出（PR #48）、GEO-01 多引擎 BYOK 联网监测（豆包 + 阿里云百炼 + OpenAI Responses `web_search`，PR #49）及 R11 知识库分页测试时钟基准修复（PR #50）。构建源 `bf0fa771ceb5eccfe365765e84570995848862e1`，清单 SHA-256 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`；[发行流 #46419550958](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958) 的 12 项任务全部通过（含双架构测试/审计、四平台便携打包、双架构镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.2.0`。但真实桌面浏览器手工点击与窄屏走查、特定智能体产品现场交付、真实付费多引擎/向量/LLM API 在线调用、真实客户站点在线抓取验收均**尚未执行**；不因正式发布或自动化 CI 通过而勾选本项，待维护者完成现场实测后关闭。

- [ ] **macOS / Windows / Linux 跨版本同入口无感升级与智能体后台保活（v0.1.3 已发布，剩余桌面实测见下）**：针对用户从旧版重跑安装入口报“实例已有其他程序版本”及智能体工具退出后后台服务被宿主回收/管道阻塞问题，已在全平台便携安装器与 `yanji.php` 实现合法已有实例自动备份+迁移升级与失败回滚、同版本在线重跑免重下大包秒开、macOS/Linux 双 `fork` 抗 `SIGHUP` + 关闭继承管道 FD、Windows `CREATE_BREAKAWAY_FROM_JOB` + WMI `Win32_Process` 三级脱离宿主 Job Object，并在 `AGENTS.md` / `README` 补充用户仅发仓库链接时的极简智能体安装指引。构建源 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，清单 SHA-256 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`；[发行流 #45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833) 的 12 项任务全部通过（含 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.1.3`。不因正式发布或自动化 CI 通过而勾选本项，待真实 macOS / Windows 桌面与智能体环境复测确认后关闭。

- [ ] **Windows 与通用智能体开箱即用修复（v0.1.2 已发布，剩余桌面实测见下）**：针对真实 Windows 用户经智能体安装反馈的中文 PowerShell 5.1（GBK）无 BOM 解析失败、本地代理 `.NET` 下载卡住、沙箱快捷方式创建失败及一次性启动票据被顶替/失效无法进入工作台问题，已将便携本机单人模式升级为 `127.0.0.1` 同源直连免票据进入（保留仅回环监听、`Origin`/`Host`/`Sec-Fetch-Site` 防跨站、外部反代拒绝与 `proxy_detected` 指引、Cookie+Token 鉴权及账号模式），将 `get-yanji.ps1` 改为纯 7-bit ASCII + `System32\curl.exe` 优先下载，加固 OneDrive/无桌面外壳快捷方式回退，并在仓库根目录新增 `install.ps1` / `install.cmd` / `install.sh` 一键入口。构建源 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，清单 SHA-256 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`；[发行流 #45768018488](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488) 的 12 项任务全部通过（含 macOS/Windows 各两项公开标准安装入口验收），`portable/release-pin.json` 与文档摘要已切换至 `v0.1.2`。不因正式发布或自动化 CI 通过而勾选本项，待真实 Windows 桌面及智能体环境复测确认后关闭。

- [ ] **通用智能体安装与本机打开入口（v0.1.1 已同版本重发，剩余实测见下）**：普通使用者和智能体共用仓库标准在线入口或先下载正式文件后本地安装。本轮构建源 `6f797567dd18833412f1a6e0ff4c139129106949`；[发行流 #45737825566](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566) 的 12 项任务全部成功，包括 macOS/Windows 各 fresh 与 interrupted 两项公开标准命令验收，核对默认路径/端口、本次构建、只读交付状态与受保护会话/API。保留初始化/服务/入口/浏览器确认的区分、既有账号、私有授权和工作区隔离。真实 Windows/macOS 双击、特定智能体产品的系统浏览器交付、不同浏览器/内置预览、无 GUI、多实例和升级恢复的人工使用体验仍未跑；不因正式发布或原生 CI 通过而勾选本项，不以智能体品牌列已支持名单。

- **2026-11-25 v0.1.1 安装修复重发（历史）**：10 项发行任务全部成功，覆盖双架构测试/审计、四平台便携构建、Docker 镜像发布、资产发布和两场 Mac 公开入口验收（[该次修复重发流 #45594562303](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303)）。旧版安装在账号提示前中断、尚未生成实例密钥且默认数据库为空时，安装器会检查原配置与初始化/绑定状态，符合条件后接续本机免账号初始化；已有账号和数据保留。 该次 Mac 标准公开入口分别验收：fresh 全新安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153283994)）；interrupted 中断安装：通过；使用公开标准 `curl ... | sh`、默认目录和 8000 端口，服务就绪，已核对免账号 Cookie、工作区受保护 API 及拒绝匿名/无绑定令牌（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153284005)）。入口证据仅含默认目录和端口、标准命令、工作台 Cookie 与受保护 API；不扩大为完整 GUI 或 Magpie 真实推理验收。 v0.1.1 首次发行的八项任务成功和本地包验收属于历史记录，没有覆盖当时读者经生成引导脚本走 HTTPS 下载的入口，不能当作该入口成功证据。

- [ ] **本机便携单人模式与网页连接 Magpie（v0.1.1 已发布，剩余实测见下）**：新建便携实例无需填写邮箱、设置密码或手动登录，由本机启动器授权打开工作台；保留仅本机访问、正常会话鉴权和独立工作区，已有账号实例保持原登录。Docker 自部署继续保留，由使用者自行管理，不提供收费或中心化服务。
  - 维护者已在 Apple Silicon Mac 候选包上确认安装、更新、免登录工作台，以及网页检测本机 Magpie 服务和读取模型目录。设置页已移除内部权限代码。
  - 当前来源截图仍为第三方直连；本轮 Magpie 模型激活与真实推理未跑，不能把服务身份和模型目录作为账号及推理验收通过证据。
  - `v0.1.1` 首次发行历史 CI 证据：8 个任务全部通过：双架构完整测试与审计、四平台组包和原生验收、双架构镜像及 17 项发行资产上传（[发行流 #45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735)）。Linux amd64 Docker 完整手工流程、Windows 桌面浏览器仍待验收；R1 与 P1/P7 保持未勾选。服务与目录检查不替代模型激活和真实推理验收。
- [ ] **全站配色收敛（素白与深松）、首次上手引导与分析/导入可读性优化（v0.1.3 已发布，待本机桌面实测验收）**：独立收口为素白底面 + 单一中性墨阶 + 深松绿主色，同步更新品牌 SVG 与顶栏 `GEO` 标识；优化本机启动页 3 步流程预览、模型配置页分段直连/Magpie 与可选能力折叠、首次建项目 3 步指引、Day-1 首个技能启动卡、大屏居中适配、报告阅读页字阶与折叠区排版，并补充 URL 导入可读短链直达源站与 Tremor 风格分析概览。已随 `v0.1.3`（[#45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833)）正式打包发布；自动化检查与静态预览浏览器核对不替代真实桌面使用体验验收。

以下事项需要真实账号验收，助手不主动领取：微博文章草稿（含图片转存）、WordPress 与 HTTP 接收端的真实远端发布、微信公众号草稿、视觉模型识别扫描件。
