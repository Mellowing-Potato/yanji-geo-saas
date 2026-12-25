<section class="panel workspace-view" id="aikeysPanel" data-workspace-view="aikeys" hidden>
    <div class="panel-heading">
        <div>
            <p class="eyebrow">设置</p>
            <h2>模型配置</h2>
        </div>
        <button class="button secondary small" id="reloadAiKeysButton" type="button">刷新</button>
    </div>
    <p class="muted aikeys-lead">填写你自己的模型 Key 或连接本机 Magpie，仅用于当前工作区。模型费用由你的供应商账户承担；只需配好文本模型即可建立项目并运行核心诊断。</p>
    <p id="aikeysMessage" role="status"></p>
    <div class="aikeys-next-banner" id="aikeysNextBanner" hidden>
        <div class="aikeys-next-copy">
            <strong id="aikeysNextTitle">文本模型已就绪</strong>
            <p class="muted" id="aikeysNextDesc">现在可以建立第一个项目，开始你的首次 AI 搜索诊断。</p>
        </div>
        <button class="button primary small" id="aikeysNextAction" type="button" data-open-workspace-view="projects">下一步：建立第一个项目 →</button>
    </div>
    <div id="aikeyList" class="aikeys-list">
    @php
        $desktopMagpie = \App\Support\PortableDesktopAccess::enabled();
        $slots = [
            'text' => [
                'title' => '文本模型（必填）',
                'required' => true,
                'supportsMagpie' => true,
                'slotLabel' => '文本',
                'labelPlaceholder' => '例如：主力文本模型',
                'summary' => '驱动意图挖掘、综合诊断与文章生成；完成此项即可开始使用工作台。',
            ],
            'image' => [
                'title' => '文生图模型（文章配图 · 可选）',
                'required' => false,
                'supportsMagpie' => true,
                'slotLabel' => '文生图',
                'labelPlaceholder' => '例如：文章配图模型',
                'summary' => '在素材图片库中直接生成文章配图；支持本机 Magpie（含 Qwen 生图等）或第三方 OpenAI 兼容生图 API。',
            ],
            'vision' => [
                'title' => '视觉模型（可选）',
                'required' => false,
                'supportsMagpie' => true,
                'slotLabel' => '视觉',
                'labelPlaceholder' => '例如：素材识图模型',
                'summary' => '识别图片素材内容；未配置时图片材料标记为“未识别”。',
            ],
            'embedding' => [
                'title' => '向量模型（使用知识库时必填）',
                'required' => false,
                'supportsMagpie' => true,
                'slotLabel' => '向量',
                'labelPlaceholder' => '例如：百炼知识库向量',
                'summary' => '把企业知识库文档做成 1024 维语义索引，供写作与诊断按意思精准找资料；可与上方文本模型自由混搭任意供应商。',
            ],
            'visibility' => [
                'title' => '豆包监测',
                'required' => false,
                'supportsMagpie' => false,
                'slotLabel' => '监测',
                'labelPlaceholder' => '例如：火山方舟联网监测',
                'summary' => '运行豆包联网搜索可见性监测时使用，费用按火山方舟账户计算。',
            ],
        ];
        $optionalStarted = false;
    @endphp
    @foreach ($slots as $slot => $meta)
        @php
            $supportsMagpie = $meta['supportsMagpie'];
            $isRequired = $meta['required'];
        @endphp
        @if (!$isRequired && !$optionalStarted)
            @php($optionalStarted = true)
            <div class="model-optional-header">
                <h3>可选能力（按需配置）</h3>
                <p class="muted">初次上手可以先跳过，等用到文章配图、图片识别、知识库或豆包监测时再展开填写；若已配置文本模型，也可一键复用供应商与 Key。</p>
            </div>
            <div class="model-optional-group">
        @endif
        @if (!$isRequired)
        <details class="model-optional-card" data-optional-slot="{{ $slot }}">
            <summary class="model-optional-summary">
                <span class="model-optional-meta">
                    <span class="model-optional-title">{{ $meta['title'] }}</span>
                    <span class="model-optional-desc">{{ $meta['summary'] }}</span>
                </span>
                <span class="model-optional-right">
                    <span class="md-badge md-badge--neutral" data-optional-status="{{ $slot }}">未配置</span>
                    <span class="model-optional-chevron" aria-hidden="true">展开</span>
                </span>
            </summary>
            <div class="model-optional-body">
        @endif
        @if ($supportsMagpie)
        <section class="model-source-section {{ $isRequired ? 'model-slot--required' : 'model-slot--optional' }}" data-magpie-slot="{{ $slot }}" aria-labelledby="model-slot-title-{{ $slot }}">
            <div class="model-config-heading">
                <div class="model-slot-title-row">
                    @if ($isRequired)
                        <span class="md-badge md-badge--primary">必填</span>
                    @endif
                    <h3 id="model-slot-title-{{ $slot }}">{{ $meta['title'] }}</h3>
                </div>
                <span class="muted model-active-source" data-active-model-source aria-live="polite">正在读取当前来源…</span>
            </div>
            <p class="muted model-slot-desc">{{ $meta['summary'] }}</p>
            <div class="model-source-switcher">
                <div class="md-segmented" role="group" aria-label="{{ $meta['title'] }}连接方式" data-source-tabs="{{ $slot }}">
                    <button type="button" class="md-seg" data-source-tab="direct" aria-pressed="true">填写 API Key 直连（推荐）</button>
                    <button type="button" class="md-seg" data-source-tab="magpie" aria-pressed="false">{{ $desktopMagpie ? '本机 Magpie（进阶）' : 'Magpie 网关（进阶）' }}</button>
                </div>
                <span class="muted model-source-hint">未安装 Magpie 的普通用户保持「填写 API Key 直连」即可。</span>
            </div>
            <div class="model-sources" data-active-pane="direct">
        @endif
        <form class="model-config-form" data-model-slot="{{ $slot }}" autocomplete="off">
            <div class="model-config-heading">
                @if ($supportsMagpie)
                    <h4>第三方直连</h4>
                @else
                    <h3>{{ $meta['title'] }}</h3>
                @endif
                <p data-model-status class="muted">未配置</p>
            </div>
            @if ($slot === 'embedding')
                <p>首次配置可直接保存；工作区已有入库材料时，填写目标模型配置（自定义模型请先点击「测试连接」）后点击「更换向量模型并重建索引」，即可保留全部已有材料。</p>
                <p class="muted">知识库只接受 1024 维向量。影子重建完成并原子切换前，在线检索继续只使用原模型与原代际向量，绝不混用。</p>
            @elseif ($slot === 'image')
                <p class="muted">填写 OpenAI 兼容的文生图接口（<code>/images/generations</code>）与生图模型名称；使用本机 Magpie 时可切换到上方“本机 Magpie”标签页。</p>
            @elseif ($slot === 'visibility')
                <p class="muted">联网搜索费用按你的火山方舟账户计算。此处用于单引擎豆包快速接入；如需同时接入阿里云百炼（通义千问）、OpenAI 与豆包做多引擎同题对比，请前往 <a href="/visibility#sec-new">智能回答监测 → 多引擎监测连接管理</a>。</p>
            @endif
            <p class="model-provider-guide" data-provider-guide="{{ $slot }}" role="note">选择供应商后，直接粘贴该平台的 API Key 即可保存；官方接口地址与默认模型已自动匹配。</p>
            <div class="model-field-grid">
                <label for="model-provider-{{ $slot }}">供应商
                    <select id="model-provider-{{ $slot }}" name="provider" required>
                    @foreach (config('ai-providers') as $provider => $preset)
                        @if (($slot !== 'visibility' || $provider === 'volces') && ($slot !== 'embedding' || $preset['embeddings']))
                            <option value="{{ $provider }}">{{ $preset['name'] }}</option>
                        @endif
                    @endforeach
                    </select>
                </label>
                <label for="model-key-{{ $slot }}">
                    <span class="model-key-label-row">
                        <span>API Key</span>
                        <span class="muted model-key-count" data-model-key-count hidden></span>
                    </span>
                    <span class="model-key-input-wrap">
                        <input id="model-key-{{ $slot }}" name="api_key" type="password" maxlength="500" autocomplete="new-password" placeholder="在这里粘贴 API Key；已配置时留空保留">
                        <button type="button" class="model-key-clear" data-clear-api-key hidden aria-label="清空已输入的 API Key" title="清空 API Key">×</button>
                    </span>
                </label>
                <label class="model-field--wide" for="model-name-{{ $slot }}">{{ $slot === 'visibility' ? '方舟模型 ID' : '模型名（默认已推荐，可按需修改）' }}
                    <select id="model-select-{{ $slot }}" class="model-discovered-select" data-direct-model-select hidden aria-label="{{ $meta['slotLabel'] }}可用模型选择"></select>
                    <input id="model-name-{{ $slot }}" name="model" required maxlength="100" placeholder="{{ $slot === 'visibility' ? '填写方舟控制台的模型 ID 或推理接入点 ID' : ($slot === 'embedding' ? '选择供应商后自动推荐，如 text-embedding-v4' : '服务商提供的模型名称') }}" aria-describedby="model-name-help-{{ $slot }}">
                    <span id="model-name-help-{{ $slot }}" class="muted model-field-help" data-model-name-help>这里填写模型的名称或 ID；API Key 请填在上方专用输入框。</span>
                </label>
                <details class="model-advanced-details model-field--wide" data-model-advanced="{{ $slot }}">
                    <summary class="model-advanced-summary">高级参数：接口地址（Base URL）与备注（官方预设已自动匹配，默认无需修改）</summary>
                    <div class="model-field-grid model-advanced-grid">
                        <label class="model-field--wide" for="model-url-{{ $slot }}">Base URL
                            <input id="model-url-{{ $slot }}" name="base_url" type="url" required maxlength="2048" placeholder="服务商提供的 API 地址">
                            <span id="model-url-help-{{ $slot }}" class="muted model-field-help" data-model-url-help hidden></span>
                        </label>
                        <label class="model-field--wide" for="model-label-{{ $slot }}">备注（可选）
                            <input id="model-label-{{ $slot }}" name="label" maxlength="100" placeholder="{{ $meta['labelPlaceholder'] }}">
                        </label>
                    </div>
                </details>
            </div>
            @if ($slot === 'text')
                <label class="model-sync-slots" data-direct-sync-wrap hidden>
                    <input type="checkbox" data-direct-sync-checkbox checked>
                    <span data-direct-sync-label></span>
                </label>
            @endif
            <label data-custom-json hidden><input type="checkbox" name="json_mode">服务支持 JSON 模式</label>
            <div class="model-config-foot">
                <div class="model-config-actions">
                    <button class="button primary small" type="submit">保存配置</button>
                    @if ($slot !== 'visibility')
                        <button class="button secondary small" type="button" data-discover-models>读取可用模型</button>
                    @endif
                    <button class="button secondary small" type="button" data-test-model>测试连接</button>
                    @if (in_array($slot, ['image', 'vision', 'embedding'], true))
                        <button class="button secondary small" type="button" data-reuse-text-key hidden>复用文本模型的供应商与 Key</button>
                    @endif
                    @if ($slot === 'embedding')
                        <button class="button secondary small" type="button" id="embeddingReindexOpenButton" data-embedding-reindex-open>更换向量模型并重建索引</button>
                    @endif
                    <button class="button secondary small" type="button" data-aikey-action="toggle" hidden>停用</button>
                    <button class="button danger small" type="button" data-aikey-action="delete" hidden>删除 Key</button>
                    @if ($supportsMagpie)
                        <button class="button secondary small" type="button" data-use-direct hidden>切回第三方直连</button>
                    @endif
                </div>
                <p class="muted model-cost-note">测试连接会消耗少量 tokens。</p>
            </div>
            <p data-model-message role="status"></p>
        </form>
        @if ($slot === 'embedding')
            <div class="callout" id="embeddingReindexStatusBox" hidden>
                <strong id="embeddingReindexStatusTitle">向量索引重建状态</strong>
                <p class="muted" id="embeddingReindexStatusSummary" role="status" aria-live="polite"></p>
                <p class="form-message" id="embeddingReindexStatusError" role="status" aria-live="polite" hidden></p>
                <div class="model-config-actions" id="embeddingReindexStatusActions" hidden>
                    <button class="button primary small" type="button" id="embeddingReindexRetryButton" hidden>重试未完成批次</button>
                    <button class="button danger small" type="button" id="embeddingReindexCancelButton" hidden>取消重建并保留原模型</button>
                    <button class="button secondary small" type="button" id="embeddingReindexRefreshButton">刷新进度</button>
                </div>
            </div>
            <dialog id="embeddingReindexDialog" class="geo-ui-dialog" aria-labelledby="embeddingReindexDialogTitle">
                <form id="embeddingReindexConfirmForm">
                    <h2 id="embeddingReindexDialogTitle">更换向量模型并重建索引</h2>
                    <p id="embeddingReindexDialogWarning">系统将为当前工作区已有知识切片在独立新代际重新计算 1024 维向量（不重抓网页、不重跑 PDF 视觉识别，原文档与切片 ID 保持不变）。全部完成并原子切换前，在线检索继续使用原模型；重建会产生目标供应商的向量化调用费用。</p>
                    <p id="embeddingReindexDialogSummary" role="status" aria-live="polite">正在读取受影响材料与预估批次…</p>
                    <p class="form-message" id="embeddingReindexDialogMessage" role="status" aria-live="polite"></p>
                    <div class="geo-ui-dialog-actions">
                        <button type="button" class="button secondary small" id="embeddingReindexDialogCancel">取消</button>
                        <button type="submit" class="button primary small" id="embeddingReindexDialogSubmit" data-dialog-accept disabled>确认重建并切换</button>
                    </div>
                </form>
            </dialog>
        @endif
        @if ($supportsMagpie)
            <div class="model-magpie">
                <h4>Magpie</h4>
                <p class="muted">可选的本机模型入口。<a href="https://github.com/yetone/magpie" target="_blank" rel="noopener noreferrer">Magpie 项目与安装说明</a>；第三方直连配置会继续保留。</p>
                <p class="muted" data-magpie-authorization>{{ $desktopMagpie ? '正在读取本机连接状态…' : '正在读取部署授权…' }}</p>
                @if($desktopMagpie)
                    <p class="muted">{{ $slot === 'text' ? '先启动这台电脑上的 Magpie，再点击连接。若当前尚未配置第三方文本模型，将自动选用推荐模型并同步启用识图与生图（已有第三方直连会继续保留，不会发起推理请求）。' : '先启动这台电脑上的 Magpie，再点击连接。此操作只检测并允许本机连接，不会发送生成请求或切换当前模型来源。' }}</p>
                    <div class="model-config-actions">
                        <button class="button secondary small" type="button" data-magpie-local-connect disabled>连接本机 Magpie</button>
                    </div>
                @endif
                <form class="model-magpie-form" autocomplete="off" hidden>
                    <p class="muted">{{ $desktopMagpie ? '模型和上游账号在 Magpie 中管理。连接后请从目录选择模型，保存后再设为当前用途。' : '模型和上游账号在 Magpie 中管理。请先启动 Magpie，再保存连接并读取模型目录。' }}</p>
                    <div class="model-field-grid">
                        <label for="magpie-target-{{ $slot }}">{{ $desktopMagpie ? '连接目标' : '部署授权目标' }}
                            <select id="magpie-target-{{ $slot }}" name="target_alias" required></select>
                        </label>
                        <label for="magpie-model-{{ $slot }}">模型
                            <select id="magpie-model-{{ $slot }}" name="model" disabled></select>
                        </label>
                    </div>
                    <p class="muted" data-magpie-endpoint></p>
                    <label for="magpie-key-{{ $slot }}" data-magpie-key>Gateway Key
                        <input id="magpie-key-{{ $slot }}" name="api_key" type="password" maxlength="4096" autocomplete="new-password" aria-describedby="magpie-key-status-{{ $slot }}">
                        <span class="muted model-field-help" id="magpie-key-status-{{ $slot }}" data-magpie-key-status></span>
                    </label>
                    <p class="muted" data-magpie-model-status></p>
                    <p class="muted">{{ $slot === 'text' ? '读取目录会检测服务与鉴权，不发送生成请求。选择模型并保存后会自动启用文本模型，并为未配置的识图与生图自动绑定 Magpie（不会覆盖已有第三方直连）。' : '读取目录会检测服务与鉴权，不发送生成请求。保存配置后可单独切换来源。' }}</p>
                    <div class="model-config-actions">
                        <button class="button primary small" type="submit" data-magpie-action="save">保存 Magpie 配置</button>
                        <button class="button secondary small" type="button" data-magpie-action="directory" disabled>检测服务并读取目录</button>
                        @if ($slot === 'embedding')
                            <button class="button secondary small" type="button" data-magpie-action="test" hidden>测试 1024 维连接</button>
                        @endif
                        <button class="button primary small" type="button" data-magpie-action="activate" hidden>设为{{ $meta['slotLabel'] }}模型</button>
                        <button class="button secondary small" type="button" data-magpie-action="toggle" hidden>停用 Magpie 连接</button>
                    </div>
                </form>
                <p class="form-message" data-magpie-message role="status"></p>
            </div>
            </div>
        </section>
        @endif
        @if (!$isRequired)
            </div>
        </details>
        @endif
    @endforeach
    @if ($optionalStarted)
        </div>
    @endif
    </div>
</section>
