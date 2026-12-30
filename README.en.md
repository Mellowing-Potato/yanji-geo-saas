<div align="center">
  <img src="public/brand/yanji/v1/yanji-horizontal.svg" alt="Yanji GEO-SaaS" width="210" />
  <h1>Yanji GEO-SaaS (言及)</h1>
  <p><b>Open-source, self-hosted GEO (Generative Engine Optimization) project and content delivery workbench.</b></p>
  <p><a href="README.md">简体中文</a> · English · <a href="https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4">v0.6.4</a> · <a href="LICENSE">Apache-2.0</a> · <a href="PORTABLE.md">No-Docker Portable (ZH)</a> · <a href="INSTALL.md">Docker (ZH)</a> · <a href="#frequently-asked-questions-faq">FAQ</a></p>
</div>

<br/>

**Yanji GEO-SaaS (言及)** is an open-source, self-hosted **GEO (Generative Engine Optimization / AI Search Optimization) project management and content delivery workbench** built for GEO agencies, solo consultants, and brand marketing teams. Run it locally with **zero Docker on macOS Apple Silicon, Windows x64, and Linux**, or self-host via **Docker**, with **Bring Your Own Key (BYOK)**, strict per-account workspace isolation, a 1024-dimensional RAG knowledge base, 11 rendered GEO skills, AI image generation, read-only client site technical audits, Brand Fact Cards & hallucination checks, a browser draft assistant, **multi-engine AI search visibility monitoring**, trend remediation, and immutable client periodic reports.

> **Latest formal release `v0.6.4` (2026-12-26)**: bundles PR #105 (GEO beginner onboarding guide, progressive disclosure collapsing 6 advanced tools on Project Home, plain-language Chinese copy, zero-cost manual draft creation & publish-flow safeguards, mobile 3×2 stage grid, and refreshed README preview screenshots) and PR #106 (stage drawer report link `#pjStageRail` fix); ships four-platform no-Docker portable packages and native dual-architecture Docker images. See [Verified vs. Unverified](#verified-vs-unverified) and [CHANGELOG.md](CHANGELOG.md).

<details>
<summary><strong>Expand v0.6.4 checksums and release evidence</strong></summary>

- **Release workflow**: [#51897406450](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450) passed all 14/14 jobs after 1 rerun-failed attempt (attempt 1 passed all 9 test, portable packaging, and dual-architecture image jobs on the first run while `Merge SHA256SUMS, Generate Bootstrappers & Publish GitHub Release` exited during the publish verification step; attempt 2 published in 5m05s and passed all 4 public-entry checks)
- **Unified `SHA256SUMS` digest**: `bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`
- **Build source**: `c6661bb2b129c877b3c68b06c085f4ae0a4f07eb`
- **Highlights**: PR #105 (GEO beginner onboarding guide & progressive disclosure, plain-language Chinese copy, manual draft creation & publish-flow safeguards, mobile 3×2 stage grid, and refreshed preview screenshots) and PR #106 (stage drawer report link `#pjStageRail` fix)

</details>

> **Contents**: [Quick Install (v0.6.4)](#quick-install-v064) · [3-Minute Getting Started](#3-minute-getting-started) · [Core Capabilities & 6-Stage GEO Workflow](#core-capabilities--6-stage-geo-workflow) · [Screenshots](#screenshots) · [Capabilities & Boundaries](#capabilities--boundaries) · [Yanji vs. GEOFlow](#yanji-vs-geoflow) · [Channel Support](#channel-support) · [FAQ](#frequently-asked-questions-faq) · [Verified vs. Unverified](#verified-vs-unverified) · [License & Attribution](#license-attribution--branding)

---

## Quick Install (v0.6.4)

**Pick your install path in 10 seconds (standard Windows 10/11 x64 and Apple Silicon Mac require no Docker, PHP, Python, or Node):**

- **Fastest (direct GitHub access)**: Use **Option 1: One-Line No-Docker Portable Install** below.
- **Slow or unstable GitHub access**: Expand the **Offline 3-File Local Install** steps inside Option 1 (or see [PORTABLE.md](PORTABLE.md)).
- **Installing via an AI assistant (WorkBuddy / Claude Code / Cursor)**: Copy the full prompt in **Option 2** so the agent stays on the portable path instead of setting up Docker/PHP or running inside a cloud sandbox.
- **Server deployment / PostgreSQL / Intel Mac**: Use **Option 3: Docker Self-Hosting**.

Platform packages, checksums, corresponding source/relink kits, and Docker image details are on [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4). See [CHANGELOG.md](CHANGELOG.md).

### Option 1: One-Line No-Docker Portable Install (Recommended)

Requires no pre-installed Docker, PHP, or Python. The bootstrapper enforces HTTPS (including redirects), verifies the pinned `SHA256SUMS` digest (`bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`) and every file inside the archive, and provides a local `yanji` / `yanji.cmd` CLI (`start`, `stop`, `status`, `doctor`, `backup`, `restore`, `upgrade`).

**Windows 10 / 11 (64-bit):** Press `Win + X` → choose **Terminal** or **Windows PowerShell** (**do not choose "Administrator" and do not use Command Prompt `cmd.exe`**), then paste and press Enter:

```powershell
irm https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.ps1 | iex
```

**macOS (Apple Silicon M1–M4) & Linux (x86_64 / ARM64):** Open **Terminal**, then paste and press Enter:

```sh
curl -fsSL https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.sh | sh
```

> Installation displays download, integrity-check, initialization, and service-start progress. Initial readiness may take about a minute. Fresh portable instances need no email or password; matching installed versions start immediately without re-downloading, and older installed versions automatically back up and upgrade in place. Once running, open `http://127.0.0.1:8000` directly in your local browser (configure `127.0.0.1` to bypass any local proxy), double-click the desktop shortcut, or run `yanji open`. Intel Mac (`macos-x64`) requires Docker below.

<details>
<summary><strong>Offline 3-File Local Install (Step-by-Step, Beginner-Safe)</strong></summary>

1. Download the **3 matching files** for your OS from [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4) into the **same folder** (e.g., `Downloads`). **Do not manually unzip the archive, and do not rename the files** (if your browser renamed `SHA256SUMS` to `SHA256SUMS (1)` or `SHA256SUMS.txt`, rename it back to `SHA256SUMS`):
   - **Windows 10/11 x64**: `SHA256SUMS` + `install-local.ps1` + `yanji-windows-x86_64.zip` (do not use GitHub's `Code → Download ZIP` source archive)
   - **macOS Apple Silicon (M1–M4)**: `SHA256SUMS` + `install-local.sh` + `yanji-macos-arm64.tar.gz`
   - **Linux**: `SHA256SUMS` + `install-local.sh` + `yanji-linux-x86_64.tar.gz` (or `yanji-linux-aarch64.tar.gz`)
2. **Windows (avoid Administrator PowerShell defaulting to `C:\Windows\system32>`)**:
   - Open the folder containing those 3 files → click the **top address bar** → type `powershell` and press **Enter** (verify the prompt shows your folder path, not `C:\Windows\system32>`), then run:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\install-local.ps1 -Manifest .\SHA256SUMS -ManifestSha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

   - If all 3 files are in your default `Downloads` folder, you can paste both lines together:

```powershell
cd "$HOME\Downloads"
powershell -NoProfile -ExecutionPolicy Bypass -File .\install-local.ps1 -Manifest .\SHA256SUMS -ManifestSha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

3. **macOS Apple Silicon & Linux**: Open Terminal in that folder and run (first line clears browser quarantine on macOS):

```sh
cd ~/Downloads && xattr -dr com.apple.quarantine ./SHA256SUMS ./install-local.sh ./yanji-macos-arm64.tar.gz 2>/dev/null || true
sh ./install-local.sh --manifest ./SHA256SUMS --manifest-sha256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86
```

See [PORTABLE.md](PORTABLE.md) for custom directories and daily CLI commands.

</details>

> **Portable access:** Single-user portable instances bind strictly to `127.0.0.1` and establish or reuse the owner session via same-origin loopback checks plus Cookie+Token binding. Existing account-based instances and explicit account credentials keep their original sign-in flow. The maintainer confirmed candidate installation, update, passwordless access, local Magpie service detection, and model listing on Apple Silicon Mac. Magpie activation and real inference in this new flow remain untested.

### Option 2: Install via an AI Assistant (WorkBuddy / Claude Code / Cursor) or Repo Root Entry

- **Copy this full prompt to your AI assistant (far more reliable than pasting a bare URL):**

```text
Install Yanji v0.6.4 (no-Docker portable edition) on my local machine (repo: https://github.com/Mellowing-Potato/yanji-geo-saas).
Follow these rules strictly:
1. Confirm you are executing on my actual local machine (not a cloud container or remote sandbox). If you only have a remote sandbox, tell me immediately instead of pretending to install.
2. Do NOT install Docker, PHP, Composer, Node.js, or Python; do NOT git clone the repo to build from source; do NOT manually unzip portable archives; do NOT manually edit .env, current-release.txt, or run/control.json.
3. Run the official no-Docker one-line installer for my OS (on Windows use a regular non-admin PowerShell):
   - Windows x64: irm https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.ps1 | iex
   - macOS (Apple Silicon) / Linux: curl -fsSL https://github.com/Mellowing-Potato/yanji-geo-saas/releases/download/v0.6.4/get-yanji.sh | sh
4. If GitHub downloads time out or I already downloaded the 3 offline files (SHA256SUMS, install-local script, platform archive), cd into that exact folder first, verify all 3 files exist without extra (1)/.txt suffixes and remain zipped, then run the verified local installer from docs/INSTALL-AGENT.md with SHA-256 bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86.
5. If Windows reports "Access is denied.", tell me to allow %LOCALAPPDATA%\Yanji\program in antivirus/Defender and run the installer in a regular local PowerShell instead of modifying instance files inside a sandbox.
6. After confirming services are ready, tell me to open http://127.0.0.1:8000 in my system browser to verify the workbench.
```

> **Note for AI Agents:** When asked to install, start, or update Yanji, follow [AGENTS.md](AGENTS.md) and [docs/INSTALL-AGENT.md](docs/INSTALL-AGENT.md): use the no-Docker portable release installer above or run root `.\install.ps1` (Windows) / `sh install.sh` (macOS/Linux) without setting up Docker, PHP, or Node dev environments.

- **From a cloned repository:** Double-click `install.cmd` / run `.\install.ps1` on Windows, or run `sh install.sh` on macOS/Linux (pass `--docker` for Docker). Matching installed releases open immediately without re-downloading; older installed releases automatically back up and upgrade in place while preserving all projects, database records, and encrypted API keys.

### Option 3: Docker Self-Hosting (Servers, PostgreSQL, or Intel Mac Only)

Standard Windows and Apple Silicon Mac users should use Option 1 above. Best for server deployments, PostgreSQL + `pgvector`, or Intel Mac. Ensure Docker is running, then clone the repository and run the installer inside the project directory:

```bash
git clone https://github.com/Mellowing-Potato/yanji-geo-saas.git yanji
cd yanji
bash scripts/install.sh
```

The script creates the initial admin interactively and starts `web`, `worker`, `scheduler`, and `postgres` containers. See [INSTALL.md](INSTALL.md) and [v0.6.4 Release](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4) for image, backup/restore, upgrade, and proxy DNS guidance.

<details>
<summary><strong>Common Install & Startup Troubleshooting</strong></summary>

| Symptom | Likely Cause | Fix |
| --- | --- | --- |
| `.\install-local.ps1` not found (prompt shows `PS C:\Windows\system32>`) | Opened Administrator PowerShell or not inside the folder holding the 3 files | Close that window; open the folder with the 3 files, click its top address bar, type `powershell` + Enter, and run the command there |
| `'irm' is not recognized` | Opened Command Prompt (`cmd.exe`) instead of PowerShell | Press `Win + X` and open regular **Terminal** / **Windows PowerShell** |
| Missing `SHA256SUMS` / platform package / checksum mismatch | Missing file, wrong OS archive, manually unzipped archive, or browser renamed file to `SHA256SUMS (1)` / `.txt` | Keep all 3 matching files in one folder, un-extracted, with exact original names |
| Windows `Access is denied.` | Antivirus, Windows Defender, or agent sandbox blocked the unsigned portable binary | Allow `%LOCALAPPDATA%\Yanji\program` in security software and run the installer in a regular local PowerShell |
| `http://127.0.0.1:8000` returns `403` or fails to load | Local proxy intercepted loopback `127.0.0.1` | Configure your proxy to bypass `127.0.0.1` |
| Model/fetch error mentions `198.18.x.x` Fake-IP | Proxy TUN Fake-IP mode blocked by outbound security guard | Disable proxy TUN Fake-IP or add relevant domains to direct rules (starting in `v0.6.3`, desktop-only `mode=desktop` automatically supports built-in official model presets, official visibility monitoring hosts, and official publishing platforms over HTTPS:443; Docker, multi-tenant, and non-built-in websites still require bypassing Fake-IP) |
| macOS blocks unsigned binary ("damaged" / "unverified developer") | Browser quarantine attribute on manually downloaded archive | Run `xattr -dr com.apple.quarantine ./` in the download folder before installing |

</details>

---

## 3-Minute Getting Started

Portable installation opens the workbench automatically; while running, open `http://127.0.0.1:8000` directly in your local browser, or use the desktop shortcut / `yanji open` to start services and enter. Docker (default `http://localhost:8000`) and account-based instances still require the initial admin sign-in. Then configure:

1. **Configure a Text Model (Required)**: Enter your provider model name, Base URL and API Key, test and save. Alternatively, start local [Magpie](https://github.com/yetone/magpie), click “Connect local Magpie” in the single-user portable instance, choose a catalog model, save, and explicitly select it for text. Vision is configured separately and requires an image-capable model; direct provider settings are preserved.
2. **Configure Optional Models as Needed**:
   - **Knowledge Base (RAG)**: Configure a **1024-dimensional** embedding model.
   - **Image / Scanned PDF Recognition**: Configure an optional vision model.
   - **Doubao AI Visibility Monitoring**: Configure a Volcengine Ark model and API Key with web search (`web_search`) enabled in your Ark console.
3. **Create a Project & Import Brand Materials**: Create a client or brand project and import documents, plain text, or URLs into the knowledge base.
4. **Run GEO Skills & Review Outputs**: Execute skills across the 6-stage workbench, manually review outputs, download Markdown / HTML / DOCX / PDF reports, or sync drafts via the browser assistant.
5. **Monitor Doubao Visibility & Iterate**: Run web-search visibility queries, inspect answers, search terms, and citations, and refine content in the next iteration.

All model and search fees are billed directly by your chosen providers. Yanji stores keys encrypted per workspace and never fabricates mock results when a model is unconfigured.

---

## Core Capabilities & 6-Stage GEO Workflow

While classic SEO tools optimize for keyword rankings in traditional search engines, Yanji focuses on end-to-end **Generative Engine Optimization (GEO / AI SEO / LLM Visibility)** delivery across client projects:

- **No-Docker Portable Install + Docker Self-Hosting**: `v0.1.0` ships self-contained portable packages (custom AGPL-free FrankenPHP + PHP 8.5.13 + bundled Python 3.12.16 + open-source CJK fonts) for **macOS Apple Silicon**, **Windows 10/11 x64**, and **Linux (x86_64 / ARM64)**, startable in one command without Docker, PHP, or Python installed. Full Docker Compose deployment is retained alongside it.
- **Bring Your Own Key (BYOK) & Optional Local Magpie**: Configure text, vision, 1024-dim embedding, and Doubao web-search monitoring models independently per workspace with encrypted key storage. No paid tiers, no billing markup, and no centralized gateway. Unknown-outcome model calls are never auto-retried, preventing duplicate API spend.
- **Multi-Project Client Delivery & Workspace Isolation**: Each account owns a strictly isolated workspace supporting multiple client/brand projects. Platform administrators cannot read other users' workspaces, and private reports are protected by static HTTP 404 guardrails.
- **11 Verified GEO Skills & Multi-Format Report Rendering**: Integrates pinned [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills) covering intent mining, brand GEO audits, execution roadmaps, structured content generation, and title optimization, with out-of-the-box Markdown, HTML, DOCX rendering (including WOFF2 font subsetting) and ReportLab PDF export for supported skills.
- **Multi-Engine AI Search Visibility & Client Periodic Delivery (`v0.2.0`)**: Builds on Volcengine Ark (Doubao) web-search monitoring with immutable fixed question sets & comparable sampling, competitor Share of Voice (SOV) & dual-column citation mining, Alibaba Bailian (DashScope) & OpenAI official Responses `web_search` adapters with side-by-side comparison (no synthetic cross-engine composite score), read-only client site GEO technical audits, and immutable HTML/CSV/JSON client periodic reports (verified via offline contract fixtures, dual-DB CI, and four-platform release packaging; live paid API calls and manual desktop GUI walkthroughs remain unverified).
- **Domestic Open-Source Publishing Loop, Browser Draft Assistant `0.7.0` & Dogfooding UX Upgrade (`v0.5.0` released)**: Builds on the `v0.4.x` GEO operations loop, custom branding/logos, Stone-White & Deep-Pine delivery craft, and shell-less `yanji:scheduler` with per-platform one-click copy (`PUB-01b`, WeChat inline HTML / generic rich text / native Markdown with bare-URL CJK punctuation spacing), the unified `0.7.0` browser draft assistant (`PUB-01c`/`PUB-02`/`PUB-03`, `storage`-only permission, draft-only without auto-publishing), user-confirmed public URL backfill automatically wired into GEO-08 drift verification and GEO-08B backlink funnels (`PUB-04`), and 17 end-to-end live dogfooding UX improvements.

### 6-Stage GEO Project Workflow

| Stage | Objective | Included Capabilities / Verified Bundled Skills |
| --- | --- | --- |
| 1. Intent Research | Organize brand facts and mine AI search user intents | Project materials, 1024-dim vector knowledge base (with workspace purge & generational shadow reindex), `yao-geo-intent-miner` |
| 2. Strategy & Audit | Assess brand GEO readiness and build an action plan | `yao-geo-panorama-audit`, `yao-geo-execution-roadmap`, `yao-geo-tracking`, read-only client site GEO technical audits |
| 3. Content Production | Generate and refine structured content & reports for AI retrieval | `yao-geo-explainer-builder`, `yao-geo-ranking-article-builder`, `yao-geo-content-refiner`, `yao-geo-title-optimizer`, `yao-geo-page-blueprint`, `yao-geo-brand-graph`, `yao-geo-knowledge-base-builder` |
| 4. Channel Distribution | Separate drafts from verified public URLs | Per-platform one-click copy, instance-bound browser draft assistant `0.7.0` (Zhihu plain-text and Juejin flow live-tested; remaining domestic adapters experimental/pending real accounts), user-confirmed public URL backfill & publish tickets |
| 5. AI Visibility Monitoring | Track AI web-search answers, retrieval vs. inline citations, and usage | Multi-engine AI visibility monitoring (Doubao + DashScope + Tencent Hunyuan + Baidu Qianfan + Zhipu BigModel + Moonshot Kimi + OpenAI, 7 official side-by-side adapters), fixed-cohort sampling, competitor SOV & dual-column citation mining |
| 6. Iteration | Review failed outputs, refine assets, and deliver periodic client reports | Failed-output retention, content refinement, task recovery, immutable client periodic reports (HTML/CSV/JSON) |

### Who It Is For

- **GEO Agencies & Freelance Consultants**: Manage separate client brands, knowledge bases, deliverable reports, draft status, and visibility logs in one project workbench.
- **Brand Marketing & Content Teams**: Self-host an AI search optimization workbench so brand materials and API credentials stay on your own machine or infrastructure.
- **Privacy- and Cost-Conscious Teams**: Apache-2.0 open-source codebase with BYOK direct provider connections and zero SaaS lock-in.

---

## Screenshots

The screenshots below use **local preview sample project data** to illustrate the current workbench and AI search visibility monitoring UI (not live customer data or paid-model inference proof):

<p align="center">
  <img src="docs/images/project-workbench.png" alt="Yanji GEO-SaaS project workbench showing the 6-stage GEO workflow, tasks, and activity feed (sample data)" width="1000" />
</p>

<details>
<summary><strong>Expand Doubao AI search visibility monitoring screenshot (sample data)</strong></summary>

<p align="center">
  <img src="docs/images/doubao-monitoring.png" alt="Doubao web-search visibility monitoring run details showing AI answer, search terms, references, and model usage (sample data)" width="1000" />
</p>

</details>

---

## Capabilities & Boundaries

| Module | Current Scope & Boundaries |
| --- | --- |
| Projects & Materials | Organize brand documents, knowledge items, articles, revisions, and assets per project |
| GEO Skills & Reports | Intent research, panorama audits, roadmaps, and content drafting; downloadable reports require human review |
| GEO Readiness, Grounding & Publish Meta | Zero-model-cost deterministic Article GEO Readiness audits (4 dimensions, paragraph direct-answer cap, 8 evidence blocks & version diffs), project content entity profiles & active Brand Fact Card grounding across writing prompts (isolated from visibility config hashes), claim-protected Quick Polish (unknown outcomes frozen without auto-retry; applying to published articles reverts to `draft`) vs. non-charging Deep Refine prefill, in-project title cannibalization checks, and independent-site Schema.org JSON-LD `@graph` export (`v0.6.0` dual-DB CI passed; isolated macOS Apple Silicon live walkthroughs verified both local Magpie and post-`v0.6.0` source-branch third-party direct Quick Polish; manual Windows/Linux desktop walkthroughs and carried-over items pending) |
| 1024-Dim Knowledge Base | Material ingestion, 1024-dim vector indexing, and retrieval; `v0.2.0` supports confirmation-gated workspace purge (`R6`) and generational shadow reindex with atomic cutover (`R5`) |
| AI Visibility Monitoring | Supports 7 official web-search adapters side-by-side (Volcengine Ark Doubao, Alibaba Bailian DashScope, Tencent Hunyuan, Baidu Qianfan ERNIE, Zhipu BigModel, Moonshot Kimi, and OpenAI; `composite_score === null`) with fixed question cohorts, competitor SOV & dual-column citation mining (Doubao & DashScope live-tested; remaining 5 engines verified via offline contracts & dual-DB CI with live paid calls pending) |
| Site Audits & Periodic Reports | `v0.2.0` adds zero-model-cost read-only client site GEO audits (`robots`/indexability/JSON-LD/`llms.txt` draft) and immutable private HTML/CSV/JSON client periodic reports (live site crawling & desktop GUI unverified) |
| Publish Management | Strictly distinguishes drafts, platform drafts, and verified public URLs; `v0.5.0` adds per-platform one-click copy, browser draft assistant `0.7.0` (experimental domestic adapters), and user-confirmed public URL backfill wired into GEO-08/08B, never marking an item "published" without a real public URL |
| Usage & Fault Tolerance | Tracks call counts, tokens, latency, and succeeded/failed/unknown states; unknown-outcome calls are never auto-retried |
| Analytics & Queue Health | Retains project/crawler analytics panels and platform queue health entry points where project data or permissions exist |

- **Workspace Isolation**: Each account gets one private workspace and can manage multiple client projects inside it. **Neither agencies nor platform administrators can view other accounts' workspaces; shared multi-user workspaces are not provided.**
- **Embedding Model Consistency & Non-Destructive Switching**: Vector embeddings are keyed by `provider + model name` and never mix generations. `v0.2.0` supports confirmation-gated workspace material purge (`R6`) and background generational shadow reindex with atomic cutover (`R5`, preserving materials and the previous model until cutover completes, pausing on unknown outcomes without auto-retry; live paid embedding API & manual desktop GUI checks remain unverified).
- **Output Quality Checks**: Model outputs are not guaranteed to pass quality checks. In testing, an explainer long-form draft that failed length/evidence checks was retained as failed rather than marked deliverable; title optimization passed and exported DOCX. Scores are model heuristics, not guarantees of CTR, rankings, or commercial outcomes.

---

## Yanji vs. GEOFlow

**Attribution & Independent Evolution**: Yanji originally ported and adapted selected code and capabilities from historical Apache-2.0 releases of Yao Jingang's [GEOFlow](https://github.com/yaojingang/GEOFlow) and integrates pinned MIT-licensed skills, methods, and report assets from [yao-geo-skills](https://github.com/yaojingang/yao-geo-skills). Thank you to Yao Jingang and upstream contributors. **Yanji has frozen that early Apache-2.0 historical baseline and now evolves completely independently around client project delivery, without tracking or porting newer upstream GEOFlow code.**

- **Yanji GEO-SaaS** centers on **client project delivery**: organizing materials, 6-stage GEO workflows, skill reports, drafts, AI visibility and crawler analytics, queue health, WordPress/HTTP/manual publishing, and the browser draft assistant per project, with no-Docker portable packages and an **Apache-2.0** license (theme pack generation, public lead forms, legacy target-site Agent packages, and hosted reading/sitemap previews have been retired).
- **GEOFlow** focuses on **continuous corporate website and multi-site content operations**: combining multi-site publishing, managed sites, target-site Agents, theme packs, lead forms, `llms.txt` / sitemap tooling, editorial task assignments, and team review workflows.

**Baseline**: Yanji's scope reflects the current project workbench (for formal release verification status, see the `v0.1.0`–`v0.6.0` records below), while GEOFlow remains pinned to the historical GEOFlow 3.2.1 snapshot at commit [`6976eec`](https://github.com/yaojingang/GEOFlow/tree/6976eec849cc8be7829f15723c600b111552d99c) checked on 2026-11-14 without further upstream tracking. See [README.md](README.md#言及与-geoflow-的区别) for the full 22-row comparison table, [licenses/ported-files.json](licenses/ported-files.json), and [NOTICE](NOTICE) for file-level provenance. No comparative benchmark of performance, generation quality, or GEO effectiveness has been performed.

---

## Channel Support

`v0.5.0` ships **16 built-in media platforms + custom platforms + 2 direct website channels**. The browser extension (`0.7.0`, requesting only the `storage` permission) is downloaded from your own instance, trusts only that configured origin, keeps cookies/passwords locally, **saves drafts without ever clicking publish**, and only backfills a verified public URL after your explicit confirmation:

| Category | Platforms | Capabilities & Verification Status |
| --- | --- | --- |
| Live-Tested (Drafts / Backfill) | **Zhihu Articles**, **Juejin** | Zhihu articles verified for plain-text draft sync; Juejin live-tested on macOS Chrome for native Markdown one-click copy, fresh-draft auto-green readback, manual publish, extension public URL backfill (`PUB-04`), and `GEO-08` read-only baseline crawl (includes post-`v0.6.0` source-branch CodeMirror/autosave & desktop TUN Fake-IP fixes, pending next release) |
| Domestic Graphic Channels (Experimental) | **WeChat Official Account**, **Toutiao**, **Baijiahao**, **Sohu**, **NetEase** | Per-platform one-click copy (WeChat inline HTML; Toutiao/Baijiahao/Sohu/NetEase generic rich text), experimental browser draft adapters (WeChat coexists with official draft API), and strict public URL validation/backfill; automated tests pass, live real-account verification pending |
| Tech & Vertical Communities (Experimental) | **CSDN**, **Tencent Cloud Developer**, **Zhihu Answers**, **Xiaohongshu Notes**, **Weibo Articles** | Native Markdown one-click copy & experimental draft adapters for CSDN/Tencent Cloud, draft prefill for Zhihu answers & Xiaohongshu notes, plain-text draft sync for Weibo articles, and public URL validation; automated tests pass, live real-account & Weibo image-transfer verification pending |
| Registry & Backlink Tracking | **Douyin**, **Bilibili**, **Reddit**, **X (Twitter)**, **LinkedIn**, **Custom Platform** | Account registry, publish tickets, content copy, and public URL logging wired into GEO-08B backlink funnels and GEO-08 drift verification (custom platform supports any self-hosted or niche vertical site; does not imply auto-publishing) |
| Direct Website Channels | **WordPress**, **Generic HTTP Endpoint** | Built-in REST / HTTP website interfaces (WordPress also generates a crawler-analytics beacon plugin); requires site credentials, real remote publishing not yet verified |

See [browser-extension/README.md](browser-extension/README.md) for extension packaging and security details.

### AI Platform & Crawler Coverage

- **Automated Web-Search Visibility Monitoring (7 official APIs, BYOK)**: **Volcengine Ark (Doubao)** and **Alibaba Bailian (DashScope / Qwen)** have both been live-tested with real web-search calls; **Tencent Hunyuan**, **Baidu Qianfan / ERNIE**, **Zhipu BigModel**, **Moonshot Kimi**, and **OpenAI / ChatGPT** pass offline contract & automated CI tests (live paid API calls pending for those 5 engines). DeepSeek and Perplexity do not currently have automated monitoring APIs integrated and can be spot-checked manually against the same fixed question set.
- **AI Search Indexing & Citation Scope**: Once structured articles, Brand Fact Card facts, and FAQs produced in Yanji are published to client websites and the open public media platforms above, any web-connected AI search engine (Doubao, Qwen, DeepSeek, Yuanbao, Kimi, ERNIE Bot, ChatGPT Search, Perplexity, Google AI Overviews, etc.) can crawl and cite them; Yanji never promises rankings or guaranteed citations.
- **Site Audits & AI Crawler Analytics**: Read-only `robots.txt` audits separate search retrieval crawlers (`Bytespider`, `OAI-SearchBot`, `PerplexityBot`, `Googlebot`) from model training crawlers (`GPTBot`, `ClaudeBot`, `Google-Extended`); crawler traffic analytics recognizes `Bytespider`, `GPTBot / ChatGPT-User / OAI-SearchBot`, `ClaudeBot / Claude-SearchBot`, `PerplexityBot`, `Google-Extended / GoogleOther`, `Applebot-Extended`, `PetalBot`, `Meta-ExternalAgent`, `Amazonbot`, `Cohere`, `YouBot`, `DuckAssistBot`, and classic search bots (Baidu, Sogou, 360, Bing, Google).

---

## Frequently Asked Questions (FAQ)

### 1. Is Yanji free and open source? Are there paid plans or API markups?
Yes. Yanji is licensed under [Apache-2.0](LICENSE) and fully self-hosted. It includes no paid plans, billing gates, or hosted proxy: you supply your own provider API keys (BYOK) and pay your chosen AI providers directly.

### 2. Do I need Docker to run Yanji? Which operating systems are supported?
No. Starting with `v0.1.0`, Yanji ships **no-Docker portable packages** for **macOS Apple Silicon (M1–M4)**, **Windows 10/11 x64**, **Linux x86_64**, and **Linux ARM64**, bundling standalone PHP 8.5.13, AGPL-free FrankenPHP, Python 3.12.16, and open-source report fonts. Docker Compose remains available for servers, PostgreSQL/`pgvector`, and **Intel Mac**.

### 3. Which AI models and search monitoring engines are supported?
Text, vision, AI image generation, and 1024-dim embedding models connect directly to compatible API providers; text, vision, image generation, and discovered 1024-dim embedding models can also connect to local [Magpie](https://github.com/yetone/magpie). AI search visibility monitoring supports multi-connection management with 7 official web-search adapters: **Volcengine Ark (Doubao)**, **Alibaba Bailian (DashScope)**, **Tencent Hunyuan**, **Baidu Qianfan (ERNIE)**, **Zhipu BigModel**, **Moonshot Kimi**, and **OpenAI** (each requiring web search enabled on your provider account; Doubao and DashScope are live-verified while the other 5 pass offline contract & CI tests with live paid API verification pending).

### 4. Is client data isolated when running multiple GEO projects?
Yes. Each account operates inside a strictly isolated workspace; other users and platform administrators cannot view workspace data or encrypted API keys, and private report files are blocked from public static serving (HTTP 404).

### 5. Why does the browser assistant save drafts instead of auto-publishing?
To protect account security and editorial control: platform cookies remain inside your local browser, drafts are reviewed and published by you, and Yanji never records an article as "published" without a real public URL.

### 6. How does Yanji differ from traditional SEO software?
Traditional SEO tools target classic keyword rankings and backlinks. Yanji targets **Generative Engine Optimization (GEO)**: structuring brand knowledge, mining AI search intents, generating auditable evidence-backed content/reports, and monitoring real AI web-search answers and reference sources across a 6-stage project workflow.

---

## Verified vs. Unverified

Current formal release: **`v0.6.4`** (2026-12-26, build source `c6661bb2b129c877b3c68b06c085f4ae0a4f07eb`, unified `SHA256SUMS` digest `bde6b668ccf28e67440b3bea9aa212fb1d553cd150ecbdff482c3cc5a6f03b86`):

| Area | `v0.6.4` Status |
| --- | --- |
| **Automated CI & Four-Platform Release** | All 14/14 jobs in [release workflow #51897406450](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450) passed after 1 rerun-failed attempt (attempt 1 passed all 9 test, portable packaging, and dual-architecture image jobs on the first run while `Merge SHA256SUMS, Generate Bootstrappers & Publish GitHub Release` exited during the publish verification step; attempt 2 published in 5m05s and passed all 4 public-entry checks): dual-architecture SQLite + PostgreSQL + full `npm run test:js`, dependency audits, four native portable cold installs, native dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576198), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576174), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576217), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51897406450/job/160473576241)) |
| **Independently Verified (Assets & Live Dogfooding)** | Independent download verification confirmed `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh` (9,978 bytes), `install-local.ps1` (22,110 bytes), all 17 `v0.6.4` assets, and preservation of all 17 historical `v0.6.3` assets; PR #105 (`bb32cef`) and PR #106 (`f08da46`) each passed 6/6 cloud CI checks before merge; isolated macOS Apple Silicon full-stack QA (`199ae1b` with live local Magpie, Volces, and DashScope keys) verified desktop auto-entry, Magpie directory probe, 1024-dim text embedding & retrieval, scanned-PDF Vision OCR, image generation, live intent-mining skill execution, manual draft creation, M1 audit, M3 quick-polish, one-click finalize, manual-publish account auto-refresh, live Doubao web-search monitoring, DashScope `search_performed=false` honest rejection gate, and `390×844` mobile stage grid |
| **Unverified / Pending** | Follow-up live browser click check for the fixed `#pjStageRail` stage drawer, live personal-machine public-entry cross-version upgrade check from `v0.6.3` to `v0.6.4`, live paid web-search API calls for Tencent Hunyuan, Baidu Qianfan, Zhipu BigModel, Moonshot Kimi, and OpenAI, live paid LLM rerun of the updated diagnosis prompt, live public website/publication crawls, and carried-over items (real-account verification for remaining `PUB-02`/`PUB-03` channels, Windows antivirus/WorkBuddy sandbox upgrades, live Feishu/DingTalk/WeCom Webhook delivery, multi-day scheduled monitoring runs, manual Linux amd64 Docker workflows, manual Windows desktop browser clicks, Intel Mac `macos-x64` portable package, Apple Developer ID notarization, and Windows EV code signing) |

<details>
<summary><strong>Expand historical release verification logs (v0.6.3 to v0.1.0)</strong></summary>

- **Historical v0.6.3 formal release (2026-12-24)**: Build source `66dcbb54dd302e6f577d42e903ae7b7b7eba8687`, unified `SHA256SUMS` digest `2b160e67e00b48ca2983a05dde5640278a18d54023d60e053f01c683aea3ce71`. All 14/14 jobs in [release workflow #51556659647](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647) passed after 1 rerun-failed attempt (attempt 1 passed 13/14 jobs while `macOS (interrupted)` timed out in the 15-minute `macos-15` runner queue with 0 steps executed; attempt 2 passed in 40s), covering dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, native dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356193), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369352930), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369355249), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51556659647/job/159369356130)), alongside independent download verification of `SHA256SUMS`, pure 7-bit ASCII `get-yanji.ps1`, `get-yanji.sh`, `install-local.sh`, `install-local.ps1`, preservation of all 17 historical `v0.6.2` assets, and isolated macOS desktop Chrome QA of PR #100–#102.

- **Historical v0.6.2 formal release (2026-12-24)**: Build source `6c15c2de318392e85df7fd58982c3cb4eb4e8ed4`, unified `SHA256SUMS` digest `1dc93e7a8217c9f07cb24d86dc72ec31ddf9c08ec49db4c81a4d62c86f34446e`. All 14/14 jobs in [release workflow #51351791776](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776) passed after 1 rerun-failed attempt (dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, native dual-architecture Docker images, 17 release assets, and all four public-entry checks: [Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205300), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205335), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205229), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/51351791776/job/159029205160)), alongside independent download verification of `SHA256SUMS`, pure 7-bit ASCII `get-yanji.ps1`, `get-yanji.sh`, `install-local.sh`, `install-local.ps1`, and preservation of all 17 historical `v0.6.0` assets.

- **Historical v0.6.0 formal release (2026-12-18)**: Build source `e7b7786717fb9379a90630cb8cfce9e179c0b5cc`, unified `SHA256SUMS` digest `9b74a442557740cc176b9816abdbec09b6b9894355e3200cfca27300fa9dbc7d`. All 12/12 jobs in [release workflow #50216533673](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673) passed on the first attempt with zero reruns (dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, dual-architecture Docker images, 17 release assets, and all four public-entry checks: [Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452687), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452723), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452688), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/50216533673/job/154887452739)), alongside independent download verification of `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1`, `get-yanji.sh`, `install-local.sh`, `install-local.ps1`, preservation of all 17 historical `v0.5.0` assets, and live local Magpie quick-polish verification on macOS Apple Silicon.

- **Historical v0.5.0 formal release (2026-12-15)**: Build source `fb8ae161ca89b763fd7d6cbd8c2c87f3c7c06fc3`, unified `SHA256SUMS` digest `97fe4e22e13f4895f9cbe9a7c1f6329cb9a3ca5883deaca919efa19d5f1c36cd`. All 12/12 jobs in [release workflow #49482553668](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668) passed on the first attempt with zero reruns: dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459396), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459367), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459450), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49482553668/job/152340459337)), alongside independent download verification of `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, preservation of all 17 historical `v0.4.3` assets, and macOS Chrome end-to-end Juejin draft/backfill + PR #86 UX verification. **Unverified / Pending**: Juejin `60d4612` follow-up re-test, non-TUN public GEO-08 crawl, remaining `PUB-02`/`PUB-03` real-account checks, and items carried over from `v0.4.3`.

- **Historical v0.4.3 formal release (2026-12-14)**: Build source `703427c6df0fbcef9772c7e907e6d5ccd3910e85`, unified `SHA256SUMS` digest `b441caa7eaf67c2996d091a0966d1c347e6d10ca0365c61a41b94ec7a0d844cc`. All 12/12 jobs in [release workflow #49220622262](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262) passed on the first attempt with zero reruns: dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304057), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303937), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433303986), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49220622262/job/151433304008)), alongside independent download verification of `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and preservation of all 17 historical `v0.4.2` assets. **Unverified / Pending**: live cross-version Windows upgrades on personal machines with antivirus/WorkBuddy sandboxes and items carried over from `v0.4.2`.

- **Historical v0.4.2 formal release (2026-12-14)**: Build source `1a6aa2243bc7e8965a28228b9d5cf8b4211541b3`, unified `SHA256SUMS` digest `eea3188972d8f54b8892feac611a5d76f28d0e16b4d0cb32634b4f350657979b`. All 12/12 jobs in [release workflow #49196857156](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156) passed (after rerunning `Verify Published Reader Installation on macOS (fresh)` once: `#151356119780` failed with `installed_services_status_failed`, rerun `#151357885734` passed): dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357885734), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887670), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887583), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/49196857156/job/151357887039)), alongside independent download verification of `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and preservation of all 17 historical `v0.4.1` assets. **Unverified / Pending**: live cross-version portable upgrade preserving custom logos, manual desktop browser & PDF viewer visual checks of the updated reading/exports/10 skill reports, live verification of the 7 domestic platform public URL formats, live OpenAI web-search calls, live Webhook delivery, multi-day scheduled monitoring, manual Linux amd64 Docker workflows, and manual Windows desktop clicks.

- **Historical v0.4.1 formal release (2026-12-12)**: Build source `833a7aec15bc523e2da42f8953b941109d1e74d1`, unified `SHA256SUMS` digest `e361f7ad7a3bad640cc347450de7455bf32f6013ec3e46611d4e8713b6032e94`. All 12/12 jobs in [release workflow #48941491854](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854) passed (after rerunning `publish` once due to a transient QEMU `linux/arm64` `npm ci` timeout): dual-architecture SQLite + PostgreSQL + full `npm run test:js`, four native portable cold installs, dual-architecture Docker images, 17 release assets, and all four public-entry checks ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734169), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734161), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734213), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48941491854/job/150560734194)). On macOS Apple Silicon isolated desktop Chrome (`1440×900`), the 9-step GEO workflow and all 9 PR #76 fixes passed, alongside independent download verification of `SHA256SUMS` (14 entries, 1,511 bytes), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and preservation of all 17 historical `v0.4.0` assets. **Unverified / Pending**: live OpenAI web-search calls, live Feishu/DingTalk/WeCom Webhook delivery, multi-day scheduled monitoring runs, manual Linux amd64 Docker workflows, and manual Windows desktop browser clicks.

- **Historical v0.4.0 formal release (2026-12-11)**: Build source `9115d395bd82a8c37a4681fc7824dbe1c67d78de`, unified `SHA256SUMS` digest `a849c014c223151ca2d009f27e8488e2b03a21e7ca36dfe999a1a150584e3950`. In [release workflow #48805360892](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892), **11 of 12 jobs passed**: dual-architecture tests/audits (2,033 SQLite tests + 553 PostgreSQL tests + full `npm run test:js`), four native portable packages and cold-install acceptance flows (including `macos-arm64`), dual-architecture Docker images, formal publication of 17 release assets, and three standard public-entry checks ([Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010344), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010325), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112010579)), alongside independent download verification of `SHA256SUMS` (14 entries), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and preservation of all 17 historical `v0.3.1` assets. **Unverified / Pending**: `Verify Published Reader Installation on macOS (fresh)` ([#150112005845](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48805360892/job/150112005845)) was cancelled in GitHub's `macos-15` public runner queue after 15 minutes without starting (zero steps executed) and remains pending rerun; live desktop browser walkthroughs across real client projects, live paid multi-engine/LLM API calls, live Feishu/DingTalk/WeCom Webhook delivery, and live public link crawling remain unverified.

- **Historical v0.3.1 formal release (2026-12-10)**: Build source `b9ad225fb121a440156802146433a3c98744e662`, unified `SHA256SUMS` digest `ae0c2462c060cabf72c285cb1546430d9b36848bcfdd2da7fb3eeac6f87281c5`. All 12 jobs in [release workflow #48345938547](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547) passed: dual-architecture tests/audits (SQLite + PostgreSQL + `npm run test:js`), four native portable packages and acceptance flows, dual-architecture Docker images, formal publication of 17 release assets, and standard public-entry checks on macOS and Windows ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408854), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408728), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408720), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48345938547/job/148476408767)), alongside independent download verification of `SHA256SUMS` (14 entries), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and `v0.3.0` historical asset preservation. On macOS Apple Silicon isolated local preview, live Magpie `qwen-image-3.0-pro` generation + drawer thumbnails, key-only Bailian auto-adaptation, live Volcengine Doubao + Alibaba Bailian `qwen3.7-plus` 3-question (6/6) side-by-side comparison with excerpt Markdown cleanup, two-round comparable Doubao retesting, and baseline-diffed offline HTML reports passed. **Unverified / Pending**: manual Windows/Linux desktop workflows, specific third-party agent UX verification, live OpenAI Responses web-search calls, and manual browser click verification of all `yanji-geo-` download buttons.

- **Historical v0.3.0 formal release (2026-12-08)**: Build source `c0a2b721db4e441ece8105fc729f472cc7dacadf`, unified `SHA256SUMS` digest `c0162aa16586ee1407bc815a039b9de2db41157d05e8af40d0b30ceffb3b9d1e`. All 12 jobs in [release workflow #48020478894](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894) passed: dual-architecture tests/audits (1,981 SQLite tests + 536 PostgreSQL tests + `npm run test:js`), four native portable packages and acceptance flows, dual-architecture Docker images, formal publication of 17 release assets, and standard public-entry checks on macOS and Windows ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469159), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469219), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469278), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/48020478894/job/147339469236)), alongside independent download verification of `SHA256SUMS` (14 entries), pure 7-bit ASCII `get-yanji.ps1` (5,752 bytes), `get-yanji.sh` (1,316 bytes), `install-local.sh`, `install-local.ps1`, and `v0.2.0` historical asset preservation. On macOS Apple Silicon local preview with live Magpie, zero-flash entry, `apply-all`, live intent-mining inference, and `b64_json` image generation were verified. **Unverified / Pending**: follow-up desktop browser visual checks for the last three UI tweaks, manual Windows/Linux desktop workflows, specific third-party agent UX verification, live paid third-party (non-Magpie) image/embedding/multi-engine API calls, and live public article crawling.

- **Historical v0.2.0 formal release (2026-11-30)**: Build source `bf0fa771ceb5eccfe365765e84570995848862e1`, unified `SHA256SUMS` digest `e0eeb519e613333ebc148987c203c2bb5d1a009552655b79191816bda2dad018`. All 12 jobs in [release workflow #46419550958](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958) passed: dual-architecture tests/audits (SQLite + PostgreSQL + `npm run test:js`), four native portable packages and acceptance flows, dual-architecture Docker images, formal publication of 17 release assets, and standard public-entry checks on macOS and Windows ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610481), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610432), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610451), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/46419550958/job/141873610514)), alongside independent download verification of `SHA256SUMS` (14 entries), pure 7-bit ASCII `get-yanji.ps1`, `get-yanji.sh`, `install-local.sh`, and `install-local.ps1`. **Unverified / Pending**: manual desktop browser & narrow-screen walkthroughs on Windows/macOS, specific third-party agent UX verification, live paid Volces/DashScope/OpenAI web-search and external embedding/LLM API calls, and live public client-site crawling.

- **Historical v0.1.3 formal release (2026-11-27)**: Build source `a9d84db7ca30c3201bc9dd872d9b70f551972866`, unified `SHA256SUMS` digest `eddbb3fc6961ae6660b92e326ad303bbe769c5a8f5afa3fb8bf2816c3d0e5fc5`. All 12 jobs in [release workflow #45850087833](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833) passed: dual-architecture tests/audits, four native portable packages and acceptance flows, dual-architecture Docker images, formal publication of 17 release assets, and standard public-entry checks on macOS and Windows ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075059), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074992), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034075043), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45850087833/job/140034074933)), alongside pure 7-bit ASCII `get-yanji.ps1` verification, cross-version auto-upgrade/rollback regressions, background daemon detachment, and UI/onboarding test suites. Public-entry CI checks do not replace manual desktop GUI verification, specific third-party agent UX verification, or live paid-model inference.

- **Historical v0.1.2 formal release (2026-11-26)**: Build source `20d57bc17f541a3064a7c61b9b65d453a939c9cc`, unified `SHA256SUMS` digest `a2e8d887efea5ad8e89c367613364b2039c34a51ce5dec720f59db8fd48984b9`. All 12 jobs in [release workflow #45768018488](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488) passed: dual-architecture tests/audits, four native portable packages and acceptance flows, dual-architecture Docker images, formal publication of 17 release assets, and standard public-entry checks on macOS and Windows ([Mac fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468654), [Mac interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468642), [Windows fresh](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468597), [Windows interrupted](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45768018488/job/139745468596)), alongside pure 7-bit ASCII `get-yanji.ps1` verification and direct loopback same-origin session/anti-CSRF/proxy checks. Public-entry CI checks do not replace manual desktop GUI verification, specific third-party agent UX verification, or live paid-model inference.

- **Historical v0.1.1 & v0.1.0 releases**:
  - `v0.1.1` same-version repair/reissue ([workflow #45737825566](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45737825566), 12/12 jobs passed, build source `6f797567dd18833412f1a6e0ff4c139129106949`; earlier Windows native entry evidence in [#45665229256](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45665229256/job/139385482871)); earlier Mac repair/reissue ([workflow #45594562303](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45594562303), 10/10 jobs passed); first publication ([workflow #45572085735](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45572085735), 8/8 jobs passed, local PHP 1,739 passed / 1 skipped / 13,032 assertions).
  - `v0.1.0` formal release ([workflow #45369285542](https://github.com/Mellowing-Potato/yanji-geo-saas/actions/runs/45369285542), 8/8 jobs passed, [GitHub Release v0.1.0](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.1.0)): verified all four portable platforms (`macos-arm64`, `windows-x86_64`, `linux-x86_64`, `linux-aarch64`), 11-skill render matrix, static 404 guardrail, 501-job rotation, timeout handoff, backup/restore, tamper rejection, UI flows, and local Magpie loopback text/vision verification (see [CONTRIBUTING.md](CONTRIBUTING.md) for local test commands).

</details>

---

## License, Attribution & Branding

Yanji source code is licensed under [Apache-2.0](LICENSE). Third-party code, dependencies, fonts and skills retain their licenses; see [NOTICE](NOTICE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md). Corresponding source and relink kits for portable runtimes are distributed with [GitHub Release v0.6.4](https://github.com/Mellowing-Potato/yanji-geo-saas/releases/tag/v0.6.4).

Retained GEOFlow-derived code originates from Apache-2.0 historical commits `7a8f6ff2643222cadbfb9b2bbb4252284df6ea72` and v2.3.0 (`97119662325b1d6d88ff6a3f390567bcfa91eedd`), and pinned `yao-geo-skills` assets come from commit `136eb92c90946ea56ec63f912d5025bcbc884f39` (MIT). Yanji has frozen this early Apache-2.0 historical baseline and evolves completely independently without tracking or porting newer upstream code; retained derived files and immutable historical migrations continue to preserve their original copyright, license, and modification notices.

Apache-2.0 does not grant trademark rights. Third-party operators deploying Yanji must not present their instance as an official service and remain solely responsible for compliance, privacy notices, and instance security.

---

## Community & Support

- Bug reports & feature requests: [GitHub Issues](https://github.com/Mellowing-Potato/yanji-geo-saas/issues)
- Contributing & local test commands: [CONTRIBUTING.md](CONTRIBUTING.md)
- Private security vulnerability reporting: [SECURITY.md](SECURITY.md)
- Changelog & roadmap: [CHANGELOG.md](CHANGELOG.md) · [docs/roadmap.md](docs/roadmap.md)

Undelivered roadmap items are not availability commitments.
