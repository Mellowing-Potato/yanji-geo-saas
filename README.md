<div align="center">
  <img src="public/brand/yanji/v1/yanji-horizontal.svg" alt="言及 Yanji" width="210" />
  <h1>言及 Yanji GEO-SaaS</h1>
  <p><b>开源自部署的 GEO（生成式引擎优化）项目管理与内容交付工作台</b></p>
  <p>简体中文 · <a href="README.en.md">English</a> · <a href="https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4">v0.6.4</a> · <a href="LICENSE">Apache-2.0</a> · <a href="PORTABLE.md">免 Docker 便携版</a> · <a href="INSTALL.md">Docker 部署</a> · <a href="#常见问题-faq">FAQ</a></p>
</div>

<br/>

**言及（Yanji GEO-SaaS）** 是一款可自部署的开源 **GEO（Generative Engine Optimization，生成式引擎优化 / AI 搜索优化）项目管理与内容交付工作台**，面向 GEO 代运营个人、小团队与品牌市场人员。支持 **macOS Apple Silicon / Windows x64 / Linux 免 Docker 一键运行** 与 **Docker 自部署**，自带模型 Key（BYOK）、无订阅抽成，在独立隔离工作区中串联客户资料、1024 维向量知识库、11 项 GEO 技能报告与内容生成、AI 文生图配图、轻量官网技术体检、品牌事实卡与幻觉核查、中文平台草稿助手、多引擎 AI 搜索可见性监测、趋势纠偏与客户周期战报。

> **最新版本 `v0.6.4`（2026-12-26 已正式发布）**：汇合 PR #105（GEO 新手上手指南、项目首页 6 项进阶工具默认折叠、业务大白话文案、文章库零模型费手动建草稿与发布无账号防卡死闭环、移动端 3×2 阶段网格及最新 README 预览截图刷新）与 PR #106（项目阶段抽屉报告直达链接 `#pjStageRail` 修复）；提供四平台免 Docker 便携包与原生双架构 Docker 镜像，完整验收边界见 [已验证与待验证](#已验证与待验证) 与 [更新日志](CHANGELOG.md)。

<details>
<summary><strong>展开 v0.6.4 校验摘要与发行证据</strong></summary>

- **发行流**：[#51897406450](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450) 第 2 轮仅重跑失败任务后全部 14 项任务全绿通过（第 1 轮中 9 项测试、四平台组包与双架构镜像任务一次通过，仅 `Merge SHA256SUMS, Generate Bootstrappers & Publish GitHub Release` 在发布核对步骤报错退出；第 2 轮 5 分钟发布完成并带动四项公开入口全部通过）
- **统一 `SHA256SUMS` 摘要**：`bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`
- **构建源**：`c6661bb2b129c877b3c68b06c085f4ae0a4f07eb`
- **主要更新**：PR #105（GEO 新手上手指南与渐进式披露、业务大白话文案、文章库手动建草稿与发布防卡死闭环、移动端 3×2 阶段网格及最新预览截图刷新）与 PR #106（项目阶段抽屉报告直达链接 `#pjStageRail` 修复）

</details>

> **目录**：[快速安装（v0.6.4）](#快速安装v064) · [三分钟上手流程](#三分钟上手流程) · [核心能力与六阶段工作流](#核心能力与六阶段工作流) · [界面预览](#界面预览) · [能力与边界](#能力与边界) · [言及与 GEOFlow 的区别](#言及与-geoflow-的区别) · [渠道支持](#渠道支持) · [常见问题 FAQ](#常见问题-faq) · [已验证与待验证](#已验证与待验证) · [许可与来源](#许可来源与品牌)

---

## 快速安装（v0.6.4）

**先用 10 秒选对方式（普通 Windows 10/11 与苹果 M1–M4 芯片 Mac 全部免 Docker，不需要提前安装 Docker、PHP、Python 或 Node）：**

- **能顺畅访问 GitHub（最快）**：用下方 **方式一：免 Docker 一键在线安装**。
- **国内访问 GitHub 慢或下载中断（最稳）**：看 **方式一内的「先下载离线包再本地安装」**（或查看完整图文保姆步骤 [PORTABLE.md](PORTABLE.md)）。
- **想让 WorkBuddy / Claude Code / Cursor 帮你装**：直接复制 **方式二** 里的完整指令发给 AI 助手（防止 AI 误装 Docker/PHP 或踩沙箱坑）。
- **仅服务器长期运行 / PostgreSQL / Intel 老款 Mac**：使用 **方式三：Docker 自部署**。

全部平台安装包、校验清单、对应源码及 Docker 镜像见 [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4)，版本变更见 [更新日志](CHANGELOG.md)。

### 方式一：免 Docker 一键便携安装（推荐，开箱即用）

引导脚本仅允许 HTTPS，自动校验当前正式资产的 `SHA256SUMS` 固定摘要（`bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`）及包内全部文件哈希，并提供 `yanji` / `yanji.cmd` 管理命令（启动、停止、状态、体检 `doctor`、备份、恢复、升级）。请使用本轮正式清单摘要，不混用旧版文件。

**Windows 10 / 11（64 位）：** 按键盘 `Win + X` → 选「终端」或「Windows PowerShell」（**不要选“以管理员身份运行”，也不要用黑框 CMD 命令提示符**），粘贴回车：

```powershell
irm https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.ps1 | iex
```

**macOS（Apple Silicon M1–M4）与 Linux（x86_64 / ARM64）：** 打开「终端（Terminal）」，粘贴回车：

```sh
curl -fsSL https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.sh | sh
```

> 首次安装会依次显示下载、校验、初始化和服务启动进度；服务首次就绪可能等待约一分钟。全新便携实例无需邮箱和密码，完成后自动打开 `http://127.0.0.1:8000`；已安装同版本时免重复下载直接启动，已有旧版本时自动备份并平滑升级。日常可直接在本机浏览器访问 `http://127.0.0.1:8000`（若开启本地代理请将 `127.0.0.1` 设为直连），也可双击桌面“言及工作台”入口或运行 `yanji open` 自动拉起服务并打开。Intel Mac（`macos-x64`）请使用下方 Docker 部署。

<details>
<summary><strong>国内网络慢/断连？展开查看「离线 3 文件本地安装」保姆步骤（不踩路径坑）</strong></summary>

1. 从 [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4)（或可信离线渠道）下载你电脑对应的 **3 个文件**，放到**同一个文件夹**（例如默认「下载」文件夹），**不要手动解压压缩包，不要改文件名**（若出现 `SHA256SUMS (1)` 或 `.txt` 请改回 `SHA256SUMS`）：
   - **Windows 10/11（64 位）**：`SHA256SUMS` + `install-local.ps1` + `yanji-windows-x86_64.zip`（注意别下成仓库右上角 `Code → Download ZIP` 源码包，也别下成 Linux 包）
   - **苹果 Mac（M1–M4）**：`SHA256SUMS` + `install-local.sh` + `yanji-macos-arm64.tar.gz`
   - **Linux**：`SHA256SUMS` + `install-local.sh` + `yanji-linux-x86_64.tar.gz`（或 `yanji-linux-aarch64.tar.gz`）
2. **Windows 执行步骤（切忌用管理员打开 PowerShell 导致落在 `C:\Windows\system32>`）**：
   - 打开存放这 3 个文件的文件夹 → 单击文件夹**顶部地址栏** → 输入 `powershell` 按 **回车**（确认窗口开头显示的是你的下载文件夹路径，不是 `C:\Windows\system32>`），再粘贴回车：

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\install-local.ps1 -Manifest .\SHA256SUMS -ManifestSha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

   - 若 3 个文件就在默认「下载」文件夹，也可以直接一起粘贴下面两行回车：

```powershell
cd "$HOME\Downloads"
powershell -NoProfile -ExecutionPolicy Bypass -File .\install-local.ps1 -Manifest .\SHA256SUMS -ManifestSha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

3. **苹果 Mac（M1–M4）与 Linux 执行步骤**：在终端进入存放 3 个文件的文件夹后执行（macOS 浏览器下载需先清隔离属性）：

```sh
cd ~/Downloads && xattr -dr com.apple.quarantine ./SHA256SUMS ./install-local.sh ./yanji-macos-arm64.tar.gz 2>/dev/null || true
sh ./install-local.sh --manifest ./SHA256SUMS --manifest-sha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

更多目录自定义与日常管理命令见 [PORTABLE.md](PORTABLE.md)。

</details>

> **便携版使用方式：** 本机单人模式仅监听 `127.0.0.1`，校验回环同源与 Cookie+Token 绑定后直接进入工作台；已有账号实例或显式账号模式保留原登录方式。维护者已确认 Mac 候选包的安装、更新、免登录工作台和本机 Magpie 服务检测与目录读取。Magpie 模型激活与真实推理未跑；检测到服务和目录不等于已切换模型来源。

### 方式二：交给 AI 智能体安装（WorkBuddy / Claude Code / Cursor 等）或克隆仓库一键运行

- **直接复制下方整段指令发给 AI 助手（比只发仓库链接更稳，防止 AI 误装 Docker/PHP 或在云端沙箱空跑）：**

```text
请在我这台电脑本机安装开源软件「言及（Yanji）v0.6.4 免 Docker 便携版」（仓库：https://github.com/Mellowing-Potato/yanji-geo-saas）。
请严格遵守以下规则，不要自由发挥：
1. 先确认你是在我本机执行命令（不是云端容器/远程沙箱）；如在云端沙箱无法操作本机，请直接告诉我。
2. 严禁安装 Docker、PHP、Composer、Node.js 或 Python；严禁 git clone 源码后手工搭建环境；严禁手工修改 .env、current-release.txt 或 run/control.json。
3. 按我的系统直接执行官方免 Docker 一行命令（Windows 请用普通 PowerShell，不要强切管理员）：
   - Windows x64：irm https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.ps1 | iex
   - macOS（M1–M4）/ Linux：curl -fsSL https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.sh | sh
4. 若 GitHub 下载超时，或我已经下载了离线 3 文件（SHA256SUMS、install-local 脚本、平台压缩包），请先 cd 进入文件目录、核对未解压且无 (1)/.txt 后缀，再按 docs/INSTALL-AGENT.md 执行对应的本地校验安装命令（SHA-256：bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86）。
5. 若 Windows 报 Access is denied. / 拒绝访问，说明被安全软件或沙箱拦截，请提示我在安全软件放行 %LOCALAPPDATA%\Yanji\program 后改在普通本机 PowerShell 运行，不要反复修改实例文件。
6. 安装完成确认服务就绪后，提醒我在本机系统浏览器打开 http://127.0.0.1:8000 确认工作台可用。
```

> **致 AI 智能体：** 收到“帮我安装 / 启动 / 更新”请求时，请遵循 [AGENTS.md](AGENTS.md) 与 [docs/INSTALL-AGENT.md](docs/INSTALL-AGENT.md)，优先使用上方免 Docker 便携安装入口，或克隆后直接运行根目录 `.\install.ps1`（Windows）/ `sh install.sh`（macOS/Linux），无需配置 Docker、PHP 或 Node 开发环境。

- **已下载或克隆本仓库：** 直接双击根目录 `install.cmd`（Windows PowerShell 运行 `.\install.ps1`），或 macOS / Linux 运行 `sh install.sh`（Docker 部署传 `sh install.sh --docker`）。已安装同版本时直接秒开，已有旧版本时自动停写备份并跨版本平滑升级，保留全部项目、数据库与模型 Key。

### 方式三：Docker 自部署（仅服务器、PostgreSQL 或 Intel 老款 Mac）

普通 Windows 与苹果 M1–M4 芯片 Mac 请直接用上方「方式一」；仅适用于服务器部署、PostgreSQL / pgvector 生产环境或 Intel Mac。先安装并启动 Docker，再克隆仓库并进入项目目录运行：

```bash
git clone https://github.com/Mellowing-Potato/yanji-geo-saas.git yanji
cd yanji
bash scripts/install.sh
```

脚本会交互创建首个管理员并启动 `web`、`worker`、`scheduler` 与 `postgres` 四个容器服务。镜像与备份恢复、升级和代理 DNS 排障见 [INSTALL.md](INSTALL.md) 与 [v0.6.4 Release](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4)。

<details>
<summary><strong>安装与启动常见报错速查（遇到直接对照解决）</strong></summary>

| 报错现象 | 常见原因 | 一步解决办法 |
| --- | --- | --- |
| `.\install-local.ps1 不存在`（提示符为 `PS C:\Windows\system32>`） | 用管理员打开了 PowerShell，或没有进入存放 3 个离线文件的文件夹 | 关掉管理员窗口；打开存放 3 个文件的文件夹，单击顶部地址栏输入 `powershell` 按回车，再粘贴安装命令 |
| `'irm' 不是内部或外部命令` | 误打开了黑色 CMD 命令提示符而不是 PowerShell | 按 `Win + X` 选择「终端」或「Windows PowerShell」（普通非管理员）再粘贴 |
| 找不到 `SHA256SUMS` / 缺少平台包 / 校验失败 | 漏下文件、下错系统包、手动解压了压缩包，或浏览器改名成 `SHA256SUMS (1)` / `.txt` | 确认对应系统的 3 个文件都在同一目录、压缩包保持未解压、文件名完全一致后重试 |
| Windows 报 `Access is denied.` / 拒绝访问 | 杀毒软件、Windows Defender 或 AI 助手沙箱拦截了未签名便携程序 | 在安全软件放行 `%LOCALAPPDATA%\Yanji\program`，改用普通本机 PowerShell 直接运行安装命令 |
| 打开 `http://127.0.0.1:8000` 报 `403` 或打不开 | 本机代理软件拦截了回环地址 `127.0.0.1` | 在代理软件中把 `127.0.0.1` 设为直连 / 绕过代理 |
| 模型或抓取报 `198.18.x.x` Fake-IP 被拦截 | 代理开启了 TUN Fake-IP 模式，被安全出站保护拦截 | 关闭代理 TUN Fake-IP 模式，或将相关域名加入直连规则（`v0.6.3` 起便携单人桌面模式 `mode=desktop` 已自动兼容内置官方模型预设、内置官方监测域名与内置官方发布平台 HTTPS:443；Docker / 多租户及非内置站点仍需绕过 Fake-IP） |
| macOS 弹窗提示“无法验证开发者 / 已损坏” | 浏览器手动下载文件附带隔离属性 | 在下载目录先执行 `xattr -dr com.apple.quarantine ./` 再安装 |

</details>

---

## 三分钟上手流程

便携版安装完成后会自动打开工作台，后续服务运行中可直接在本机浏览器打开 `http://127.0.0.1:8000`，或通过桌面快捷方式 / `yanji open` 拉起服务并进入；Docker（默认 `http://localhost:8000`）或传统账号模式仍使用初始化时设置的管理员账号登录。进入后按顺序配置：

1. **配置文本模型（必填）**：进入「模型配置」，填写供应商模型名、Base URL 和 API Key，测试后保存；也可先启动同机 [Magpie](https://github.com/yetone/magpie)，在本机单人版点击「连接本机 Magpie」，从目录选择模型、保存，再点击「设为文本模型」。视觉模型单独选择支持图片输入的模型；第三方直连配置会保留。
2. **按需配置向量、视觉与监测模型**：
   - 使用知识库检索时，另配支持 **1024 维**的向量模型；
   - 需要识别图片或扫描件时，配置可选视觉模型；
   - 使用豆包 AI 搜索可见性监测时，另配火山方舟模型与 Key，并确认已在控制台开通该模型的联网搜索能力。
3. **建立项目并导入资料**：新建客户或品牌项目，通过文件、文本或 URL 导入品牌资料并入库知识库。
4. **运行 GEO 技能并审校交付**：在工作台六阶段中选择技能（如意图挖掘、全景诊断、标题优化、内容生成等）运行，人工审校后下载 Markdown / HTML / DOCX / PDF 报告，或配合浏览器助手同步平台草稿并登记真实公开链接。
5. **运行豆包监测并持续迭代**：发起豆包联网搜索监测，核对 AI 回答、搜索词与检索参考来源，依据反馈进入下一轮内容优化。

模型调用与联网搜索费用由你选择的供应商直接收取，言及不维护价格表、不代付费用，也没有充值和订购功能。Key 加密保存于各自工作区；未配置对应模型时会明确提示，不返回模拟结果。

---

## 核心能力与六阶段工作流

传统 SEO 工具主要面向搜索引擎关键词排名，而言及聚焦 **AI 大模型搜索（生成式引擎优化 / AI SEO / LLM Visibility）** 的客户项目交付全流程：

- **免 Docker 便携运行 + Docker 自部署双形态**：`v0.1.0` 提供免 Docker 便携包（内置自建无 AGPL 的 FrankenPHP + PHP 8.5.13 + Python 3.12.16 + 开源中文字体），一条命令即可在 macOS Apple Silicon、Windows 10/11 x64 或 Linux 本机启动；同时完整保留 Docker Compose 部署方案。
- **自带模型 Key（BYOK）与可选本机 Magpie**：文本、视觉、1024 维向量与豆包联网搜索监测分别配置、加密存储；不内置代理加价、无充值或订购功能。结果未知的请求绝不自动重发，防止重复产生模型费用。
- **多客户项目管理与严格工作区隔离**：每个账号拥有独立工作区，可在工作区内管理多个品牌或客户项目；平台管理员无法查看其他用户工作区数据，私有报告默认具备静态 404 防护。
- **内置 11 项 GEO 技能与多格式报告渲染**：接入锁定版本的 [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills)，覆盖意图挖掘、全景诊断、路线图、内容生成与标题优化，开箱支持 Markdown / HTML / DOCX 渲染（含字体子集化及部分技能的 ReportLab PDF 导出）。
- **多引擎 AI 搜索可见性监测与客户周期交付（`v0.2.0`）**：在火山方舟（豆包）联网搜索监测基础上，新增固定问集与同口径可比采样、竞品声量（SOV）与双列信源挖掘、阿里云百炼与 OpenAI 官方 Responses `web_search` 适配器（同问题并排对比，无跨引擎综合总分）、轻量客户官网只读 GEO 技术体检与不可变客户周期战报 HTML/CSV/JSON 导出（新能力已通过离线合同夹具、双库自动化 CI 与四平台打包验收；真实付费 API 与桌面浏览器手工走查待验收）。
- **国内开放信源发布链路、浏览器草稿助手 `0.7.0` 与全流程体验升级（`v0.5.0` 已发布）**：在 `v0.4.x` 高频 GEO 运营工作台闭环、自定义品牌/Logo、石白深松交付体系与无壳层便携调度器 `yanji:scheduler` 基础上，`v0.5.0` 打通按平台一键复制（`PUB-01b`，公众号内联 HTML / 图文通用富文本 / 技术社区原生 Markdown，含裸 URL 标点间距保护）、统一浏览器草稿助手 `0.7.0`（`PUB-01c`/`PUB-02`/`PUB-03`，仅请求 `storage` 权限、只保存草稿绝不自动发布）、用户确认后回传真实公开链接自动衔接 GEO-08 漂移复核与 GEO-08B 回链漏斗（`PUB-04`），并完成 17 项端到端实机自测交互与排障修复。

### 六阶段 GEO 项目工作流与随包渲染技能

| 阶段 | 核心工作 | 对应功能 / 随包验证的 GEO 技能 |
| --- | --- | --- |
| 1. 研究拓词 | 梳理品牌资料、挖掘 AI 搜索用户提问意图 | 品牌材料与 1024 维向量知识库（支持工作区一键清空与换模型代际影子重建）、`yao-geo-intent-miner`（意图挖掘） |
| 2. 策略诊断 | 评估品牌在生成式搜索中的现状并制定执行计划 | `yao-geo-panorama-audit`（全景诊断）、`yao-geo-execution-roadmap`（执行路线图）、`yao-geo-tracking`（追踪方案）、只读客户官网 GEO 技术体检 |
| 3. 内容生产 | 生成并翻新适配 AI 检索引用的结构化内容与报告 | `yao-geo-explainer-builder`（科普解释文）、`yao-geo-ranking-article-builder`（榜单排名文）、`yao-geo-content-refiner`（内容翻新）、`yao-geo-title-optimizer`（标题优化）、`yao-geo-page-blueprint`（页面蓝图）、`yao-geo-brand-graph`（品牌图谱）、`yao-geo-knowledge-base-builder`（知识库构建） |
| 4. 渠道发布 | 区分编辑稿、平台草稿与真实公开链接，防止误登记 | 按平台一键复制、专属实例浏览器草稿助手 `0.7.0`（知乎纯文本与稀土掘金链路已真机实测，其余国内渠道实验适配待真实账号验收）、用户确认公开链接回传与发布单流转 |
| 5. 效果监测 | 追踪 AI 联网搜索回答、检索参考/正文引用与调用用量 | 多引擎 AI 可见性监测（豆包 + 阿里云百炼 + 腾讯混元 + 百度千帆 + 智谱清言 + 月之暗面 Kimi + OpenAI 共 7 家官方联网适配并排对比）、固定问集可比采样、竞品 SOV 与双列信源挖掘 |
| 6. 迭代优化 | 基于监测反馈与失败记录持续优化内容并交付周期战报 | 失败产物保留复核、内容翻新迭代、任务恢复、不可变客户周期战报（HTML/CSV/JSON） |

### 适用人群与场景

- **GEO 代运营个人与小团队**：按客户项目隔离资料、技能执行、交付报告、发布记录与监测台账。
- **品牌市场与内容团队**：自建私有 AI 搜索优化工作台，将品牌知识材料与内容生产留在自有设备或服务器。
- **重视数据隐私与可控成本的团队**：自带模型 Key（BYOK），无第三方 SaaS 订阅锁定，全量 Apache-2.0 开源可审计。

---

## 界面预览

以下截图使用本地预览示例项目数据展示最新工作台与智能回答可见性监测界面结构（非真实客户数据或付费推理验收凭证）：

<p align="center">
  <img src="docs/images/project-workbench.png" alt="言及 GEO 项目工作台示例：展示六阶段进度导航、待办任务与项目动态" width="1000" />
</p>

<details>
<summary><strong>展开查看豆包 AI 搜索可见性监测示例截图</strong></summary>

<p align="center">
  <img src="docs/images/doubao-monitoring.png" alt="豆包联网搜索监测运行详情示例：展示 AI 回答、搜索词、检索参考来源与模型用量统计" width="1000" />
</p>

</details>

---

## 能力与边界

| 功能模块 | 当前能力与边界 |
| --- | --- |
| 项目与材料管理 | 按客户/品牌项目管理资料、知识材料、文章、历史版本和素材 |
| GEO 技能与报告 | 意图研究、全景诊断、路线图规划及内容辅助生成；支持多格式报告下载，生成物需人工审核 |
| GEO 内容实证体检与双模改写 | 支持零模型费确定性文章 GEO 就绪度体检（四维分值、段落作答就绪率封顶、8 大证据块与版本对照）、项目内容实体档案与生效品牌事实卡自动注入写作链路（不触碰监测口径哈希）、付费幂等认领保护的「轻改快改」（未知结果冻结不重发，保存新版本退回草稿不自动发布）与零费用预填「深改」、标题站内防蚕食查重及独立站 Schema.org JSON-LD `@graph` 导出（`v0.6.0` 双库 CI 已通过；macOS Apple Silicon 隔离实测已覆盖本机 Magpie 与 `v0.6.0` 后源码分支第三方直连文本模型轻改；Windows / Linux 桌面手工走查及其他延续项待实测） |
| 1024 维向量知识库 | 材料入库、1024 维向量化与检索；`v0.2.0` 支持工作区级二次确认一键清空（`R6`）与更换向量模型代际影子重建（`R5`，原模型与材料保留至原子切换完成） |
| AI 搜索可见性监测 | 支持火山方舟（豆包）、阿里云百炼（通义千问）、腾讯混元、百度千帆（文心）、智谱清言、月之暗面 Kimi 与 OpenAI 共 7 家官方联网适配器同问集并排对比（`composite_score` 恒为 `null`），以及固定问集可比采样、竞品 SOV 与检索参考/正文引用双榜（豆包与百炼已真实联网实测，其余 5 家目前过离线合同与自动化 CI，真实付费调用待验收） |
| 官网体检与周期战报 | `v0.2.0` 新增零模型费只读客户官网 GEO 技术体检（`robots`/索引/JSON-LD/`llms.txt` 草案）与基于不可变快照的私有鉴权客户周期战报（HTML/CSV/JSON），真实公网抓取与桌面浏览器走查待验收 |
| 渠道发布管理 | 严格区分编辑稿、平台草稿和真实公开链接；`v0.5.0` 新增按平台一键复制、浏览器草稿助手 `0.7.0`（多国内平台实验适配）与用户确认后公开链接回传（衔接 GEO-08/08B），未取得真实公开链接绝不登记为“已发布” |
| 用量与任务容错 | 记录调用次数、tokens、耗时及成功/失败/结果未知状态；已发出但结果未知时不自动重发 |
| 分析与队列健康 | 保留项目与爬虫访问分析面板及平台队列健康入口；需配合相应项目数据或权限使用 |

- **工作区隔离**：每个账号对应一个独立工作区。你可以在自己的工作区管理多个客户项目，也可开启注册让客户各自建号。**代运营者和平台管理员均不能查看其他用户工作区里的内容；不提供多人共享工作区。** 首个管理员也只操作自己的工作区。
- **向量模型一致性与无损切换**：知识库按「供应商 + 模型名」识别 1024 维向量模型，绝不混用两代向量。`v0.2.0` 已支持工作区级二次确认一键清空（`R6`）及保留材料的后台代际影子重建与原子切换（`R5`，切换完成前继续使用原模型与原代际检索，未知结果暂停不重发；真实外部付费向量 API 与桌面手工走查待验收）。
- **质量校验与风险提示**：模型返回结果不保证满足质量要求。一次解释型长文实测未通过长度和研究依据检查，系统保留失败结果，没有记为可交付文章；标题优化实测完成并可下载 DOCX。系统内评分属于模型建议，不代表真实点击率、排名或营销效果。

---

## 言及与 GEOFlow 的区别

**来源致谢与独立演进声明**：言及早期移植并改造了姚金刚老师的 [GEOFlow](https://github.com/yaojingang/GEOFlow) 历史 Apache-2.0 版本的部分功能与代码，并接入锁定版本的 MIT 许可 [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills) 技能、方法与报告资产；感谢姚金刚老师及上游贡献者。**言及已冻结早期 Apache-2.0 历史基线，后续完全围绕客户项目交付独立演进，不再追更或移植新版上游代码。** 两个项目关注的使用场景不同，可按工作方式选择：

- **言及（Yanji GEO-SaaS）** 将**客户项目**作为工作主线：围绕研究、诊断、生产、发布、监测与迭代六阶段留存资料、技能报告、文章与发布记录，适合需要为多个客户或品牌分别交付 GEO 服务的个人与小团队（并提供免 Docker 便携版与 Apache-2.0 许可）。
- **GEOFlow** 更侧重**企业官网与多站点的持续内容运营**：将企业知识库、文章与专题生产、质量审核、多站点分发和运营分析放进同一套系统，适合需要建设官网、维护多个内容站点与组织多人审核工单的团队。

**对比基准：** 言及一列反映当前项目工作台范围（正式发行验证见下方 `v0.1.0`～`v0.6.0` 记录），GEOFlow 一列仍基于 2026-11-14 核对的 GEOFlow 3.2.1 固定提交（[`6976eec`](https://github.com/yaojingang/GEOFlow/tree/6976eec849cc8be7829f15723c600b111552d99c)），未再追更。本表客观说明双方功能范围与边界，不抹除言及早期移植代码的历史来源。

| 对比项 | 言及（Yanji GEO-SaaS） | GEOFlow 3.2.1 |
| --- | --- | --- |
| 产品重点 | 客户项目、GEO 技能、报告与内容交付 | 企业官网、内容生产、多站点持续运营 |
| 工作组织 | 一个工作区管理多个客户项目，关联材料、技能执行、文章与分析 | 围绕站点、栏目、生产任务和企业知识组织，也有企业知识项目 |
| 工作流程 | 研究拓词、策略诊断、内容生产、渠道发布、效果监测、迭代优化六个阶段 | 知识导入、文章与专题生产、质量门禁、人工审核、站点分发与分析 |
| 账号与协作 | 一人一个独立工作区；平台管理员只能使用自己的工作区内容；没有多人共享工作区 | 普通管理员与超级管理员分工，支持运营审核、任务分派和人工发布工单 |
| 模型配置 | 文本和视觉可分别选择直连或同机 Magpie，向量和豆包监测独立配置，Key 按工作区加密保存 | 管理员个人模型优先，可绑定超级管理员共享模型；有模型归属及访问规则 |
| 材料导入与识别 | 支持文件、文本和 URL 导入，提供 PDF 文本层提取和可选视觉识别。Magpie 原生回环接入已实测合成扫描件识别 | 支持 TXT、Markdown、DOCX、PDF、PPTX 文本导入；扫描件和纯图片文档要求先做 OCR |
| 向量模型 | 固定 1024 维，按供应商和模型名判断身份，绝不混用旧索引；`v0.2.0` 支持工作区一键清空及保留材料的后台代际影子重建与原子切换 | 按供应商、模型、协议和维度校验兼容性，提供索引同步；缺少兼容向量模型时可回退关键词检索 |
| GEO 技能 | 将锁定版本的 yao-geo-skills 接入项目流程，适配提示词、报告渲染、输出校验和字体 | 提供文章、专题等生产流程，另有面向开发和运营自动化的 Agent Skill 入口 |
| 报告与内容交付 | 技能结果关联客户项目，支持报告下载；标题优化及 DOCX 下载已实测 | 重点是文章、专题、审核记录和站点内容交付，也有导出与运营分析 |
| 内容质量检查 | 校验技能输出与交付结果；未通过质量要求时保留失败结果，不记为可交付内容 | 检查知识证据、数据与引文、广告规则等，支持评分、自动优化和人工审核 |
| 官网与多站点 | 不提供站内文章托管预览、主题包生成或目标站点 Agent；仅保留面向外部站点的 WordPress / HTTP 发布适配（真实远端发布未验收），聚焦客户项目交付 | 企业官网、托管站点、目标站点 Agent、模板、栏目、专题及 sitemap、llms.txt 等是核心能力 |
| 持续内容运营 | 主要按项目运行技能、管理文章，当前交付范围未包含专题周期维护和链接池推荐投放 | 有专题组文与维护、链接池、推荐投放和图片库智能配图 |
| 浏览器辅助发布 | 知乎“文章”纯文本草稿已实测；`v0.5.0` 扩展至按平台一键复制、10 家国内图文/垂直渠道实验草稿适配（稀土掘金真机草稿写入与公开链接回传已走通，其余渠道待真实账号验收）及用户确认公开链接回传 | 头条号、搜狐号、网易号通过人工工单辅助；知乎“回答”可核对账号并填入纯文本 |
| 助手连接方式 | 从自己的实例下载专属安装包，绑定具体协议、域名和端口，校验工作区、账号与任务版本 | 使用设备配对码和最小权限 Token；一个 Chrome 用户资料连接一个 GEOFlow 实例 |
| 网站与其他渠道 | 有 WordPress、通用 HTTP 接口、人工发布记录及公众号排版、草稿代码；真实远端发布与公众号草稿流程尚未完成验收 | 提供 WordPress REST、通用 HTTP、托管站点和 GEOFlow Agent 等分发方式 |
| 豆包与 AI 可见性 | 已验收火山方舟豆包联网搜索；`v0.2.0` 新增固定问集可比采样、竞品 SOV/双列信源挖掘、百炼与 OpenAI 官方 Responses `web_search` 并排对比及不可变客户周期战报（自动化与离线夹具通过，新引擎真实付费 API 待验收） | 同样支持火山方舟联网搜索，并提供关键词采样、专题、竞品、信源、词云和访问/爬虫分析 |
| 未知结果与恢复 | 模型结果未知时不自动重发，保留任务和结果状态；单次请求的故障场景已验收 | 有工作流恢复、回执核对和未知结果处理；部分明确技术错误按规则有限重试 |
| 分析与运营看板 | 保留项目总览、爬虫访问分析与队列健康看板；已移除主题包生成与公开线索表单模块 | 属于原有功能体系，围绕站点运营覆盖分析、线索与主题包 |
| 安装与升级 | 免 Docker 四平台便携一键安装（内置 SQLite/Python/字体）与 Docker Compose 双模式，支持备份、恢复与升级 | 有开发与生产 Compose、独立 Updater 的签名更新和恢复点，以及 CLI、API、Agent Skill |
| 默认运行组件 | 便携版：自建 FrankenPHP + PHP CLI + SQLite；Docker 版：web、worker、scheduler、PostgreSQL，无需 Redis | 生产使用 Nginx、PHP-FPM、PostgreSQL、Redis 及多个运行进程和队列 |
| 界面与语言 | 中文项目工作台，模型配置窄屏表单已实测 | Admin UI V3 提供六种语言、响应式布局、PWA 和图文帮助 |
| 许可 | 项目代码 Apache-2.0；已冻结早期 Apache-2.0 历史移植基线独立演进，不再追更或移植新版上游代码；锁定技能资产为 MIT | 对比基准 3.2.1 仓库使用 AGPL-3.0；历史版本按当时许可判断 |

双方都支持自带模型 Key、知识库检索、内容质量检查、浏览器辅助发布和豆包监测，也都有未知结果处理机制。文件级移植来源见 [移植清单](licenses/ported-files.json) 和 [NOTICE](NOTICE)。两边的浏览器助手都由用户完成最终公开发布，平台密码和 Cookie 留在本机浏览器。

上游一列依据固定版本的[项目说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/README.md)、[模型权限说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/admin-ai-config-sharing-runbook.md)、[知识导入说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/knowledge-import.md)、[浏览器助手说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/browser-extension/README.md)、[工作流恢复说明](https://github.com/yaojingang/GEOFlow/blob/6976eec849cc8be7829f15723c600b111552d99c/docs/operations/article-workflow-recovery.md)及相关源码核对，未在本次对比中运行验收；未做双方性能、生成质量或 GEO 效果的对比测试。

---

## 渠道支持

当前 `v0.5.0` 内置 **16 个国内外媒体平台 + 自定义平台 + 2 类官网直连渠道**；浏览器助手（`0.7.0`，仅申请 `storage` 权限）始终**只保存草稿、绝不自动点击公开发布**，平台账号与 Cookie 均留在本机浏览器中：

| 渠道分类 | 包含平台 | 支持能力与当前验收状态 |
| --- | --- | --- |
| 已真机实测（浏览器草稿 / 回链） | **知乎（文章）**、**稀土掘金** | 知乎文章已实测纯文本草稿同步；稀土掘金已在 macOS Chrome 完成原生 Markdown 一键复制、全新草稿自动绿灯回读、人工公开发布、扩展公开链接回传（`PUB-04`）及 `GEO-08` 只读基线复核实测（含 `v0.6.0` 后源码分支上的 CodeMirror / 自动保存与桌面 TUN Fake-IP 修复，待下个版本打包发布） |
| 国内图文自媒体（实验适配） | **微信公众号**、**今日头条**、**百家号**、**搜狐号**、**网易号** | 支持按平台一键复制（公众号内联样式 HTML、头条/百家号/搜狐号/网易号通用富文本）、浏览器草稿助手实验适配（公众号与官方草稿接口双模式并存）及公开链接校验回传；代码与自动化测试就绪，真实账号待逐个验收 |
| 技术与垂直社区（实验适配） | **CSDN**、**腾讯云开发者社区**、**知乎（回答）**、**小红书（图文笔记）**、**微博（文章）** | CSDN / 腾讯云开发者社区支持原生 Markdown 一键复制与草稿实验适配，知乎回答与小红书图文支持草稿预填，微博支持无图文章草稿同步，均支持公开链接规则校验；代码与自动化测试就绪，真实账号与微博图片转存待逐个验收 |
| 台账与回链追踪平台 | **抖音**、**B站**、**Reddit**、**X（Twitter）**、**LinkedIn**、**自定义平台** | 支持账号管理、发布单流转、内容复制与公开链接登记，并衔接 GEO-08B 回链漏斗与 GEO-08 漂移复核（自定义平台可填任意自建站或垂直行业站，不代表支持自动发布） |
| 独立官网直连渠道 | **WordPress**、**通用 HTTP 接收端** | 已有网站 REST / HTTP 渠道接口（WordPress 支持生成爬虫访问信标插件）；需配置目标站点和凭据，真实远端发布未验收 |

浏览器助手从你自己的实例下载，仅信任配置的实例地址。它只保存草稿并在用户确认后回传真实公开链接，不替你公开发布。详见 [助手说明](browser-extension/README.md)。

### 覆盖的 AI 平台与 AI 爬虫范围

- **自动联网监测回答与引用（7 家官方 API，BYOK）**：**豆包（火山方舟）**与**通义千问（阿里云百炼）**均已完成真实联网监测实测；**腾讯混元（`hunyuan`）**、**百度千帆 / 文心（`qianfan`）**、**智谱清言（`bigmodel`）**、**月之暗面 Kimi（`moonshot`）**与 **ChatGPT / OpenAI** 均已完成官方联网搜索适配、离线合同夹具与自动化 CI 验证（上述 5 家真实付费 API 调用待实测）。暂未自动接入 DeepSeek、Perplexity 的联网监测 API，这些平台可按同一固定问集人工抽检。
- **内容公开后的 AI 收录与引用范围**：通过言及产出的结构化文章、品牌事实卡口径与 FAQ 发布到客户官网及上述国内公开平台后，所有依赖联网检索公开网页的国内外 AI（豆包、通义千问、DeepSeek、腾讯元宝、Kimi、文心一言、ChatGPT Search、Perplexity、Google AI Overviews 等）均可抓取并引用；工具不承诺排名或必收。
- **官网 GEO 体检与 AI 爬虫访问统计**：只读官网 `robots.txt` 体检区分搜索检索爬虫（`Bytespider`、`OAI-SearchBot`、`PerplexityBot`、`Googlebot`）与模型训练爬虫（`GPTBot`、`ClaudeBot`、`Google-Extended`）；AI 爬虫访问统计识别 `Bytespider`、`GPTBot / ChatGPT-User / OAI-SearchBot`、`ClaudeBot / Claude-SearchBot`、`PerplexityBot`、`Google-Extended / GoogleOther`、`Applebot-Extended`、`PetalBot`、`Meta-ExternalAgent`、`Amazonbot`、`Cohere`、`YouBot`、`DuckAssistBot` 等主流 AI 爬虫，并区分百度、搜狗、360、Bing、Google 传统搜索爬虫。

---

## 常见问题 FAQ

### 1. 言及是免费开源的吗？有没有付费订阅或按量加价？
是的，言及项目代码采用 [Apache-2.0](LICENSE) 开源许可，可自由自部署。系统本身不含充值、订购或中心化模型网关；你直接在工作区填入自己选择的模型供应商 API Key（BYOK），模型调用与联网搜索费用由对应供应商收取。

### 2. 使用言及必须安装 Docker 吗？支持哪些操作系统？
不需要必须安装 Docker。自 `v0.1.0` 起，言及提供免 Docker 便携安装包，支持 **macOS Apple Silicon（M1–M4）**、**Windows 10/11 x64**、**Linux x86_64** 与 **Linux ARM64**，内置独立 PHP、FrankenPHP、Python 3.12.16 与开源字体，一条命令即可安装启动。如果你使用 **Intel Mac** 或偏爱容器化与 PostgreSQL/pgvector，可继续使用 Docker 部署。

### 3. 支持哪些 AI 模型与 AI 搜索监测平台？
文本、视觉、AI 生图与 1024 维向量模型均支持自由配置兼容接口的供应商直连；文本、视觉、生图与已发现的 1024 维向量还可选接同机运行的开源工具 [Magpie](https://github.com/yetone/magpie)。AI 搜索可见性监测支持多监测连接管理，涵盖**火山方舟（豆包）**、**阿里云百炼（通义千问）**、**腾讯混元**、**百度千帆（文心）**、**智谱清言**、**月之暗面 Kimi** 与 **OpenAI** 共 7 家官方联网搜索适配器（均需自行在对应供应商控制台开通联网搜索权限；豆包与阿里云百炼已完成真实联网联调实测，其余 5 家已通过离线合同与自动化 CI 验证，真实付费调用待验收）。

### 4. 给多个客户做 GEO 代运营时，数据会互相串库吗？
不会。一个账号对应一个独立工作区，可在其中按项目管理不同客户；不同账号工作区之间数据、知识库、模型 Key 与私有报告严格隔离，连平台管理员也无法查看其他用户工作区的内容，且私有报告路径具备静态 404 防护。

### 5. 浏览器助手为什么只保存草稿，不自动一键公开发布？
为了保护账号安全与内容质量：平台登录态与 Cookie 始终留在你的本机浏览器，助手只负责把审核过的稿件同步为平台草稿，由你确认后完成最终公开发布；系统在未取得真实公开链接前绝不把草稿登记为“已发布”。

### 6. 为什么言及与传统 SEO 工具不同？
传统 SEO 工具聚焦网页外链、关键词密度与经典搜索引擎排名；GEO（生成式引擎优化）关注品牌事实、结构化知识与可信引文如何被大模型检索、理解与引用。言及把 GEO 拆解为意图挖掘、全景诊断、结构化内容生产、草稿发布、豆包联网搜索可见性监测与迭代复盘六阶段，帮助团队沉淀可复用的客户项目交付资产。

---

## 已验证与待验证

当前正式版为 **`v0.6.4`**（2026-12-26，构建源 `c6661bb2b129c877b3c68b06c085f4ae0a4f07eb`，统一 `SHA256SUMS` 摘要 `bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`）：

| 维度 | `v0.6.4` 当前状态 |
| --- | --- |
| **自动化 CI 与四平台发布流** | [发行流 #51897406450](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450) 第 2 轮仅重跑失败任务后全部 14/14 任务全绿通过（第 1 轮中 9 项测试、四平台组包与双架构镜像任务一次通过，仅 `Merge SHA256SUMS, Generate Bootstrappers & Publish GitHub Release` 在发布核对步骤报错退出；第 2 轮 5 分钟发布完成并带动四项公开入口全部通过），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、依赖安全审计、四平台便携冷装、原生双架构 Docker 镜像、17 项正式资产，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576198)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576174)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576217)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576241)） |
| **已独立核对（正式发行资产与本机实测）** | 已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`（9,978 字节）、`install-local.ps1`（22,110 字节）及 17 项 `v0.6.4` 资产与 17 项 `v0.6.3` 历史资产保留；PR #105（`bb32cef`）与 PR #106（`f08da46`）均在合入前通过 6/6 云端 CI；macOS Apple Silicon 隔离全栈实例（`199ae1b` + 本机 Magpie / 火山方舟 / 阿里云百炼真实 Key）已跑通桌面免登、Magpie 目录探测、1024 维文本向量化与检索、扫描版 PDF 视觉 OCR、文生图、`意图挖掘` 技能执行、手动建草稿→M1 体检→M3 轻改→一键定稿→手动发布空账号自动刷新、豆包真实联网监测与百炼 `search_performed=false` 诚实门禁拦截，以及 `390×844` 移动端阶段网格核验 |
| **尚未跑 / 待验收边界** | 修复后的 `#pjStageRail` 阶段抽屉浏览器二次点击复核，发版后经公开入口从 `v0.6.3` 升级至 `v0.6.4` 现场复核，腾讯混元 / 百度千帆 / 智谱清言 / 月之暗面 Kimi 与 OpenAI 5 家引擎真实付费联网调用，真实付费 LLM 重跑新版诊断提示词、真实公网客户官网与外链抓取，以及延续待验收项（`PUB-02`/`PUB-03` 其余国内渠道真实账号现场验收、带杀毒软件 / WorkBuddy 沙箱 Windows 个人机跨版本升级、真实飞书/钉钉/企业微信 Webhook 投递、跨天定时巡检、Linux amd64 Docker 手工流程、Windows 本机桌面浏览器手工点击、Apple Developer ID 公证与 Windows EV 代码签名） |

<details>
<summary><strong>展开历史版本（v0.6.3 至 v0.1.0）详细验收记录</strong></summary>

- **v0.6.3 正式发布（历史，2026-12-24）：** 构建源为 `66dcbb54dd302e6f577d42e903ae7b7b7eba8687`，统一 `SHA256SUMS` 摘要为 `2b160e67e00b48ca2983a05dde5640278a18d54023d60e053f01c683aea3ce71`。[发行流 #51556659647](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647) 第 2 轮仅重跑失败任务后全部 **14 项任务全绿通过**（第 1 轮中 13/14 项任务一次全绿通过，仅 `macOS (interrupted)` 因公共池排队 15 分钟超时取消且 0 步执行；第 2 轮 40 秒通过），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、原生双架构 Docker 镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356193)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369352930)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369355249)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356130)），并已独立下载核对线上 `SHA256SUMS`、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh`、`install-local.ps1` 及 `v0.6.2` 历史资产保留；macOS Apple Silicon 隔离桌面 Chrome（纯合成 `example.com` 数据）已完成 PR #100–#102 核心交互复验。

- **v0.6.2 正式发布（历史，2026-12-24）：** 构建源为 `6c15c2de318392e85df7fd58982c3cb4eb4e8ed4`，统一 `SHA256SUMS` 摘要为 `1dc93e7a8217c9f07cb24d86dc72ec31ddf9c08ec49db4c81a4d62c86f34446e`。[发行流 #51351791776](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776) 第 2 轮仅重跑失败任务后全部 **14 项任务全绿通过**，覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、原生双架构 Docker 镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205300)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205335)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205229)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205160)），并已独立下载核对线上 `SHA256SUMS`、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh`、`install-local.ps1` 及 `v0.6.0` 历史资产保留。

- **v0.6.0 正式发布（历史，2026-12-18）：** 构建源为 `e7b7786717fb9379a90630cb8cfce9e179c0b5cc`，统一 `SHA256SUMS` 摘要为 `9b74a442557740cc176b9816abdbec09b6b9894355e3200cfca27300fa9dbc7d`。[发行流 #50216533673](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673) 全部 **12 项任务一次全绿通过**（无重跑），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、双架构 Docker 镜像、17 项正式资产及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452687)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452723)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452688)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452739)），并已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh`、`install-local.ps1` 及 `v0.5.0` 历史资产保留；macOS Apple Silicon 本机隔离实例已配合本机 Magpie 实测 5 条 GEO 内容工作台 v2.0 核心交互路径与真实模型轻改闭环。

- **v0.5.0 正式发布（历史，2026-12-15）：** 构建源为 `fb8ae161ca89b763fd7d6cbd8c2c87f3c7c06fc3`，统一 `SHA256SUMS` 摘要为 `97fe4e22e13f4895f9cbe9a7c1f6329cb9a3ca5883deaca919efa19d5f1c36cd`。[发行流 #49482553668](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668) 全部 **12 项任务一次全绿通过**（无重跑），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、双架构 Docker 镜像、17 项正式资产，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459396)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459367)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459450)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459337)），并已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.4.3` 历史资产保留；macOS Chrome 隔离实例已完成稀土掘金全流程发布回链与 PR #86 全部 9 项交互改动实机复验。**尚未跑 / 待验收：** 稀土掘金 `60d4612` 自动绿灯二次复验、关闭 TUN 代理后的公网 GEO-08 实抓、`PUB-02`/`PUB-03` 其余渠道真实账号验收及 `v0.4.3` 延续待验收项。

- **v0.4.3 正式发布（历史，2026-12-14）：** 构建源为 `703427c6df0fbcef9772c7e907e6d5ccd3910e85`，统一 `SHA256SUMS` 摘要为 `b441caa7eaf67c2996d091a0966d1c347e6d10ca0365c61a41b94ec7a0d844cc`。[发行流 #49220622262](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262) 全部 **12 项任务一次全绿通过**（无重跑），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、双架构 Docker 镜像、17 项正式资产，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304057)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303937)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303986)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304008)），并已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.4.2` 历史资产保留。**尚未跑 / 待验收：** 真实带杀软 / WorkBuddy 沙箱的 Windows 个人机跨版本升级现场复测及 `v0.4.2` 延续待验收项。

- **v0.4.2 正式发布（历史，2026-12-14）：** 构建源为 `1a6aa2243bc7e8965a28228b9d5cf8b4211541b3`，统一 `SHA256SUMS` 摘要为 `eea3188972d8f54b8892feac611a5d76f28d0e16b4d0cb32634b4f350657979b`。[发行流 #49196857156](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156) 全部 **12 项任务通过**（其中 `macOS (fresh)` 公开入口首轮 `#151356119780` 因 `installed_services_status_failed` 失败，重跑后 `#151357885734` 通过），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、双架构 Docker 镜像、17 项正式资产，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357885734)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887670)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887583)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887039)），并已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.4.1` 历史资产保留。**尚未跑 / 待验收：** 便携版跨版本升级保留自定义 Logo 现场复验、新版深松阅读/导出/10 份技能报告桌面与 PDF 目视抽检、7 个新增平台真实账号链接格式核对、OpenAI 真实付费联网调用、真实 Webhook 投递、跨天定时巡检、Linux amd64 Docker 完整手工业务流程与 Windows 本机桌面浏览器手工点击。

- **v0.4.1 正式发布（历史，2026-12-12）：** 构建源为 `833a7aec15bc523e2da42f8953b941109d1e74d1`，统一 `SHA256SUMS` 摘要为 `e361f7ad7a3bad640cc347450de7455bf32f6013ec3e46611d4e8713b6032e94`。[发行流 #48941491854](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854) 全部 **12 项任务通过**（首轮因 QEMU `linux/arm64` `npm ci` 偶发超时重跑后全绿），覆盖双架构 SQLite + PostgreSQL + 全量 `npm run test:js`、四平台便携冷装、双架构 Docker 镜像、17 项正式资产，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734169)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734161)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734213)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734194)）；macOS Apple Silicon 独立桌面浏览器（`1440×900`）跑通 9 步端到端 GEO 闭环及 PR #76 全部 9 处修复前后复验，并已独立下载核对线上 `SHA256SUMS`（14 项条目，1,511 字节）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 及 `v0.4.0` 历史资产保留。**尚未跑 / 待验收：** OpenAI 真实付费联网调用、真实飞书/钉钉/企业微信 Webhook 投递、跨天定时自动巡检、Linux amd64 Docker 完整手工业务流程与 Windows 本机桌面浏览器手工点击。

- **v0.4.0 正式发布（历史，2026-12-11）：** 构建源为 `9115d395bd82a8c37a4681fc7824dbe1c67d78de`，统一 `SHA256SUMS` 摘要为 `a849c014c223151ca2d009f27e8488e2b03a21e7ca36dfe999a1a150584e3950`。[发行流 #48805360892](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892) 共 12 项任务中 **11 项通过**，覆盖双架构完整测试/审计（SQLite 2,033 项 + PostgreSQL 553 项 + 全量 `npm run test:js`）、四平台原生组包与冷装验收（含 `macos-arm64`）、双架构 Docker 镜像、17 项正式资产上传，以及三项公开标准安装入口验收（[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010344)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010325)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010579)），并已独立下载核对线上发布的 `SHA256SUMS`（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 摘要及 `v0.3.1` 历史 17 项资产保留状态。**尚未跑 / 待验收：** 发行流中的 `Mac 全新` 公开入口任务（[#150112005845](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112005845)）因 GitHub `macos-15` 公共池排队 15 分钟未分配宿主机而超时取消（未执行步骤），待补跑；真实桌面浏览器多行业客户走查、真实付费外部多引擎/大模型调用、真实飞书/钉钉/企业微信 Webhook 投递与公网客户外链实抓均未跑。

- **v0.3.1 正式发布（历史，2026-12-10）：** 构建源为 `b9ad225fb121a440156802146433a3c98744e662`，统一 `SHA256SUMS` 摘要为 `ae0c2462c060cabf72c285cb1546430d9b36848bcfdd2da7fb3eeac6f87281c5`。[发行流 #48345938547](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547) 的 12 项任务全部通过，覆盖双架构完整测试/审计（SQLite + PostgreSQL + `npm run test:js`）、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408854)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408728)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408720)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408767)），并已独立下载核对线上发布的 `SHA256SUMS`（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 摘要及 `v0.3.0` 历史资产保留状态；macOS Apple Silicon 本机隔离预览已配合本机 Magpie、火山方舟豆包与阿里云百炼 `qwen3.7-plus` 实测 `qwen-image-3.0-pro` 生图与阅读抽屉缩略图、仅填百炼 Key 自动适配、豆包 + 百炼 3 题（6/6）真实联网并排对比与摘要 Markdown 清洗、两轮豆包同口径复测闭环与含上期基线的离线战报。**尚未跑 / 待验收：** Windows/Linux 实机桌面手工点击、特定智能体产品现场交付、OpenAI 真实付费联网调用与全模块 `yanji-geo-` 导出按钮逐一手工复验。

- **v0.3.0 正式发布（历史，2026-12-08）：** 构建源为 `c0a2b721db4e441ece8105fc729f472cc7dacadf`，统一 `SHA256SUMS` 摘要为 `c0162aa16586ee1407bc815a039b9de2db41157d05e8af40d0b30ceffb3b9d1e`。[发行流 #48020478894](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894) 的 12 项任务全部通过，覆盖双架构完整测试/审计（SQLite 1,981 项 + PostgreSQL 536 项 + `npm run test:js`）、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469159)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469219)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469278)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469236)），并已独立下载核对线上发布的 `SHA256SUMS`（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`（5,752 字节）、`get-yanji.sh`（1,316 字节）、`install-local.sh`、`install-local.ps1` 摘要及 `v0.2.0` 历史资产保留状态；macOS Apple Silicon 本机隔离预览已配合本机 Magpie 实测免登闪屏消除、`apply-all` 一键启用、真实意图挖掘推理与 `b64_json` 文生图入库。**尚未跑 / 待验收：** 最后三次 UI 微调的桌面浏览器二次目视复验、Windows/Linux 实机桌面手工流程与特定智能体现场交付、真实付费第三方（非 Magpie）文生图/向量/多引擎联网搜索 API 调用与公网客户文章实抓验收。

- **v0.2.0 正式发布（历史，2026-11-30）：** 构建源为 `bf0fa771ceb5eccfe365765e84570995848862e1`，统一 `SHA256SUMS` 摘要为 `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`。[发行流 #46419550958](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958) 的 12 项任务全部通过，覆盖双架构完整测试/审计（SQLite + PostgreSQL + `npm run test:js`）、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610481)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610432)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610451)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610514)），并已独立下载核对线上发布的 `SHA256SUMS`（14 项条目）、纯 7-bit ASCII `get-yanji.ps1`、`get-yanji.sh`、`install-local.sh` 与 `install-local.ps1` 摘要。**尚未跑 / 待验收：** 真实 Windows/macOS 桌面浏览器手工点击与窄屏走查、特定智能体产品现场交付、火山方舟/阿里云百炼/OpenAI 真实付费联网搜索与外部向量/LLM 在线调用、客户真实公网官网在线抓取验收。

- **v0.1.3 正式发布（历史，2026-11-27）：** 构建源为 `a9d84db7ca30c3201bc9dd872d9b70f551972866`，统一 `SHA256SUMS` 摘要为 `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`。[发行流 #45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833) 的 12 项任务全部通过，覆盖双架构完整测试/审计、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075059)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074992)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075043)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074933)），并已核对线上发布的 `get-yanji.ps1` 为纯 7-bit ASCII、跨版本同入口自动备份升级与回滚回归、后台托管器脱离保活及前端视觉/引导测试。公开入口自动化验收不扩大为真实 Windows/macOS 桌面 GUI 手工点击、特定智能体产品现场交付或真实模型推理验收。

- **v0.1.2 开箱即用正式发布（历史）：** 构建源为 `20d57bc17f541a3064a7c61b9b65d453a939c9cc`，统一 `SHA256SUMS` 摘要为 `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`。[发行流 #45768018488](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488) 的 12 项任务全部通过，覆盖双架构完整测试/审计、四平台原生组包验收、双架构 Docker 镜像、17 项正式资产上传，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468654)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468642)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468597)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468596)），并已核对线上发布的 `get-yanji.ps1` 为纯 7-bit ASCII、本机回环同源直连建立会话及防跨站/反代拒绝。公开入口自动化验收不扩大为真实 Windows/macOS 桌面 GUI 手工点击、特定智能体产品现场交付或真实模型推理验收。

- **v0.1.1 通用智能体与本机入口修复重发（历史）：** [发行流 #45737825566](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566) 的 12 项任务全部通过，覆盖双架构测试/审计、四平台原生组包验收、双架构镜像、正式资产发布，以及 macOS/Windows 各两项公开标准安装入口验收（[Mac 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649102537)、[Mac 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649099554)、[Windows 全新](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649101890)、[Windows 中断接续](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566/job/139649100868)）。构建源为 `6f797567dd18833412f1a6e0ff4c139129106949`。公开入口使用默认目录和 8000 端口，核对构建、只读交付状态、免账号 Cookie、工作区受保护 API，以及拒绝匿名和无 Cookie 绑定的令牌；不扩大为真实 GUI、特定智能体产品或模型推理验收。先前源码的 Windows 中文目录、首次/重复注册与真实已注册快捷方式执行证据保留于 [原生验收流 #45665229256](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45665229256/job/139385482871)。

- **2026-11-25 v0.1.1 安装修复重发（历史）：** 10 项发行任务全部成功，覆盖双架构测试/审计、四平台便携构建、Docker 镜像发布、资产发布和两场 Mac 公开入口验收（[该次修复重发流 #45594562303](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303)）。该次 Mac 标准公开入口分别验收：fresh 全新安装通过（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153283994)）；interrupted 中断安装通过（[任务日志](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303/job/139153284005)）。入口证据仅含默认目录和端口、标准命令、工作台 Cookie 与受保护 API；不扩大为完整 GUI 或 Magpie 真实推理验收。

- **v0.1.1 首次发行与 v0.1.0 历史验证：**
  - `v0.1.1` 首次发行本机全量 PHP 运行 1,740 项（1,739 通过、1 跳过，13,032 断言），`npm run test:js` 通过；正式四平台发行 CI（[#45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735)）8/8 任务通过。
  - `v0.1.0` 发布流（[#45369285542](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45369285542)）8/8 任务通过，覆盖四平台免 Docker 便携版（`macos-arm64`、`windows-x86_64`、`linux-x86_64`、`linux-aarch64`）全链路冷安装、11 技能渲染、404 护栏、501 作业轮换、超时接替、备份恢复与篡改拒绝，以及界面与 Magpie 原生回环文本/视觉实测（本地测试命令见 [贡献指南](CONTRIBUTING.md)）。Intel Mac (`macos-x64`) 不纳入便携包范围。

</details>

---

## 许可、来源与品牌

言及项目代码采用 [Apache-2.0](LICENSE)。第三方代码、依赖、字体和技能保留各自许可，见 [NOTICE](NOTICE) 与 [第三方声明](THIRD_PARTY_NOTICES.md)。各平台便携运行时的对应源码和重链接材料随 [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4) 公开分发。

言及所保留的 GEOFlow 历史移植代码源自早期提交 `7a8f6ff2643222cadbfb9b2bbb4252284df6ea72` 和 v2.3.0（`97119662325b1d6d88ff6a3f390567bcfa91eedd`），这些历史版本均为 Apache-2.0；技能资产锁定 `136eb92c90946ea56ec63f912d5025bcbc884f39`，使用 MIT。言及已冻结上述早期 Apache-2.0 历史基线，后续完全独立演进，不再追更或移植新版上游代码；在用历史移植文件与不可变历史迁移继续如实保留原版权、许可与修改声明。

Apache-2.0 不授予商标权。二次部署的运营者不得以“言及官方”身份对外，不能暗示获得原作者或维护者背书。运营者自行承担用户协议、隐私政策和当地合规义务，并负责自己的实例和数据安全。

---

## 参与与支持

- 缺陷反馈与功能建议：[GitHub Issues](https://github.com/Mellowing-Potato/yanji-geo-saas/issues)
- 贡献代码与本地测试：[贡献指南](CONTRIBUTING.md)
- 安全漏洞私密上报：[安全政策](SECURITY.md)
- 版本历史与演进规划：[更新日志](CHANGELOG.md) · [路线图](docs/roadmap.md)

未交付功能不作可用承诺。
