@php
    $workspaceTopbarSpa = ($mode ?? 'spa') === 'spa';
    $workspaceBrandName = app(\App\Services\Branding\BrandingService::class)->instanceBranding()['effective_brand_name'];
    $workspaceDesktopMode = \App\Support\PortableDesktopAccess::enabled();
    $workspaceHelpUrl = trim((string) config('brand.help_url', ''));
    $workspaceWebsiteUrl = (string) config('instance.website_url', '');
    $workspaceSearchIndex = [];
    foreach (\App\Support\WorkspaceNavigation::menus() as $menu => $groups) {
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                if ($item['hidden'] || ($item['flag'] && !config('geo.'.$item['flag'], false))) continue;
                if ($workspaceDesktopMode && $item['view'] === 'account-security') continue;
                $workspaceSearchIndex[] = [
                    'label' => $item['label'], 'view' => $item['view'], 'page' => $item['page'],
                    'group' => ($menu === 'settings' ? '设置 · ' : '').($group['label'] ?: '项目'),
                    'roles' => $item['roles'], 'platformOnly' => $group['key'] === 'platform',
                ];
            }
        }
    }
@endphp
<header class="topbar workspace-topbar" inert>
    <div class="topbar-context">
        <div class="topbar-brand">
            <x-yanji-logo variant="compact" :label="$workspaceBrandName" class="topbar-logo" width="128" height="44" />
            <span class="topbar-title">GEO</span>
        </div>
        <span class="topbar-divider" aria-hidden="true"></span>
        <span class="topbar-workspace-id" id="workspaceIdentity" hidden></span>
        @if($workspaceTopbarSpa)
            <button class="workspace-menu-toggle" id="workspaceMobileMenuToggle" type="button" aria-label="打开工作台菜单" aria-controls="workspaceSidebar" aria-expanded="false">菜单</button>
        @else
            <button class="geo-page-menu-toggle" id="geoPageMenuToggle" type="button" aria-label="打开工作台菜单" aria-controls="geoPageSidebar" aria-expanded="false" disabled>菜单</button>
        @endif
    </div>
    <span class="topbar-spacer"></span>
    <div class="workspace-global-actions">
        <button class="workspace-search" id="workspaceSearchButton" type="button" aria-haspopup="dialog" aria-controls="workspaceCommandPalette" aria-label="搜索页面、文章和操作（⌘K / Ctrl+K）">
            <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8.75" cy="8.75" r="5.25"/><path d="m12.75 12.75 4 4"/></svg><span>搜索页面、文章…</span><kbd>⌘K</kbd>
        </button>
        <div class="workspace-create">
            <button class="workspace-create-button" id="workspaceNewButton" type="button" aria-haspopup="menu" aria-expanded="false" aria-controls="workspaceNewMenu"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 4.5v11M4.5 10h11"/></svg>新建</button>
            <div class="workspace-create-menu" id="workspaceNewMenu" role="menu" aria-label="新建" hidden>
                <button type="button" role="menuitem" data-shell-action="write">写新文章<span>内容生产</span></button>
                <button type="button" role="menuitem" data-shell-action="skill">执行技能<span>诊断、拓词等</span></button>
                <button type="button" role="menuitem" data-shell-action="import">导入 URL</button>
                <button type="button" role="menuitem" data-shell-action="project">新建项目</button>
            </div>
        </div>
        <button class="workspace-guide-button" id="workspaceGuideButton" type="button" aria-haspopup="dialog" aria-controls="workspaceGuideDialog">上手指南</button>
    </div>

    @if($workspaceHelpUrl !== '')
        <a class="workspace-help" href="{{ $workspaceHelpUrl }}" aria-label="帮助文档" title="帮助文档"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="7.25"/><path d="M8.1 7.75a2.1 2.1 0 0 1 3.85 1.15c0 1.25-1.95 1.55-1.95 2.75"/><circle cx="10" cy="14.2" r=".75" fill="currentColor" stroke="none"/></svg></a>
    @endif
    <details class="topbar-user" id="accountMenu">
        <summary id="accountMenuButton" aria-label="打开用户菜单">
            <span class="topbar-avatar" aria-hidden="true"><svg viewBox="0 0 20 20"><circle cx="10" cy="6.75" r="2.9"/><path d="M4.5 16.5v-1.25a5.5 5.5 0 0 1 11 0v1.25"/></svg></span>
            <span id="userLabel">—</span><svg class="topbar-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="m5.5 7.75 4.5 4.5 4.5-4.5"/></svg>
        </summary>
        <div class="topbar-user-panel">
            <p class="topbar-user-caption">{{ $workspaceDesktopMode ? '本机工作区' : '当前登录' }}</p><p id="accountMenuIdentity"></p>
            <p class="topbar-user-help" id="accountMenuWorkspace"></p>
            @unless($workspaceDesktopMode)<p class="topbar-user-help" id="accountMenuPhone"></p>@endunless
            <a id="accountLink" href="{{ $workspaceTopbarSpa ? '#personal-settings' : '/#personal-settings' }}" data-shell-view="personal-settings">个人设置</a>
            @unless($workspaceDesktopMode)<a id="accountSecurityLink" href="{{ $workspaceTopbarSpa ? '#account-security' : '/#account-security' }}" data-shell-view="account-security">账号安全</a>@endunless
            @if($workspaceTopbarSpa)
                <button type="button" data-shell-view="usage">用量明细</button>
                <button type="button" data-shell-view="personal-settings">全部设置</button>
            @else
                <a href="/#usage" data-shell-view="usage">用量明细</a>
                <a href="/#personal-settings" data-shell-view="personal-settings">全部设置</a>
            @endif
            @if($workspaceHelpUrl !== '')
                <a href="{{ $workspaceHelpUrl }}">帮助文档</a>
            @endif
            @if($workspaceWebsiteUrl)<a href="{{ $workspaceWebsiteUrl }}">返回官网</a>@endif
            @unless($workspaceDesktopMode)<button class="button secondary small" id="accountLogoutButton" type="button">退出登录</button>@endunless
        </div>
    </details>
</header>
<script type="application/json" id="workspaceNavigationIndex" nonce="{{ $cspNonce }}">@json($workspaceSearchIndex)</script>
<dialog class="workspace-command" id="workspaceCommandPalette" aria-label="搜索页面、文章和操作">
    <div class="workspace-command-input"><input id="workspaceCommandInput" type="search" autocomplete="off" placeholder="搜索页面、文章，或输入要做的事" aria-label="搜索页面、文章和操作" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="workspaceCommandResults"><kbd>Esc</kbd></div>
    <ul id="workspaceCommandResults" class="workspace-command-results" role="listbox" aria-label="搜索结果"></ul>
</dialog>
<dialog class="workspace-guide-dialog" id="workspaceGuideDialog" aria-labelledby="workspaceGuideTitle">
    <div class="workspace-guide-head">
        <div>
            <p class="workspace-guide-kicker">GEO 小白速查地图</p>
            <h2 id="workspaceGuideTitle">什么是 GEO？4 步跑通 AI 搜索优化</h2>
        </div>
        <button class="workspace-guide-close" id="workspaceGuideClose" type="button" aria-label="关闭上手指南">✕</button>
    </div>
    <div class="workspace-guide-body">
        <p class="workspace-guide-lead"><strong>GEO（生成式引擎优化）</strong>就是让豆包、通义千问、DeepSeek、ChatGPT 等 AI 搜索认识你的品牌，并在客户提问选型时优先、准确地引用你的官方内容。</p>
        <ol class="workspace-guide-steps">
            <li class="workspace-guide-step">
                <span class="workspace-guide-ix">01</span>
                <div class="workspace-guide-copy">
                    <strong>配好文本模型（只做 1 次）</strong>
                    <p>填入你自己的 DeepSeek、阿里云百炼或火山方舟 API Key（或连接本机 Magpie），即可驱动诊断与写作。</p>
                    <div class="workspace-guide-links"><button type="button" class="workspace-guide-action" data-guide-target="aikeys">去配置模型 →</button></div>
                </div>
            </li>
            <li class="workspace-guide-step">
                <span class="workspace-guide-ix">02</span>
                <div class="workspace-guide-copy">
                    <strong>建项目并挖出客户常问 AI 的问题</strong>
                    <p>填品牌名与一句话简介建好项目，先跑「意图挖掘」或「综合诊断」，看清客户在 AI 里怎么搜你的行业。</p>
                    <div class="workspace-guide-links"><button type="button" class="workspace-guide-action" data-guide-target="projects">项目工作台 →</button><button type="button" class="workspace-guide-action" data-guide-target="skill">去挖掘提问 →</button></div>
                </div>
            </li>
            <li class="workspace-guide-step">
                <span class="workspace-guide-ix">03</span>
                <div class="workspace-guide-copy">
                    <strong>生成专业文章并发到公开平台</strong>
                    <p>挑高意向问题生成科普、对比或榜单文章；人工核对定稿后，一键复制或配合草稿助手发到知乎、公众号、头条、掘金等平台并回填真实公开链接。</p>
                    <div class="workspace-guide-links"><button type="button" class="workspace-guide-action" data-guide-target="content-library">去文章库 →</button><button type="button" class="workspace-guide-action" data-guide-page="manual-publish">去平台发稿 →</button></div>
                </div>
            </li>
            <li class="workspace-guide-step">
                <span class="workspace-guide-ix">04</span>
                <div class="workspace-guide-copy">
                    <strong>实测 AI 回答有没有提到你</strong>
                    <p>在「智能回答监测」输入 1～3 个客户常问问题，查看豆包、千问等真实联网回答与引用来源，按反馈持续优化。</p>
                    <div class="workspace-guide-links"><button type="button" class="workspace-guide-action" data-guide-page="visibility">去监测 AI 回答 →</button></div>
                </div>
            </li>
        </ol>
        <details class="workspace-guide-faq">
            <summary>常见疑惑：工作台里有 4 处填品牌资料的地方，我该填哪个？</summary>
            <ul class="workspace-guide-faq-list">
                <li><strong>① 项目设置 → 项目档案（必做 1 次）</strong>：填品牌名、官网与一句话产品介绍，所有诊断和写作都会自动带上它。</li>
                <li><strong>② 内容 → 企业知识库（选做）</strong>：上传 PDF、PPT、FAQ 等长文档，供 AI 写文章时按语义查阅资料（需另配 1024 维向量模型）。</li>
                <li><strong>③ 项目主页 → 品牌事实卡（进阶）</strong>：登记绝不能说错的价格、官网、资质标准答案，用来免模型费核对 AI 回答有没有说错。</li>
                <li><strong>④ 项目主页 → 内容实体档案（进阶）</strong>：补充企业全称、实名引语白名单与官方主页，供独立站生成结构化代码使用。</li>
            </ul>
        </details>
    </div>
</dialog>
