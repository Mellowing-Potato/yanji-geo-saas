<section class="workspace-view project-workspace is-active md-app" id="projectWorkspacePanel" data-workspace-view="projects">
            <section class="md-panel project-directory" id="projectDirectoryPanel" hidden>
                <div class="project-directory-heading"><div><h2 tabindex="-1" id="projectDirectoryTitle">项目管理</h2><p>选择项目进入工作台，或在卡片上直接设置、删除单个项目。</p></div><button type="button" class="md-btn md-btn--primary" id="directoryNewProject">新建项目</button></div>
                <label for="directoryProjectSearch">搜索项目</label><input type="search" class="md-input" id="directoryProjectSearch" placeholder="项目名称或品牌">
                <p class="md-status" id="projectDirectoryMessage" role="status" aria-live="polite"></p>
                <div class="project-directory-list" id="directoryProjectList"></div>
            </section>
            <section class="project-trash-page" id="projectTrashSection" hidden aria-labelledby="projectTrashTitle">
                <div class="project-directory-heading"><div><h2 tabindex="-1" id="projectTrashTitle">回收站</h2><p>查看已删除的项目和文章；到期但尚未清理的内容也会保留在列表中。</p></div><button type="button" class="md-btn md-btn--secondary" id="projectTrashRefresh">刷新</button></div>
                <p class="project-trash-note">项目和文章保留 <b id="projectTrashRetention">7</b> 天。恢复项目会找回其本地内容和自动化任务；文章会回到删除前的状态。已撤回的外站内容需要重新发布。</p>
                <div class="project-trash-list" id="projectTrashList"><p class="muted">正在读取回收站…</p></div>
                <p class="md-status" id="projectTrashMessage" role="status" aria-live="polite"></p>
            </section>
            <p class="md-status" id="projectDetailMessage"></p>
            <div class="workspace-grid project-detail-grid" id="projectEditorViews">
                <section class="md-panel create-panel" id="createProjectPanel">
                    <div class="pj-sheet">
                        <section class="onboarding-guide" id="onboardingGuide" aria-label="首次使用指引">
                            <div class="onboarding-guide-head">
                                <div>
                                    <p class="md-eyebrow md-eyebrow--lead">快速上手</p>
                                    <h2>3 步开启首次 AI 搜索诊断</h2>
                                    <p class="onboarding-lead">让豆包、通义千问、DeepSeek 等 AI 搜索在回答客户选型提问时，优先看见并准确推荐你的品牌。</p>
                                </div>
                                <span class="md-badge md-badge--neutral" id="onboardingModelBadge">检查模型状态…</span>
                            </div>
                            <ol class="onboarding-steps">
                                <li class="onboarding-step" id="onboardingStepModel" data-step-state="current">
                                    <span class="onboarding-step-ix" aria-hidden="true">01</span>
                                    <div class="onboarding-step-body">
                                        <strong>配置文本模型</strong>
                                        <p id="onboardingModelCopy">先填自己的 API Key 或连接本机 Magpie，配好文本模型即可驱动诊断与写作。</p>
                                        <button class="md-btn md-btn--primary md-btn--sm" id="onboardingGoModels" type="button" data-open-workspace-view="aikeys">去配置文本模型</button>
                                    </div>
                                </li>
                                <li class="onboarding-step" id="onboardingStepProject" data-step-state="todo">
                                    <span class="onboarding-step-ix" aria-hidden="true">02</span>
                                    <div class="onboarding-step-body">
                                        <strong>建立第一个项目</strong>
                                        <p>填项目名、品牌与一句话简介就能创建，关键词和竞品可在建好后由 AI 推荐。</p>
                                    </div>
                                </li>
                                <li class="onboarding-step" id="onboardingStepSkill" data-step-state="todo">
                                    <span class="onboarding-step-ix" aria-hidden="true">03</span>
                                    <div class="onboarding-step-body">
                                        <strong>运行首个 GEO 技能</strong>
                                        <p>执行意图挖掘或综合诊断，生成可导出的 Markdown / HTML / DOCX 报告。</p>
                                    </div>
                                </li>
                            </ol>
                        </section>
                        <div class="pj-lead pj-lead-fresh">
                            <p class="md-eyebrow md-eyebrow--lead">第 2 步</p>
                            <h2>建立你的第一个项目</h2>
                            <p>先填基础信息即可创建，之后的诊断、写作和监测都会自动带上这份项目档案。</p>
                        </div>
                        <div class="pj-lead pj-lead-new">
                            <p class="md-eyebrow md-eyebrow--lead">新建项目</p>
                            <h2>填一张项目档案</h2>
                            <p>先填基础信息即可创建；关键词、竞品与优化方向可在建好后去「项目设置」补充或让 AI 推荐。</p>
                        </div>
                        <div class="stage-rail pj-create-rail rail-ghost" id="pjCreateRail" aria-hidden="true" hidden>
                            <div class="stage-node"><i></i><b>研究</b></div>
                            <div class="stage-node"><i></i><b>策略</b></div>
                            <div class="stage-node"><i></i><b>内容</b></div>
                            <div class="stage-node"><i></i><b>发布</b></div>
                            <div class="stage-node"><i></i><b>监测</b></div>
                            <div class="stage-node"><i></i><b>迭代</b></div>
                        </div>
                        <div class="rail-caption" id="pjCreateRailCaption" hidden>创建后，项目会沿这条工作流推进</div>
<form class="pj-formbody" id="createProjectForm">
                            <div class="md-legend pj-legend">基础信息<small>只需填写项目名称就能创建，其余信息随时可补。</small></div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-name">项目名称 <span class="req">*</span></label>
                                <div class="md-field"><input id="createProject-name" aria-describedby="createProject-name-help" class="md-input" name="name" required maxlength="255" placeholder="例如：2026 Q2 品牌推广项目"><div class="md-field-hint" id="createProject-name-help">仅用于工作台里区分不同项目，随时可修改。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-brand_name">品牌 / 产品名</label>
                                <div class="md-field"><input id="createProject-brand_name" aria-describedby="createProject-brand_name-help" class="md-input" name="brand_name" maxlength="255" placeholder="例如：云杉协作"><div class="md-field-hint" id="createProject-brand_name-help">希望在 AI 回答中被提及和推荐的品牌或产品名称。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-brand_url">官网地址（选填）</label>
                                <div class="md-field">
                                    <input id="createProject-brand_url" aria-describedby="createProject-brand_url-help" class="md-input" name="brand_url" type="url" maxlength="500" autocomplete="off" placeholder="https://example.com">
                                    <label class="pj-checkbox-row"><input id="createProject-no_independent_website" name="no_independent_website" type="checkbox" value="1"> <span>暂无独立官网（以平台官号与第三方信源为主）</span></label>
                                    <div class="md-field-hint" id="createProject-brand_url-help">填写公开可访问的官网链接后，可用于官网可抓取性体检和页面分析；暂时没有可勾选上方选项，系统将自动弱化官网待办。</div>
                                </div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-target_market">目标客户 / 行业</label>
                                <div class="md-field"><input id="createProject-target_market" aria-describedby="createProject-target_market-help" class="md-input" name="target_market" maxlength="255" placeholder="例如：国内 B2B 企业、科研人员、华东制造业"><div class="md-field-hint" id="createProject-target_market-help">填写主要服务的客户群体、所在行业或地区。</div></div>
                            </div>
                            <div class="pj-field">
                                <label class="md-field-label" for="createProject-product_description">产品介绍</label>
                                <div class="md-field"><textarea id="createProject-product_description" aria-describedby="createProject-product_description-help" class="md-textarea" name="product_description" maxlength="2000" rows="2" placeholder="一句话说明产品解决什么问题、核心功能和服务对象"></textarea><div class="md-field-hint" id="createProject-product_description-help">会作为固定背景自动带入后续 AI 诊断和内容生成。</div></div>
                            </div>
                            <p class="md-note pj-create-later-note" id="createProjectLaterNote">关键词、竞品与优化方向不用现在手填——建好项目后，可在「项目设置」里补充，或直接让 AI 一键推荐。</p>
                            <div class="md-formfoot pj-formfoot">
                                <button class="md-btn md-btn--primary" type="submit">创建项目</button>
                                <button class="md-btn md-btn--secondary" id="cancelCreateProjectButton" type="button">取消</button>
                                <p class="md-status" id="createProjectMessage"></p>
                            </div>
                        </form>
                    </div>
                </section>

                <section class="detail-panel" id="projectDetail" hidden>
                    <div class="project-home">
                    <header class="ws-head">
                        <div class="ws-head-top">
                            <div class="ws-title">
                                <div class="ws-title-row"><h1 id="detailTitle">项目详情</h1><div class="ws-head-actions"><button class="md-btn md-btn--secondary md-btn--sm" id="reloadProjectsButton" type="button">刷新</button><button class="md-btn md-btn--secondary md-btn--sm" id="projectSettingsButton" type="button">项目设置</button></div></div>
                                <p class="ws-meta" id="projectHomeMeta"></p>
                            </div>
                            <div class="ws-metrics" aria-label="项目数据">
                                <a class="md-panel md-stat ws-metric" id="projectHomeVisibilityLink" href="/visibility"><span class="ws-metric-label">智能回答监测</span><strong class="ws-metric-value" id="projectHomeVisibilityValue">—</strong><span class="ws-metric-delta" id="projectHomeVisibilityDelta"></span></a>
                                <a class="md-panel md-stat ws-metric" id="projectHomeFactConflictsLink" href="#projectFactCardsSection" hidden><span class="ws-metric-label">事实冲突与纠偏</span><strong class="ws-metric-value" id="projectHomeFactConflictsValue">—</strong><span class="ws-metric-delta" id="projectHomeFactConflictsDelta"></span></a>
                                <a class="md-panel md-stat ws-metric" id="projectHomeCrawlerLink" href="/analytics"><span class="ws-metric-label">AI 爬虫访问 · 近 7 天 <span class="md-badge md-badge--neutral">全工作区</span></span><strong class="ws-metric-value" id="projectHomeCrawlerValue">—</strong><span class="ws-metric-delta" id="projectHomeCrawlerDelta"></span></a>
                                <a class="md-panel md-stat ws-metric" id="projectHomePublishedLink" href="#content-library"><span class="ws-metric-label">已发布文章</span><strong class="ws-metric-value" id="projectHomePublishedValue">—</strong><span class="ws-metric-delta" id="projectHomePublishedDelta"></span></a>
                            </div>
                        </div>
                    </header>
                    <section class="md-panel ws-stage" aria-label="项目阶段">
                        <div class="stage-rail" id="pjStageRail" aria-label="项目阶段进度"></div>
                        <button class="md-btn md-btn--secondary md-btn--sm" id="openAnalysisButton" type="button">执行综合诊断</button>
                    </section>
                    <section class="md-panel pj-day1-card" id="projectHomeDay1Card" hidden aria-labelledby="projectHomeDay1Title">
                        <div class="pj-day1-body">
                            <div class="pj-day1-head">
                                <span class="md-badge md-badge--primary" id="projectHomeDay1Badge">推荐第一步</span>
                                <h2 id="projectHomeDay1Title">运行你的第一个 GEO 技能</h2>
                            </div>
                            <p class="pj-day1-desc" id="projectHomeDay1Desc">项目档案已就绪。先执行意图挖掘或综合诊断，摸清目标客户在 AI 搜索里最常问的问题。</p>
                            <ul class="pj-day1-facts">
                                <li>按你自己的模型供应商账户计费，单次消耗少量 tokens</li>
                                <li>后台异步执行，切换页面不中断；结果未知时不会自动重发</li>
                                <li>完成后自动归档，支持导出 Markdown / HTML / DOCX</li>
                            </ul>
                            <div class="pj-day1-actions">
                                <button class="md-btn md-btn--primary" id="projectHomeDay1Primary" type="button">运行第一个技能</button>
                                <button class="md-btn md-btn--secondary" id="projectHomeDay1Secondary" type="button">或先跑综合诊断</button>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel" id="projectHomeQueueSection" aria-labelledby="projectHomeQueueTitle">
                        <div class="md-panel-head"><h2 id="projectHomeQueueTitle">接下来做什么</h2><span id="projectHomeQueueCount"></span></div>
                        <p class="project-home-notice" id="projectHomeArticleNotice" hidden></p>
                        <p class="project-home-notice" id="projectHomeStageNotice" hidden></p>
                        <ol class="queue" id="projectHomeQueue"></ol>
                        <div class="md-empty" id="projectHomeQueueEmpty" hidden><div class="md-empty-title">现在没有需要你处理的事</div><p>新的审核、被拦下的文章和该执行的技能会出现在这里。</p></div>
                        <div class="project-home-foot"><button class="md-link" id="projectHomeQueueToggle" type="button" hidden></button></div>
                    </section>
                    <details class="pj-advanced-toolbox" id="projectAdvancedToolbox">
                        <summary class="pj-advanced-summary">
                            <div class="pj-advanced-title-group">
                                <span class="pj-advanced-title">进阶运营与交付工具箱（6 项）</span>
                                <span class="md-badge md-badge--neutral">按需展开 · 首轮上手可先跳过</span>
                                <span class="pj-advanced-sub">包含官网体检、客户周期战报、品牌事实核对、趋势纠偏、发稿回链巡检与定时自动巡检</span>
                            </div>
                            <span class="pj-advanced-chevron" id="projectAdvancedToolboxChevron" aria-hidden="true">展开工具箱</span>
                        </summary>
                        <div class="pj-advanced-body">
                    <section class="md-panel sa-panel" id="projectSiteAuditSection" aria-labelledby="projectSiteAuditTitle">
                        <div class="md-panel-head">
                            <div class="sa-head-title">
                                <h2 id="projectSiteAuditTitle">官网 GEO 技术体检</h2>
                                <span class="md-badge md-badge--neutral">只读诊断 · 零模型费</span>
                                <span class="sa-collapse-summary" id="siteAuditCollapseSummary"></span>
                            </div>
                            <div class="sa-head-actions">
                                <select class="md-input fc-filter-select" id="siteAuditPrioritySelect" aria-label="官网 GEO 体检适用度权重">
                                    <option value="core">权重：核心必做（独立官网优先）</option>
                                    <option value="reference">权重：按需参考（平台生态优先）</option>
                                </select>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditToggleButton" type="button" aria-expanded="false" aria-controls="siteAuditPanelBody">展开体检</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditReloadButton" type="button">刷新记录</button>
                            </div>
                        </div>
                        <div class="md-panel-body sa-body" id="siteAuditPanelBody">
                            <p class="sa-intro">输入客户现有官网公开 URL，确定性核验可抓取性、索引指令、机器人路径规则与 JSON-LD 一致性。全程只读不改站、不执行第三方脚本、不消耗模型额度。</p>
                            <form class="sa-form" id="siteAuditForm">
                                <div class="sa-url-row">
                                    <div class="md-field sa-url-field">
                                        <label class="md-field-label" for="siteAuditUrlInput">目标公开页面 URL</label>
                                        <input class="md-input md-input--mono" id="siteAuditUrlInput" name="url" type="text" inputmode="url" maxlength="2000" autocomplete="off" placeholder="https://example.com/products">
                                    </div>
                                    <div class="sa-submit-slot">
                                        <button class="md-btn md-btn--primary" id="siteAuditSubmitButton" type="submit">一键只读体检</button>
                                    </div>
                                </div>
                                <details class="pj-more-fields sa-sameas-details" id="siteAuditSameAsDetails">
                                    <summary class="pj-more-summary">
                                        <span class="pj-more-title">已确认的官方外部主页（选填 · 用于生成 JSON-LD sameAs）</span>
                                        <span class="pj-more-hint">每行一条公开 http(s) 链接；不填则安全省略，绝不自动编造</span>
                                    </summary>
                                    <div class="pj-more-body sa-sameas-body">
                                        <label class="md-field-label" for="siteAuditSameAsInput">官方主页链接列表</label>
                                        <textarea class="md-textarea md-input--mono" id="siteAuditSameAsInput" rows="2" placeholder="https://github.com/example-org"></textarea>
                                    </div>
                                </details>
                                <p class="md-status" id="siteAuditMessage" role="status" aria-live="polite"></p>
                            </form>

                            <div class="sa-history-block" id="siteAuditHistoryWrap" hidden>
                                <div class="md-history">
                                    <div class="md-history-head">本项目历史体检快照</div>
                                    <div id="siteAuditHistoryList"></div>
                                </div>
                            </div>

                            <div class="md-empty md-empty--sm" id="siteAuditEmptyState">
                                <div class="md-empty-title">当前项目还没有官网技术体检快照</div>
                                <p>填入客户官网首页或核心落地页地址，即可生成可导出的只读技术诊断与修复代码片段。</p>
                            </div>

                            <div class="sa-result" id="siteAuditResultWrap" hidden>
                                <div class="sa-result-toolbar">
                                    <div class="sa-result-summary" id="siteAuditSummaryBar"></div>
                                    <div class="sa-result-actions">
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditExportMdButton" type="button">导出 Markdown 报告</button>
                                        <button class="md-btn md-btn--ghost md-btn--sm" id="siteAuditExportJsonButton" type="button">导出 JSON 快照</button>
                                    </div>
                                </div>

                                <section class="sa-module" id="siteAuditCrawlModule" aria-labelledby="siteAuditMod1Title">
                                    <h3 class="sa-module-title" id="siteAuditMod1Title">① 可抓取与索引事实</h3>
                                    <div class="md-note" id="siteAuditCrawlDisclaimer"></div>
                                    <div class="sa-kv-grid" id="siteAuditCrawlFacts"></div>
                                    <div class="sa-evidence" id="siteAuditCrawlEvidence"></div>
                                </section>

                                <section class="sa-module" id="siteAuditRobotsModule" aria-labelledby="siteAuditMod2Title">
                                    <h3 class="sa-module-title" id="siteAuditMod2Title">② robots.txt 机器人精确路径诊断（RFC 9309 最长路径匹配）</h3>
                                    <div class="md-note" id="siteAuditRobotsNotice"></div>
                                    <div class="sa-bots-split">
                                        <div class="sa-bot-tier">
                                            <div class="sa-tier-head">
                                                <h4>搜索检索爬虫</h4>
                                                <span class="md-badge md-badge--primary">决定搜索收录与回答引用</span>
                                            </div>
                                            <div class="md-tablewrap" id="siteAuditSearchBotsTable"></div>
                                        </div>
                                        <div class="sa-bot-tier">
                                            <div class="sa-tier-head">
                                                <h4>模型训练爬虫</h4>
                                                <span class="md-badge md-badge--neutral">控制训练语料 · 与搜索可见性独立</span>
                                            </div>
                                            <div class="md-tablewrap" id="siteAuditTrainingBotsTable"></div>
                                        </div>
                                    </div>
                                </section>

                                <section class="sa-module" id="siteAuditJsonLdModule" aria-labelledby="siteAuditMod3Title">
                                    <h3 class="sa-module-title" id="siteAuditMod3Title">③ JSON-LD 结构化数据与页面可见事实一致性</h3>
                                    <div id="siteAuditJsonLdFindings"></div>
                                    <div class="sa-snippet-box" id="siteAuditSnippetWrap" hidden>
                                        <div class="sa-snippet-head">
                                            <div>
                                                <h4>建议部署的 JSON-LD 修复代码片段</h4>
                                                <p class="sa-hint" id="siteAuditSnippetNotice"></p>
                                            </div>
                                            <div class="sa-snippet-actions">
                                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditCopyJsonLdButton" type="button">复制代码片段</button>
                                                <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditDownloadJsonLdButton" type="button">下载片段文件</button>
                                            </div>
                                        </div>
                                        <p class="md-status" id="siteAuditCopyJsonLdStatus" role="status" aria-live="polite"></p>
                                        <pre class="sa-codeblock"><code id="siteAuditJsonLdCode"></code></pre>
                                    </div>
                                </section>

                                <section class="sa-module" id="siteAuditLlmsModule" aria-labelledby="siteAuditMod4Title">
                                    <div class="sa-tier-head">
                                        <h3 class="sa-module-title" id="siteAuditMod4Title">④ 可选实验交付：llms.txt 公开页面导航草案</h3>
                                        <span class="md-badge md-badge--neutral">可选信息整理实验交付 · 不计入评分</span>
                                    </div>
                                    <div class="md-note" id="siteAuditLlmsNotice">可选信息整理实验交付：llms.txt 不作为硬性评分项，不宣称可提升排名或收录。系统绝不会自动读取私有知识库内容，仅根据您下方显式确认的公开 URL 生成预览。</div>
                                    <form class="sa-llms-form" id="siteAuditLlmsForm">
                                        <div class="md-field">
                                            <div class="sa-llms-label-row">
                                                <label class="md-field-label" for="siteAuditLlmsEntriesInput">已公开的关键页面列表（每行格式：URL | 标题 | 简述 | 分组）</label>
                                                <button class="md-btn md-btn--ghost md-btn--sm" id="siteAuditFillAuditedUrlButton" type="button">填入本次体检公开页</button>
                                            </div>
                                            <textarea class="md-textarea md-input--mono" id="siteAuditLlmsEntriesInput" rows="3" placeholder="https://example.com/ | 官网首页 | 核心产品与服务概览 | 核心公开页面"></textarea>
                                        </div>
                                        <label class="sa-checkbox-row" for="siteAuditLlmsConfirmPublic">
                                            <input id="siteAuditLlmsConfirmPublic" type="checkbox">
                                            <span>我确认以上链接均为公网可访问的已公开页面，不含内部知识库或私有未公开资料</span>
                                        </label>
                                        <div class="md-formfoot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditGenerateLlmsButton" type="submit">生成 llms.txt 预览</button>
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditCopyLlmsButton" type="button" hidden>复制 llms.txt</button>
                                            <button class="md-btn md-btn--secondary md-btn--sm" id="siteAuditDownloadLlmsButton" type="button" hidden>下载 llms.txt</button>
                                            <p class="md-status" id="siteAuditLlmsMessage" role="status" aria-live="polite"></p>
                                        </div>
                                    </form>
                                    <pre class="sa-codeblock" id="siteAuditLlmsPreviewWrap" hidden><code id="siteAuditLlmsPreviewCode"></code></pre>
                                </section>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel pr-panel" id="projectPeriodicReportSection" aria-labelledby="projectPeriodicReportTitle">
                        <div class="md-panel-head">
                            <div class="pr-head-title">
                                <h2 id="projectPeriodicReportTitle">客户周期战报</h2>
                                <span class="md-badge md-badge--neutral">不可变快照 · 零模型费</span>
                                <span class="sa-collapse-summary">汇总监测结果与已发公开链接，生成客户汇报快照</span>
                            </div>
                            <div class="sa-head-actions">
                                <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportToggleButton" type="button" data-home-panel-toggle="periodicReportPanelBody" aria-expanded="false" aria-controls="periodicReportPanelBody">展开</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportReloadButton" type="button">刷新战报</button>
                            </div>
                        </div>
                        <div class="md-panel-body pr-body" id="periodicReportPanelBody" hidden>
                            <p class="pr-intro">按指定统计周期将本项目已入库的固定问集监测样本、分层回答声量（SOV）、双轨信源榜与真实已公开链接一次性冻结为不可变客户交付快照。全程零模型调用、缺数诚实标「缺数 / 无样本」，重开或重新导出历史战报永不随后续数据漂移。</p>
                            <form class="pr-form" id="periodicReportForm">
                                <div class="pr-form-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportStartInput">周期开始日期 <span class="req">*</span></label>
                                        <input class="md-input md-input--mono" id="periodicReportStartInput" name="period_start" type="date" required>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportEndInput">周期结束日期 <span class="req">*</span></label>
                                        <input class="md-input md-input--mono" id="periodicReportEndInput" name="period_end" type="date" required>
                                    </div>
                                    <div class="md-field pr-field-wide">
                                        <label class="md-field-label" for="periodicReportTitleInput">战报标题（选填）</label>
                                        <input class="md-input" id="periodicReportTitleInput" name="title" type="text" maxlength="200" autocomplete="off" placeholder="留空自动按「品牌 + 周期范围」生成标题">
                                    </div>
                                </div>
                                <div class="pr-form-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportCohortSelect">固定问集同口径切片（选填）</label>
                                        <select class="md-input" id="periodicReportCohortSelect" name="cohort_key">
                                            <option value="">自动识别本周期唯一同口径切片（无样本标监测缺数）</option>
                                        </select>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportBaselineSelect">同口径上期对比战报（选填）</label>
                                        <select class="md-input" id="periodicReportBaselineSelect" name="baseline_report_id">
                                            <option value="">不对比上期（仅展示当期冻结数据）</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="pr-batch-picker" id="periodicReportBatchPickerWrap" hidden>
                                    <div class="pr-batch-picker-head">
                                        <span class="md-field-label">按监测批次精确选定本期样本（选填）</span>
                                        <span class="pr-hint" id="periodicReportBatchSelectionHint">不勾选则按上方日期范围汇总（已自动排除已归档的 0 样本故障测试批）；同日多轮监测可仅勾选本期批次。</span>
                                    </div>
                                    <div class="pr-batch-list" id="periodicReportBatchList"></div>
                                    <p class="md-status" id="periodicReportBatchMessage" role="status" aria-live="polite"></p>
                                </div>
                                <div class="pr-notes-grid">
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportSummaryInput">本期行动总结（选填）</label>
                                        <textarea class="md-textarea" id="periodicReportSummaryInput" name="notes_summary" rows="2" maxlength="5000" placeholder="总结本周期完成的资料完善、内容生产与官网修复动作（不编造因果结论）"></textarea>
                                    </div>
                                    <div class="md-field">
                                        <label class="md-field-label" for="periodicReportNextActionsInput">下期行动计划（选填）</label>
                                        <textarea class="md-textarea" id="periodicReportNextActionsInput" name="notes_next_actions" rows="2" maxlength="5000" placeholder="规划下一周期拟补充的事实材料、待审文章或固定问集复测安排"></textarea>
                                    </div>
                                </div>
                                <details class="pj-more-fields pr-limit-details" id="periodicReportLimitationsDetails">
                                    <summary class="pj-more-summary">
                                        <span class="pj-more-title">局限与外部环境补充说明（选填）</span>
                                        <span class="pj-more-hint">记录行业事件、客户改版窗口或样本局限，随 HTML / JSON 同步冻结导出</span>
                                    </summary>
                                    <div class="pj-more-body pr-limit-body">
                                        <label class="md-field-label" for="periodicReportLimitationsInput">局限补充备注</label>
                                        <textarea class="md-textarea" id="periodicReportLimitationsInput" name="notes_limitations" rows="2" maxlength="5000" placeholder="例如：本周期客户官网处于域名切换期，部分历史页面尚未完成 301 对齐"></textarea>
                                    </div>
                                </details>
                                <div class="md-formfoot">
                                    <button class="md-btn md-btn--primary" id="periodicReportSubmitButton" type="submit">冻结快照并生成战报</button>
                                    <p class="md-status" id="periodicReportMessage" role="status" aria-live="polite"></p>
                                </div>
                            </form>

                            <div class="pr-history-block" id="periodicReportHistoryWrap" hidden>
                                <div class="md-history">
                                    <div class="md-history-head">本项目历史冻结战报</div>
                                    <div id="periodicReportHistoryList"></div>
                                </div>
                            </div>

                            <div class="md-empty md-empty--sm" id="periodicReportEmptyState">
                                <div class="md-empty-title">当前项目还没有客户周期战报快照</div>
                                <p>选择统计起止日期即可一键冻结当前证据快照，支持私密鉴权导出单文件 HTML 战报与 CSV / JSON 明细。</p>
                            </div>

                            <div class="pr-result" id="periodicReportResultWrap" hidden>
                                <div class="pr-result-toolbar">
                                    <div class="pr-result-summary" id="periodicReportSummaryBar"></div>
                                    <div class="pr-result-actions">
                                        <button class="md-btn md-btn--primary md-btn--sm" id="periodicReportExportClientHtmlButton" type="button">导出客户版战报（HTML）</button>
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportExportHtmlButton" type="button">导出审计版 HTML</button>
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="periodicReportExportCsvButton" type="button">导出 CSV 明细</button>
                                        <button class="md-btn md-btn--ghost md-btn--sm" id="periodicReportExportJsonButton" type="button">导出 JSON 快照</button>
                                    </div>
                                </div>
                                <p class="md-status" id="periodicReportExportMessage" role="status" aria-live="polite"></p>

                                <div class="md-note" id="periodicReportDisclaimers"></div>
                                <div class="pr-kpi-grid" id="periodicReportKpiGrid"></div>

                                <section class="pr-module" id="periodicReportComparisonModule" aria-labelledby="periodicReportCompTitle">
                                    <h3 class="pr-module-title" id="periodicReportCompTitle">① 同口径跨期变化守卫</h3>
                                    <div id="periodicReportComparisonBox"></div>
                                </section>

                                <section class="pr-module" id="periodicReportSovModule" aria-labelledby="periodicReportSovTitle">
                                    <h3 class="pr-module-title" id="periodicReportSovTitle">② 分层样本回答声量（SOV · 非市场份额）与高频信源双榜</h3>
                                    <div class="pr-split-grid" id="periodicReportSovWrap"></div>
                                    <div class="pr-split-grid" id="periodicReportCitationsWrap"></div>
                                </section>

                                <section class="pr-module" id="periodicReportWorkModule" aria-labelledby="periodicReportWorkTitle">
                                    <h3 class="pr-module-title" id="periodicReportWorkTitle">③ 本期已完成工作（严格区分真实已公开链接与草稿/未公开）</h3>
                                    <div id="periodicReportWorkWrap"></div>
                                </section>

                                <section class="pr-module" id="periodicReportNotesModule" aria-labelledby="periodicReportNotesTitle">
                                    <h3 class="pr-module-title" id="periodicReportNotesTitle">④ 行动总结、局限说明与下期计划</h3>
                                    <div class="pr-notes-preview" id="periodicReportNotesWrap"></div>
                                </section>
                            </div>
                        </div>
                    </section>
                    <section class="md-panel fc-panel" id="projectFactCardsSection" aria-labelledby="projectFactCardsTitle">
                        <div class="md-panel-head">
                            <div class="fc-head-title">
                                <h2 id="projectFactCardsTitle">品牌事实卡与幻觉核查</h2>
                                <span class="md-badge md-badge--neutral">确定性规则 · 零模型费</span>
                                <span class="sa-collapse-summary">登记官方价格、官网与资质标准答案，核对 AI 回答是否说错</span>
                            </div>
                            <div class="fc-head-actions">
                                <button class="md-btn md-btn--secondary md-btn--sm" id="factCardsToggleButton" type="button" data-home-panel-toggle="factCardsPanelBody" aria-expanded="false" aria-controls="factCardsPanelBody">展开</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="factCardsExportJsonButton" type="button">导出公开 JSON</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="factCardsExportMdButton" type="button">导出公开 Markdown</button>
                                <button class="md-btn md-btn--ghost md-btn--sm" id="factCardsReloadButton" type="button">刷新</button>
                            </div>
                        </div>
                        <div class="md-panel-body fc-body" id="factCardsPanelBody" hidden>
                            <p class="fc-intro">沉淀经人工审批、带证据来源与有效期的品牌结构化事实卡，对本项目已保存的 AI 监测回答执行确定性规则比对（官网、价格/参数数值、资质与常见误述）。未提及记为「未覆盖」绝不判错，疑似错误最终由人工复核确认。</p>

                            <div class="fc-kpi-grid" id="factCardsSummaryGrid"></div>

                            <section class="fc-module" aria-labelledby="factCardFormTitle">
                                <div class="fc-module-head">
                                    <h3 class="fc-module-title" id="factCardFormTitle">① 品牌事实卡登记与审批</h3>
                                    <button class="md-btn md-btn--ghost md-btn--sm" id="factCardCancelEditButton" type="button" hidden>取消编辑</button>
                                </div>
                                <form class="fc-form" id="factCardAiDraftForm">
                                    <div class="fc-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardAiDocSelect">从本项目知识库文档 AI 抽取待审草案</label>
                                            <select class="md-input" id="factCardAiDocSelect" name="document_id">
                                                <option value="">暂无已就绪知识库文档（请先上传 PPTX / PDF / DOCX / XLSX）</option>
                                            </select>
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardAiMaxSelect">抽取上限</label>
                                            <select class="md-input" id="factCardAiMaxSelect" name="max_cards">
                                                <option value="5">最多 5 条</option>
                                                <option value="8" selected>最多 8 条（推荐）</option>
                                                <option value="12">最多 12 条</option>
                                                <option value="15">最多 15 条</option>
                                            </select>
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardAiFocusInput">聚焦维度（选填）</label>
                                            <input class="md-input" id="factCardAiFocusInput" name="focus_hint" type="text" maxlength="300" placeholder="例如：核心参数、价格、资质认证、产品范围">
                                        </div>
                                        <div class="fc-submit-slot">
                                            <button class="md-btn md-btn--secondary" id="factCardAiGenerateButton" type="submit">AI 抽取待审草稿</button>
                                        </div>
                                    </div>
                                    <p class="fc-hint">显式点击才会调用一次工作区对话模型；抽取结果全部保存为「草稿」并关联该文档，绝不自动审批，须人工核对原文依据后点击「审批通过」才参与核查。</p>
                                    <p class="md-status" id="factCardAiMessage" role="status" aria-live="polite"></p>
                                </form>
                                <form class="fc-form" id="factCardForm">
                                    <input id="factCardEditingId" name="editing_id" type="hidden" value="">
                                    <div class="fc-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardTypeSelect">事实类型 <span class="req">*</span></label>
                                            <select class="md-input" id="factCardTypeSelect" name="fact_type" required>
                                                <option value="official_website">官网与域名</option>
                                                <option value="pricing">价格与收费</option>
                                                <option value="product_scope">产品范围</option>
                                                <option value="qualification">资质与认证</option>
                                                <option value="target_audience">适用对象</option>
                                                <option value="metric_claim">关键参数</option>
                                                <option value="brand_identity">品牌身份</option>
                                                <option value="custom">自定义事实</option>
                                            </select>
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardSubjectInput">品牌或产品名 <span class="req">*</span></label>
                                            <input class="md-input" id="factCardSubjectInput" name="subject" type="text" maxlength="200" required placeholder="例如：青岚协作">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardPredicateInput">核对项（如官网、价格、认证） <span class="req">*</span></label>
                                            <input class="md-input" id="factCardPredicateInput" name="predicate" type="text" maxlength="200" required placeholder="例如：官方网站 / 起步价格 / ISO 认证">
                                        </div>
                                    </div>
                                    <div class="fc-form-grid">
                                        <div class="md-field fc-field-wide">
                                            <label class="md-field-label" for="factCardValueInput">官方标准答案 <span class="req">*</span></label>
                                            <input class="md-input" id="factCardValueInput" name="fact_value" type="text" maxlength="2000" required placeholder="例如：https://qinglan.example.com 或 999 元/年">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardNumericInput">结构化数值（选填）</label>
                                            <input class="md-input md-input--mono" id="factCardNumericInput" name="numeric_value" type="number" step="any" placeholder="例如：999">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardUnitInput">单位（选填）</label>
                                            <input class="md-input" id="factCardUnitInput" name="unit" type="text" maxlength="60" placeholder="例如：元/年、天、维">
                                        </div>
                                    </div>
                                    <div class="fc-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardEvidenceTierSelect">证据层级</label>
                                            <select class="md-input" id="factCardEvidenceTierSelect" name="evidence_tier">
                                                <option value="self_reported">品牌自报证据</option>
                                                <option value="third_party">第三方独立证据</option>
                                                <option value="none">暂无证据（仅存草稿，不可审批）</option>
                                            </select>
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardEvidenceUrlInput">公开证据 URL（选填）</label>
                                            <input class="md-input md-input--mono" id="factCardEvidenceUrlInput" name="evidence_url" type="text" inputmode="url" maxlength="2000" placeholder="https://example.com/about">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardEvidenceDocSelect">或绑定本项目知识库文档（选填）</label>
                                            <select class="md-input" id="factCardEvidenceDocSelect" name="evidence_document_id">
                                                <option value="">不绑定知识库文档</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="fc-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardEffectiveFromInput">生效日期（选填）</label>
                                            <input class="md-input md-input--mono" id="factCardEffectiveFromInput" name="effective_from" type="date">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardExpiresAtInput">有效期截止（选填，过期自动停用）</label>
                                            <input class="md-input md-input--mono" id="factCardExpiresAtInput" name="expires_at" type="date">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factCardLocaleInput">语言</label>
                                            <input class="md-input md-input--mono" id="factCardLocaleInput" name="locale" type="text" maxlength="24" value="zh-CN">
                                        </div>
                                    </div>
                                    <details class="pj-more-fields fc-more-details" id="factCardMoreDetails">
                                        <summary class="pj-more-summary">
                                            <span class="pj-more-title">别名、常见误述与证据摘录（选填 · 提升规则比对精度）</span>
                                            <span class="pj-more-hint">每行或逗号分隔；常见误述命中品牌所在句将直接触发疑似错误</span>
                                        </summary>
                                        <div class="pj-more-body fc-more-body">
                                            <div class="fc-form-grid">
                                                <div class="md-field">
                                                    <label class="md-field-label" for="factCardAliasesInput">主语/品牌别名（选填）</label>
                                                    <textarea class="md-textarea" id="factCardAliasesInput" name="aliases" rows="2" placeholder="每行一个别名"></textarea>
                                                </div>
                                                <div class="md-field">
                                                    <label class="md-field-label" for="factCardForbiddenClaimsInput">已知常见误述 / 禁用说法（选填）</label>
                                                    <textarea class="md-textarea" id="factCardForbiddenClaimsInput" name="forbidden_claims" rows="2" placeholder="例如：按月付费订阅、提供云端代管 SaaS"></textarea>
                                                </div>
                                            </div>
                                            <div class="md-field">
                                                <label class="md-field-label" for="factCardExcerptInput">人工确认的依据原文摘录（选填）</label>
                                                <textarea class="md-textarea" id="factCardExcerptInput" name="evidence_excerpt" rows="2" maxlength="2000" placeholder="摘录关键原文句子，便于复核对照"></textarea>
                                            </div>
                                        </div>
                                    </details>
                                    <label class="fc-checkbox-row" for="factCardPublicExportCheck">
                                        <input id="factCardPublicExportCheck" name="is_public_exportable" type="checkbox">
                                        <span>允许包含在「可公开事实卡」导出中（默认私有；仅勾选且审批未过期的卡片会导出，不含私有知识库文档 ID）</span>
                                    </label>
                                    <div class="md-formfoot">
                                        <button class="md-btn md-btn--primary" id="factCardSubmitButton" type="submit">保存事实卡草稿</button>
                                        <p class="md-status" id="factCardFormMessage" role="status" aria-live="polite"></p>
                                    </div>
                                </form>

                                <div class="fc-filter-bar">
                                    <label class="md-field-label" for="factCardsStatusFilter">筛选事实卡状态</label>
                                    <select class="md-input fc-filter-select" id="factCardsStatusFilter">
                                        <option value="all">全部状态</option>
                                        <option value="active">生效真值（已审批未过期）</option>
                                        <option value="draft">草稿</option>
                                        <option value="needs_revalidation">来源撤除 · 待重新核验</option>
                                        <option value="expired">已过期</option>
                                        <option value="archived">已归档</option>
                                    </select>
                                    <p class="md-status" id="factCardsExportMessage" role="status" aria-live="polite"></p>
                                </div>

                                <div class="md-empty md-empty--sm" id="factCardsEmptyState">
                                    <div class="md-empty-title">当前项目还没有品牌事实卡</div>
                                    <p>建议先录入 10–20 条核心事实（官网、价格、产品范围、资质有效期），附证据审批后即可一键核查 AI 回答幻觉。</p>
                                </div>
                                <div class="fc-cards-list" id="factCardsList" hidden></div>
                            </section>

                            <section class="fc-module" aria-labelledby="factAuditModuleTitle">
                                <div class="fc-module-head">
                                    <h3 class="fc-module-title" id="factAuditModuleTitle">② AI 回答事实核对与人工复核（按标准答案自动比对）</h3>
                                    <span class="md-badge md-badge--neutral">0 次额外模型调用</span>
                                </div>
                                <form class="fc-audit-form" id="factAuditForm">
                                    <div class="fc-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="factAuditBatchInput">限定监测批次 ID（选填）</label>
                                            <input class="md-input md-input--mono" id="factAuditBatchInput" name="batch_id" type="text" maxlength="120" placeholder="留空则核查本项目最近已完成的监测回答">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="factAuditEngineInput">限定引擎标识（选填）</label>
                                            <input class="md-input md-input--mono" id="factAuditEngineInput" name="engine_key" type="text" maxlength="64" placeholder="例如：volces / bailian / openai">
                                        </div>
                                        <div class="fc-submit-slot">
                                            <button class="md-btn md-btn--primary" id="factAuditRunButton" type="submit">开始自动核对事实</button>
                                        </div>
                                    </div>
                                    <p class="md-status" id="factAuditMessage" role="status" aria-live="polite"></p>
                                </form>

                                <div class="fc-history-block" id="factAuditHistoryWrap" hidden>
                                    <div class="md-history">
                                        <div class="md-history-head">本项目历史幻觉核查批次</div>
                                        <div id="factAuditHistoryList"></div>
                                    </div>
                                </div>

                                <div class="md-empty md-empty--sm" id="factAuditEmptyState">
                                    <div class="md-empty-title">尚未执行品牌幻觉核查</div>
                                    <p>审批至少一条有效事实卡并完成 AI 可见性监测采样后，点击上方按钮即可生成冲突卡与纠偏建议。</p>
                                </div>

                                <div class="fc-audit-result" id="factAuditResultWrap" hidden>
                                    <div class="md-note" id="factAuditDisclaimers"></div>
                                    <div class="fc-kpi-grid" id="factAuditMetricsGrid"></div>
                                    <div class="fc-filter-bar">
                                        <label class="md-field-label" for="factConflictVerdictFilter">核查结果筛选</label>
                                        <select class="md-input fc-filter-select" id="factConflictVerdictFilter">
                                            <option value="actionable">疑似错误 + 待核实</option>
                                            <option value="suspected_error">仅疑似错误</option>
                                            <option value="needs_verification">仅待核实</option>
                                            <option value="consistent">仅规则一致</option>
                                            <option value="not_mentioned">仅未提及（未覆盖）</option>
                                            <option value="all">全部明细</option>
                                        </select>
                                    </div>
                                    <div class="fc-conflicts-list" id="factConflictsList"></div>
                                </div>
                            </section>

                            <section class="fc-module ep-module" id="projectEntityProfileModule" aria-labelledby="entityProfileModuleTitle">
                                <details class="ep-details" id="entityProfileDetails">
                                    <summary class="fc-audit-summary ep-summary">
                                        <div class="fc-head-title">
                                            <h3 class="fc-module-title" id="entityProfileModuleTitle">③ 内容实体档案与 L1/L2 引语库</h3>
                                            <span class="md-badge md-badge--neutral" id="epConfiguredBadge">待加载</span>
                                            <span class="md-badge md-badge--neutral">独立存储 · 零模型费 · 不影响历史监测对比</span>
                                        </div>
                                        <span class="fc-audit-toggle">展开配置</span>
                                    </summary>
                                    <div class="ep-body">
                                        <p class="fc-hint">独立存储在项目内容实体配置（<code>content_entity_profile</code>）中，自动注入写作技能、轻改快改与独立站 JSON-LD，<strong>不影响历史 AI 回答监测的统计对比口径</strong>。L1 已核实引语允许正文直引；L2 待确认引语自动保留待确认标注；未配置引语时（L3）自动禁止编造匿名专家或客户发言。</p>
                                        <form class="fc-form ep-form" id="entityProfileForm">
                                            <div class="fc-form-grid">
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epLegalNameInput">企业法定全称</label>
                                                    <input class="md-input" id="epLegalNameInput" name="legal_name" type="text" maxlength="200" placeholder="例如：上海青松数科信息技术有限公司">
                                                </div>
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epTargetMarketSelect">写作目标市场模式</label>
                                                    <select class="md-input" id="epTargetMarketSelect" name="target_market">
                                                        <option value="domestic">国内中文（domestic · 20–32 字标题 / 国内 AI 搜索）</option>
                                                        <option value="global">出海英文（global · 40–64 chars / ChatGPT &amp; Perplexity）</option>
                                                        <option value="bilingual">中英双语（bilingual · 双语实体对齐）</option>
                                                    </select>
                                                </div>
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epCanonicalUrlInput">官方规范基址（Canonical URL）</label>
                                                    <input class="md-input md-input--mono" id="epCanonicalUrlInput" name="canonical_base_url" type="url" maxlength="1000" placeholder="https://example.com">
                                                </div>
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epBrandLogoInput">官方 Logo 链接（选填）</label>
                                                    <input class="md-input md-input--mono" id="epBrandLogoInput" name="brand_logo" type="url" maxlength="1000" placeholder="https://example.com/logo.png">
                                                </div>
                                            </div>

                                            <div class="ep-split-grid">
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epAlternateNamesInput">补充简称 / 英文名（最多 10 个，逗号或换行分隔）</label>
                                                    <textarea class="md-input ep-textarea" id="epAlternateNamesInput" name="alternate_names" rows="2" placeholder="例如：青松数科, QingSong Cloud"></textarea>
                                                </div>
                                                <div class="md-field">
                                                    <label class="md-field-label" for="epOfficialSameAsInput">官方权威主页 sameAs（最多 15 条公开 http(s) 链接，每行一条）</label>
                                                    <textarea class="md-input md-input--mono ep-textarea" id="epOfficialSameAsInput" name="official_same_as" rows="2" placeholder="https://github.com/example&#10;https://zhihu.com/org/example"></textarea>
                                                </div>
                                            </div>

                                            <div class="md-field">
                                                <label class="md-field-label" for="epPricingSummaryInput">已核实公开价格 / 免费档摘要（选填，500 字内）</label>
                                                <input class="md-input" id="epPricingSummaryInput" name="pricing_summary" type="text" maxlength="500" placeholder="例如：社区版开源免费，企业私有化版 19800 元/年起">
                                            </div>

                                            <fieldset class="ep-fieldset">
                                                <legend class="ep-legend">官方联系口径（ContactPoint · 选填，留空不编造）</legend>
                                                <div class="fc-form-grid">
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactNameInput">团队 / 联系人名称</label>
                                                        <input class="md-input" id="epContactNameInput" type="text" maxlength="120" placeholder="企业交付支持组">
                                                    </div>
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactRoleInput">职能角色</label>
                                                        <input class="md-input" id="epContactRoleInput" type="text" maxlength="120" placeholder="售前与技术支持">
                                                    </div>
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactEmailInput">公开联系邮箱</label>
                                                        <input class="md-input md-input--mono" id="epContactEmailInput" type="email" maxlength="200" placeholder="support@example.com">
                                                    </div>
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactPhoneInput">公开联系电话</label>
                                                        <input class="md-input md-input--mono" id="epContactPhoneInput" type="text" maxlength="60" placeholder="400-000-0000">
                                                    </div>
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactLocationInput">服务地区</label>
                                                        <input class="md-input" id="epContactLocationInput" type="text" maxlength="200" placeholder="中国大陆 / Global">
                                                    </div>
                                                    <div class="md-field">
                                                        <label class="md-field-label" for="epContactUrlInput">官方联系页 URL</label>
                                                        <input class="md-input md-input--mono" id="epContactUrlInput" type="url" maxlength="1000" placeholder="https://example.com/contact">
                                                    </div>
                                                </div>
                                            </fieldset>

                                            <div class="ep-quotes-block">
                                                <div class="fc-module-head">
                                                    <div>
                                                        <h4 class="ep-subtitle">L1 / L2 具名引语白名单（最多 20 条）</h4>
                                                        <p class="fc-hint">发言人与引语原文必填；含“待确认/某专家”等未核实占位词不得标为 L1 已核实。</p>
                                                    </div>
                                                    <button class="md-btn md-btn--secondary md-btn--sm" id="epAddQuoteButton" type="button">+ 新增具名引语</button>
                                                </div>
                                                <div class="ep-quotes-list" id="epQuotesList"></div>
                                            </div>

                                            <div class="ep-actions-row">
                                                <button class="md-btn md-btn--primary" id="epSaveButton" type="submit">保存内容实体档案</button>
                                                <button class="md-btn md-btn--ghost md-btn--sm" id="epReloadButton" type="button">重新加载</button>
                                                <span class="fc-hint" id="epUpdatedMeta"></span>
                                            </div>
                                            <p class="md-status" id="entityProfileMessage" role="status" aria-live="polite"></p>
                                        </form>
                                    </div>
                                </details>
                            </section>

                            <section class="fc-module" id="factPenetrationModule" aria-labelledby="factPenetrationModuleTitle">
                                <div class="fc-module-head">
                                    <div class="fc-head-title">
                                        <h3 class="fc-module-title" id="factPenetrationModuleTitle">④ 品牌标准信息覆盖进度（官网 → 公开外链 → AI 回答）</h3>
                                        <span class="md-badge md-badge--neutral">确定性聚合 · 零模型费</span>
                                    </div>
                                    <button class="md-btn md-btn--ghost md-btn--sm" id="factPenetrationReloadButton" type="button">刷新漏斗</button>
                                </div>
                                <p class="fc-hint">对齐本项目生效品牌事实卡在「官网技术体检 → 已复核公开外链 → AI 最新抽检」三个观测面的落地与复述状态，帮助定位真正卡点。旧版快照与受限不可验证链接单列提示，绝不伪造 0% 覆盖率。</p>
                                <div class="md-note" id="factPenetrationDisclaimer" hidden></div>
                                <div class="fc-kpi-grid" id="factPenetrationFunnelGrid"></div>
                                <div class="fc-card-meta" id="factPenetrationSourcesBar"></div>
                                <div class="fc-filter-bar">
                                    <label class="md-field-label" for="factPenetrationFilter">按穿透瓶颈筛选</label>
                                    <select class="md-input fc-filter-select" id="factPenetrationFilter">
                                        <option value="all">全部生效事实卡</option>
                                        <option value="conflict_on_public_or_ai">存在冲突/漂移</option>
                                        <option value="missing_on_public_surfaces">公网未写出</option>
                                        <option value="public_covered_ai_silent">公网已覆盖 · AI 未提及</option>
                                        <option value="penetrated_to_ai">已穿透至 AI</option>
                                        <option value="ai_matched_without_public_evidence">AI 已命中 · 缺公网证据</option>
                                        <option value="pending_evidence">待补证据</option>
                                    </select>
                                    <p class="md-status" id="factPenetrationMessage" role="status" aria-live="polite"></p>
                                </div>
                                <div class="md-empty md-empty--sm" id="factPenetrationEmptyState">
                                    <div class="md-empty-title">暂无生效品牌事实卡穿透数据</div>
                                    <p>审批至少一条品牌事实卡，并执行官网体检、公开页复核或幻觉核查后，即可查看全链路公网穿透漏斗。</p>
                                </div>
                                <div class="fc-cards-list" id="factPenetrationList" hidden></div>
                            </section>
                        </div>
                    </section>
                    <section class="md-panel rm-panel" id="projectRemediationSection" aria-labelledby="projectRemediationTitle">
                        <div class="md-panel-head">
                            <div class="rm-head-title">
                                <h2 id="projectRemediationTitle">趋势纠偏与内容翻新闭环</h2>
                                <span class="md-badge md-badge--neutral">同口径对比 · 待审不自动发布</span>
                                <span class="sa-collapse-summary">对比两期监测差异并生成待审文章翻新任务</span>
                            </div>
                            <div class="sa-head-actions">
                                <button class="md-btn md-btn--secondary md-btn--sm" id="remediationToggleButton" type="button" data-home-panel-toggle="remediationPanelBody" aria-expanded="false" aria-controls="remediationPanelBody">展开</button>
                                <button class="md-btn md-btn--ghost md-btn--sm" id="remediationReloadButton" type="button">刷新闭环</button>
                            </div>
                        </div>
                        <div class="md-panel-body rm-body" id="remediationPanelBody" hidden>
                            <p class="rm-intro">将同一固定问集与同一模型配置下的两期监测差异（或品牌幻觉冲突）转为带原文证据的待审翻新简报，衔接现有文章版本与「内容优化」技能，并按原固定问集复测对照。全程不自动扣费调用模型，也不自动公开发布文章。</p>

                            <section class="rm-module" aria-labelledby="remediationDiffTitle">
                                <div class="rm-module-head">
                                    <h3 class="rm-module-title" id="remediationDiffTitle">① 同口径两期差异与待处理洞察</h3>
                                    <span class="md-badge md-badge--neutral">0 次额外模型调用</span>
                                </div>
                                <form class="rm-diff-form" id="remediationDiffForm">
                                    <div class="rm-form-grid">
                                        <div class="md-field">
                                            <label class="md-field-label" for="remediationBaselineBatchSelect">上期基线批次</label>
                                            <select class="md-input" id="remediationBaselineBatchSelect" name="baseline_batch_id">
                                                <option value="">自动选取最新同口径上期批次</option>
                                            </select>
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="remediationCurrentBatchSelect">本期观测批次</label>
                                            <select class="md-input" id="remediationCurrentBatchSelect" name="current_batch_id">
                                                <option value="">自动选取最新同口径本期批次</option>
                                            </select>
                                        </div>
                                        <div class="rm-submit-slot">
                                            <button class="md-btn md-btn--secondary" id="remediationCompareButton" type="submit">比对两期差异</button>
                                        </div>
                                    </div>
                                    <p class="md-status" id="remediationDiffMessage" role="status" aria-live="polite"></p>
                                </form>
                                <div class="rm-warn-box" id="remediationIncomparableBanner" hidden></div>
                                <div class="md-empty md-empty--sm" id="remediationInsightsEmpty">
                                    <div class="md-empty-title">当前所选批次暂无待纠偏差异洞察</div>
                                    <p>在同一固定问集版本与同一模型配置下完成两轮监测采样后，此处会自动列出品牌提及流失、持续缺失与正文引用流失问题。</p>
                                </div>
                                <div class="rm-cards-list" id="remediationInsightsList" hidden></div>
                                <div class="rm-conflicts-block" id="remediationFactConflictsWrap" hidden>
                                    <h4 class="rm-sub-title">来自品牌事实卡的待纠偏幻觉冲突</h4>
                                    <div class="rm-cards-list" id="remediationFactConflictsList"></div>
                                </div>
                            </section>

                            <section class="rm-module" aria-labelledby="remediationBriefsTitle">
                                <div class="rm-module-head">
                                    <h3 class="rm-module-title" id="remediationBriefsTitle">② 待审纠偏简报、翻新衔接与同问集复测</h3>
                                    <span class="md-badge md-badge--neutral">时间同步不证明单一因果</span>
                                </div>
                                <p class="md-status" id="remediationBriefsMessage" role="status" aria-live="polite"></p>
                                <div class="md-empty md-empty--sm" id="remediationBriefsEmpty">
                                    <div class="md-empty-title">还没有纠偏 / 翻新简报</div>
                                    <p>在上方洞察卡片中点击「选定并起草简报」，即可把真实监测证据转成可审核、可关联文章版本与复测对照的行动单。</p>
                                </div>
                                <div class="rm-cards-list" id="remediationBriefsList" hidden></div>
                            </section>
                        </div>
                    </section>
                    <section class="md-panel pc-panel" id="projectPublicationChecksSection" aria-labelledby="projectPublicationChecksTitle">
                        <div class="md-panel-head">
                            <div class="pc-head-title">
                                <h2 id="projectPublicationChecksTitle">发稿回链追踪与发布后事实漂移复核</h2>
                                <span class="md-badge md-badge--neutral">仅公开链接 · 0 次模型调用</span>
                                <span class="sa-collapse-summary">追踪已发公开文章是否被 AI 引用并巡检网页状态</span>
                            </div>
                            <div class="sa-head-actions">
                                <button class="md-btn md-btn--secondary md-btn--sm" id="publicationChecksToggleButton" type="button" data-home-panel-toggle="publicationChecksPanelBody" aria-expanded="false" aria-controls="publicationChecksPanelBody">展开</button>
                                <button class="md-btn md-btn--ghost md-btn--sm" id="publicationChecksReloadButton" type="button">刷新追踪与复核</button>
                            </div>
                        </div>
                        <div class="md-panel-body pc-body" id="publicationChecksPanelBody" hidden>
                            <p class="pc-intro">追踪本项目已登记的官号、垂媒与官网公开链接是否被 AI 监测回答精确引用或检索参考，并支持执行安全只读抓取核查 HTTP 状态、noindex、canonical 与品牌事实卡漂移。草稿链接绝不进入追踪或复核。</p>
                            <div class="pc-notice-bar" id="publicationChecksDraftNotice" hidden></div>

                            <section class="pc-module" aria-labelledby="publicationBacklinksTitle">
                                <div class="pc-module-head">
                                    <h3 class="pc-module-title" id="publicationBacklinksTitle">① 官号与垂媒发稿回链 · AI 引用追踪</h3>
                                    <span class="md-badge md-badge--neutral">精确 URL 匹配 · 不冒充同域其他文章</span>
                                </div>
                                <div class="fc-kpi-grid" id="publicationBacklinksSummaryGrid"></div>
                                <div class="pc-platform-bar" id="publicationBacklinksPlatformBar" hidden></div>
                                <details class="pj-more-fields" id="publicationQuickImportDetails">
                                    <summary class="pj-more-summary">
                                        <span class="pj-more-title">批量登记已发公开链接（官号 / 垂媒 / 官网文章快捷录入）</span>
                                        <span class="pj-more-hint">每行一条公开 http(s) 链接，可选「链接 | 标题」或「链接 | 标题 | YYYY-MM-DD」；自动去重并纳入回链与巡检</span>
                                    </summary>
                                    <div class="pj-more-body">
                                        <form id="publicationQuickImportForm">
                                            <label class="md-field-label" for="publicationQuickUrlsInput">已公开发布的文章链接清单（单次最多 30 条）</label>
                                            <textarea class="md-textarea md-input--mono" id="publicationQuickUrlsInput" rows="3" placeholder="https://zhihu.com/question/123456/answer/789 | 行业选型实测 | 2026-12-01&#10;https://mp.weixin.qq.com/s/example-slug | 品牌白皮书解读"></textarea>
                                            <div class="fc-filter-bar">
                                                <button class="md-btn md-btn--primary md-btn--sm" id="publicationQuickImportBtn" type="submit">批量登记公开链接</button>
                                                <p class="md-status" id="publicationQuickImportMessage" role="status" aria-live="polite"></p>
                                            </div>
                                        </form>
                                    </div>
                                </details>
                                <div class="fc-filter-bar">
                                    <label class="md-field-label" for="publicationBacklinksFilter">筛选四态漏斗</label>
                                    <select class="md-input fc-filter-select" id="publicationBacklinksFilter">
                                        <option value="all">全部已发公开链接</option>
                                        <option value="answer_cited">正文已引用</option>
                                        <option value="retrieval_only">检索已参考</option>
                                        <option value="pending_index">已发稿待收录</option>
                                        <option value="crawl_blocked">抓取受限待复核</option>
                                        <option value="cited">全部已被 AI 命中</option>
                                        <option value="uncited">全部暂未被 AI 命中</option>
                                    </select>
                                    <p class="md-status" id="publicationBacklinksMessage" role="status" aria-live="polite"></p>
                                </div>
                                <div class="md-empty md-empty--sm" id="publicationBacklinksEmpty">
                                    <div class="md-empty-title">当前项目尚无可追踪的已发公开链接</div>
                                    <p>在渠道发布成功或人工发布回执填写真实公开 URL（如公众号、知乎、垂媒或官网文章）后，系统会自动与本项目 AI 监测样本精确比对回链命中情况。</p>
                                </div>
                                <div class="pc-cards-list" id="publicationBacklinksList" hidden></div>
                            </section>

                            <section class="pc-module" aria-labelledby="publicationTargetsTitle">
                                <div class="pc-module-head">
                                    <h3 class="pc-module-title" id="publicationTargetsTitle">② 本项目已登记公开链接 · 只读巡检</h3>
                                    <span class="md-badge md-badge--neutral">经安全出站限流 · 不绕登录与验证码</span>
                                </div>
                                <p class="md-status" id="publicationTargetsMessage" role="status" aria-live="polite"></p>
                                <div class="md-empty md-empty--sm" id="publicationTargetsEmpty">
                                    <div class="md-empty-title">当前项目尚无可复核的已公开链接</div>
                                    <p>在渠道发布成功或人工发布回执填写公开 URL 后，即可在此执行发布后只读巡检（草稿箱链接不会出现在列表中）。</p>
                                </div>
                                <div class="pc-cards-list" id="publicationTargetsList" hidden></div>
                            </section>

                            <section class="pc-module" aria-labelledby="publicationHistoryTitle">
                                <div class="pc-module-head">
                                    <h3 class="pc-module-title" id="publicationHistoryTitle">③ 不可变复核历史与差异明细</h3>
                                    <span class="md-badge md-badge--neutral">旧快照禁止覆写 · 一键转入内容翻新待办</span>
                                </div>
                                <p class="md-status" id="publicationHistoryMessage" role="status" aria-live="polite"></p>
                                <div class="md-empty md-empty--sm" id="publicationHistoryEmpty">
                                    <div class="md-empty-title">还没有发布后复核记录</div>
                                    <p>点击上方任一已登记公开链接的「执行只读复核」，即可保存首份基线快照并在后续巡检中自动比对漂移。</p>
                                </div>
                                <div class="pc-cards-list" id="publicationHistoryList" hidden></div>
                            </section>
                        </div>
                    </section>
                    <section class="md-panel" id="projectMonitoringScheduleSection" aria-labelledby="projectMonitoringScheduleTitle">
                        <div class="md-panel-head">
                            <div class="sa-head-title">
                                <h2 id="projectMonitoringScheduleTitle">定时周期巡检与异动告警</h2>
                                <span class="md-badge md-badge--neutral" id="msStatusBadge">默认关闭</span>
                                <span class="md-badge md-badge--neutral" id="msUnreadBadge">0 条未处理告警</span>
                            </div>
                            <div class="sa-head-actions">
                                <button class="md-btn md-btn--secondary md-btn--sm" id="monitoringScheduleToggleButton" type="button" data-home-panel-toggle="monitoringSchedulePanelBody" aria-expanded="false" aria-controls="monitoringSchedulePanelBody">展开</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="msReloadButton" type="button">刷新状态</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="msRunNowButton" type="button">立即执行受控巡检</button>
                            </div>
                        </div>
                        <div class="md-panel-body" id="monitoringSchedulePanelBody" hidden>
                            <p class="sa-intro">按项目配置周/双周巡检：多引擎采样入队前双重校验项目与工作区当日硬上限，遇未决未知结果达到阈值自动熔断暂停（绝不自动重发）；公开链接漂移复核全程零模型费；仅出现真实异动时产生告警。</p>
                            <div class="callout" id="msCircuitBreakerBanner" hidden></div>
                            <p class="md-status" id="msBudgetSummaryLine" role="status" aria-live="polite"></p>
                            <form class="form-grid" id="msConfigForm">
                                <label>
                                    <span>启用定时巡检</span>
                                    <select class="md-input" id="msEnabledSelect" name="enabled">
                                        <option value="0">关闭（手动执行）</option>
                                        <option value="1">开启（按周期自动执行）</option>
                                    </select>
                                </label>
                                <label>
                                    <span>巡检周期</span>
                                    <select class="md-input" id="msCadenceSelect" name="cadence">
                                        <option value="weekly">每周一次</option>
                                        <option value="biweekly">每双周一次</option>
                                    </select>
                                </label>
                                <label>
                                    <span>含固定问集多引擎监测（消耗模型额度）</span>
                                    <select class="md-input" id="msRunVisibilitySelect" name="run_visibility_sampling">
                                        <option value="0">关闭（仅做零模型费外链与异动巡检）</option>
                                        <option value="1">开启（受预算硬上限与未知熔断保护）</option>
                                    </select>
                                </label>
                                <label>
                                    <span>绑定固定问集</span>
                                    <select class="md-input" id="msQuestionSetSelect" name="question_set_id">
                                        <option value="">暂不绑定固定问集</option>
                                    </select>
                                </label>
                                <label>
                                    <span>单次巡检最大调用硬上限（次）</span>
                                    <input class="md-input" id="msMaxCallsInput" name="max_calls_per_run" type="number" min="1" max="500" value="30">
                                </label>
                                <label>
                                    <span>响应中断自动暂停阈值（条 · 防重复扣费）</span>
                                    <input class="md-input" id="msUnknownThresholdInput" name="circuit_breaker_unknown_threshold" type="number" min="1" max="20" value="2">
                                </label>
                                <label>
                                    <span>自动复核公开链接漂移（零模型费）</span>
                                    <select class="md-input" id="msRunPubChecksSelect" name="run_publication_drift_checks">
                                        <option value="1">开启（经安全出站只读核查）</option>
                                        <option value="0">关闭</option>
                                    </select>
                                </label>
                                <label>
                                    <span>提及率异动告警阈值（%）</span>
                                    <input class="md-input" id="msMentionDropInput" name="mention_drop_threshold_pct" type="number" min="5" max="80" value="15">
                                </label>
                                <label>
                                    <span>可选 Webhook 通道（仅异动推送）</span>
                                    <select class="md-input" id="msWebhookChannelSelect" name="webhook_channel">
                                        <option value="">仅站内告警（不推送外部 Webhook）</option>
                                        <option value="feishu">飞书机器人 Webhook</option>
                                        <option value="dingtalk">钉钉机器人 Webhook</option>
                                        <option value="wecom">企业微信机器人 Webhook</option>
                                        <option value="generic">通用 HTTPS JSON Webhook</option>
                                    </select>
                                </label>
                                <label>
                                    <span>HTTPS Webhook 地址（加密保存，不回显明文）</span>
                                    <input class="md-input md-input--mono" id="msWebhookUrlInput" name="webhook_url" type="url" maxlength="1000" autocomplete="off" placeholder="留空保留已保存地址；输入新 https:// 地址覆盖">
                                </label>
                                <div class="form-actions span-2">
                                    <button class="md-btn md-btn--primary md-btn--sm" id="msSaveButton" type="submit">保存巡检策略</button>
                                    <button class="md-btn md-btn--secondary md-btn--sm" id="msResetBreakerButton" type="button" hidden>已排查并重置熔断</button>
                                    <button class="md-btn md-btn--secondary md-btn--sm" id="msClearWebhookButton" type="button" hidden>清除已保存 Webhook</button>
                                    <p class="md-status" id="msStatusMessage" role="status" aria-live="polite"></p>
                                </div>
                            </form>
                            <div class="rm-list" id="msAlertsList"></div>
                        </div>
                    </section>
                        </div>
                    </details>
                    <section class="md-panel" aria-labelledby="projectHomeActivityTitle">
                        <div class="md-panel-head"><h2 id="projectHomeActivityTitle">最近动态</h2><a class="md-link" href="#asset">全部报告与文章 →</a></div>
                        <ol class="timeline" id="projectHomeActivity" hidden></ol>
                        <div class="md-empty md-empty--sm" id="projectHomeActivityEmpty"><div class="md-empty-title" id="projectHomeActivityEmptyTitle">正在读取动态…</div></div>
                    </section>
                    </div>
                </section>
            </div>
            <section class="project-settings-page" id="projectSettingsSection" hidden aria-labelledby="projectSettingsTitle">
                <div class="project-directory-heading"><div><h2 id="projectSettingsTitle" tabindex="-1">项目设置</h2><p class="project-settings-target" id="projectSettingsName"></p></div><button class="md-btn md-btn--secondary md-btn--sm" id="projectSettingsBackButton" type="button">返回工作台</button></div>
                <section class="md-panel">
                    <div class="md-panel-head"><h3>项目档案</h3><button class="md-btn md-btn--secondary md-btn--sm" id="editProjectButton" type="button" aria-expanded="false" aria-controls="settingsWrap">编辑</button></div>
                    <div class="md-panel-body">
                            <dl class="dossier" id="pjDossier"></dl>
                            <div class="settings-wrap" id="settingsWrap" hidden>
<form class="pj-formbody settings-form" id="settingsForm">
                                    <div class="md-legend pj-legend">基础档案</div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-name">项目名称 <span class="req">*</span></label>
                                        <div class="md-field"><input id="settingsProject-name" class="md-input" name="name" required maxlength="255" placeholder="请输入项目名称"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-brand_name">品牌 / 产品名</label>
                                        <div class="md-field"><input id="settingsProject-brand_name" class="md-input" name="brand_name" maxlength="255" placeholder="希望在 AI 回答中被提及和推荐的品牌或产品名称"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-brand_url">官网地址（选填）</label>
                                        <div class="md-field">
                                            <input id="settingsProject-brand_url" aria-describedby="settingsProject-brand_url-help" class="md-input" name="brand_url" type="url" maxlength="500" autocomplete="off" placeholder="https://example.com">
                                            <label class="pj-checkbox-row"><input id="settingsProject-no_independent_website" name="no_independent_website" type="checkbox" value="1"> <span>暂无独立官网（以平台官号与第三方信源为主）</span></label>
                                            <div class="md-field-hint" id="settingsProject-brand_url-help">填写公开可访问的官网链接，用于官网技术体检与页面分析；暂时没有可勾选上方选项，不再提示缺失官网。</div>
                                        </div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-target_market">目标客户 / 行业</label>
                                        <div class="md-field"><input id="settingsProject-target_market" class="md-input" name="target_market" maxlength="255" placeholder="例如：国内 B2B 企业、科研人员、华东制造业"></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-product_description">产品介绍</label>
                                        <div class="md-field"><textarea id="settingsProject-product_description" aria-describedby="settingsProject-product_description-help" class="md-textarea" name="product_description" maxlength="2000" rows="3" placeholder="一句话说明产品解决什么问题、核心功能和服务对象"></textarea><div class="md-field-hint" id="settingsProject-product_description-help">会作为固定背景自动带入后续 AI 诊断和内容生成。</div></div>
                                    </div>
                                    <div class="md-legend pj-legend">AI 分析与内容参考（选填）</div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-target_keywords">客户常搜的词或问题</label>
                                        <div class="md-field"><textarea id="settingsProject-target_keywords" aria-describedby="settingsProject-target_keywords-help" class="md-textarea" name="target_keywords" rows="3" placeholder="每行一条，填写客户搜索或问 AI 时常用的词或问题"></textarea><div class="md-field-hint" id="settingsProject-target_keywords-help">用于意图挖掘、内容选题与发布标签同步，也可直接用下方「AI 推荐关键词」生成。</div></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-competitors">主要竞品</label>
                                        <div class="md-field"><textarea id="settingsProject-competitors" aria-describedby="settingsProject-competitors-help" class="md-textarea" name="competitors" rows="3" placeholder="每行一个同行品牌名"></textarea><div class="md-field-hint" id="settingsProject-competitors-help">用于综合诊断和回答声量对比，也可直接用下方「AI 推荐竞品」生成。</div></div>
                                    </div>
                                    <div class="pj-field">
                                        <label class="md-field-label" for="settingsProject-goals">重点优化方向</label>
                                        <div class="md-field"><textarea id="settingsProject-goals" aria-describedby="settingsProject-goals-help" class="md-textarea" name="goals" maxlength="2000" rows="2" placeholder="例如：希望用户在 AI 询问选型推荐时更常提到我们的核心功能"></textarea><div class="md-field-hint" id="settingsProject-goals-help">选填；留空时系统会自动使用默认的品牌可见度与引用率目标。</div></div>
                                    </div>
                                    <div class="md-formfoot pj-formfoot">
                                        <button class="md-btn md-btn--primary md-btn--sm" type="submit">保存设置</button>
                                        <button class="md-btn md-btn--secondary md-btn--sm" id="cancelEditProjectButton" type="button">取消</button>
                                        <p class="md-status" id="settingsMessage"></p>
                                    </div>
                                </form>
                            </div>
                </div></section>
                            {{-- 2026-09-04 拆版式 · 步骤 1：从「诊断与路线」搬过来的「AI 辅助建议」。
                                 落点选这里是因为它写的就是上面这张档案里的「目标关键词」和「竞品」
                                 两栏（两个「填入项目…」按钮走 PATCH /api/v1/projects/{id}）。
                                 ⚠️ 零件全部换成本页的共用件（geo-base.css 的 .md-*）：项目管理页
                                    09-03 已经整页迁过去了，混两套按钮就是老板 09-04 说的
                                    「大的大小的小」。
                                 ⚠️ 标签走 .md-field 的原生竖排（标签在输入上面），不套本页的
                                    .pj-field 横排行：这一列实宽只有 ~314px，130px 的标签列会把
                                    输入框压到 170px，一个网址都看不全。
                                 ⚠️ 所有 id 一个不改 —— geo-entry.js 全部按 id 取元素。 --}}
                <section class="md-panel" id="projectSettingsAiPanel">
                    <div class="md-panel-head"><h3>AI 辅助 · 让 AI 推荐关键词与竞品</h3></div>
                    <div class="md-panel-body">
                            <div class="skill-suggest-section" id="skillSuggestSection">
                                <div class="suggest-forms">
                                    <div>
                                    <h4>推荐关键词</h4>
                                    <form id="suggestKeywordsForm">
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestKeywordDomain">业务领域 / 官网</label>
                                            <input id="suggestKeywordDomain" class="md-input" name="domain" maxlength="500" placeholder="例如：https://example.com 或 SaaS 协作工具">
                                        </div>
                                        <div class="md-formfoot suggest-foot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" type="submit">推荐关键词</button>
                                            <p class="md-status" id="suggestKeywordsMessage"></p>
                                        </div>
                                    </form>
                                    </div>
                                    <div>
                                    <h4>推荐竞品</h4>
                                    <form id="suggestCompetitorsForm">
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorBrand">品牌名称</label>
                                            <input id="suggestCompetitorBrand" class="md-input" name="brand_name" maxlength="200" placeholder="例如：示例科技">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorUrl">官网（可选）</label>
                                            <input id="suggestCompetitorUrl" class="md-input" name="brand_url" type="url" maxlength="500" placeholder="https://example.com">
                                        </div>
                                        <div class="md-field">
                                            <label class="md-field-label" for="suggestCompetitorDescription">业务描述（可选）</label>
                                            <textarea id="suggestCompetitorDescription" class="md-textarea" name="description" rows="2" maxlength="2000" placeholder="一句话描述业务"></textarea>
                                        </div>
                                        <input type="hidden" name="project_id" value="">
                                        <div class="md-formfoot suggest-foot">
                                            <button class="md-btn md-btn--secondary md-btn--sm" type="submit">推荐竞品</button>
                                            <p class="md-status" id="suggestCompetitorsMessage"></p>
                                        </div>
                                    </form>
                                    </div>
                                </div>
                                {{-- 两个推荐各有自己的结果槽。改前两个函数写的是同一个容器，
                                     先推荐关键词、再推荐竞品，关键词那张卡连同「填入项目关键词」
                                     按钮会被整块抹掉，用户刚拿到的结果就没了。
                                     ⚠️ 外层容器 id 保留：换项目时的整体重置仍然按它来找槽位清空。 --}}
                                <div class="skill-suggest-result" id="skillSuggestResult">
                                    <div id="skillSuggestKeywordsResult"></div>
                                    <div id="skillSuggestCompetitorsResult"></div>
                                </div>
                            </div>
                    </div>
                </section>
                <section class="md-panel" id="projectSettingsDangerPanel"><div class="md-panel-head"><h3>删除项目</h3></div><div class="md-panel-body">
                            <div class="dossier-foot">
                                {{-- 2026-09-21 起：删除 = 进回收站（软删），文章/分析报告原地保留 7 天可恢复，
                                     期满由 geo:projects-purge 才连坐真删；调用流水照旧不删。
                                     客户真正要问的两件事——「文章会不会跟着没」「还有没有后悔药」——
                                     这句话必须同时答上（原版本只说"永久删除不能恢复"，现在不成立了）。 --}}
                                <p class="pj-danger-target" id="deleteProjectTarget"></p>
                                <p>删除后，这个项目会进回收站保留 <b id="deleteProjectRetention">7</b> 天，期内可恢复本地项目、文章、分析报告和自动化任务；已撤回的外站内容需要重新发布。超过保留期后无法恢复，调用流水会保留。</p>
                                <button class="md-btn md-btn--danger md-btn--sm pj-btn-danger" id="deleteProjectButton" type="button" hidden>删除项目</button>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="openProjectTrash" type="button">查看全局回收站</button>
                            </div>
                </div></section>
            </section>
            </section>
