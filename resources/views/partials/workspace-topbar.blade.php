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
            <button class="topbar-brand-edit" id="topbarBrandEditButton" type="button" hidden aria-label="更换品牌 Logo 与名称" title="更换品牌 Logo 与名称">换 Logo</button>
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
