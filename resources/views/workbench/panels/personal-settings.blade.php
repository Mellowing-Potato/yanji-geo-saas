<section class="workspace-view panel geo-account-panel" data-workspace-view="personal-settings" hidden>
                @if(\App\Support\PortableDesktopAccess::enabled())
                    <p class="hint">这是你的本机工作区，无需设置登录邮箱或密码。</p>
                @else
                    <form id="personalProfileForm"><label for="personalName">昵称</label><input id="personalName" required maxlength="80"><label for="personalEmail">登录邮箱</label><input id="personalEmail" type="email" required maxlength="254"><label for="profileCurrentPassword">当前密码（修改邮箱时必填）</label><input id="profileCurrentPassword" type="password" autocomplete="current-password" maxlength="128"><button class="button primary" id="savePersonalProfile">保存资料</button><p id="personalProfileMessage" role="status"></p></form>
                @endif
                <form id="workspaceNameForm">
                    <label for="workspaceName">工作区名称</label>
                    <input id="workspaceName" maxlength="80" placeholder="例如：示例文旅内容组" disabled>
                    <p class="hint" id="workspaceNameHelp">正在确认是否可以修改名称，请稍候。</p>
                    <button class="button primary" id="saveWorkspaceName" type="submit" disabled>保存工作区名称</button>
                    <p class="form-message" id="workspaceNameMessage" role="status"></p>
                </form>

                <section class="brand-settings-card" id="brandSettingsCard" aria-labelledby="brandSettingsHeading">
                    <div class="brand-settings-head">
                        <div>
                            <h3 id="brandSettingsHeading">品牌标识（Logo 与名称）</h3>
                            <p class="hint" id="brandSettingsHelp">支持自定义左上角 Logo、登录页 Logo 与页面标题。图片保存在实例数据目录，升级不会丢失。</p>
                        </div>
                        <span class="md-badge md-badge--neutral" id="brandEffectiveSource">默认标识</span>
                    </div>

                    <div class="brand-preview-box" id="brandPreviewBox">
                        <img class="brand-preview-img" id="brandPreviewImg" src="/brand/yanji/v1/yanji-compact.svg" alt="品牌 Logo 预览">
                        <div class="brand-preview-meta">
                            <strong id="brandPreviewTitle">言及</strong>
                            <span class="hint" id="brandPreviewCaption">预览效果（顶栏等比展示，不会拉伸变形）</span>
                        </div>
                    </div>

                    <form id="brandSettingsForm" novalidate>
                        <div id="brandScopeField" hidden>
                            <label for="brandScopeSelect">生效范围</label>
                            <select id="brandScopeSelect" disabled>
                                <option value="instance">整个实例（含登录页、标题与默认工作台）</option>
                                <option value="workspace">仅当前工作区（覆盖实例默认，与其他工作区隔离）</option>
                            </select>
                        </div>

                        <label for="brandNameInput">自定义品牌名称（最多 40 字，留空沿用默认）</label>
                        <input id="brandNameInput" type="text" maxlength="40" autocomplete="off" placeholder="例如：焱森" disabled>

                        <label for="brandLogoInput">更换 Logo 图片（仅支持 PNG、WebP、JPG，最大 2 MB，不支持 SVG）</label>
                        <input id="brandLogoInput" type="file" accept="image/png,image/jpeg,image/webp" disabled>
                        <p class="hint" id="brandLogoFileHint">建议上传透明底横向图片（如 518×180 或 2 倍高清 PNG）。</p>

                        <div class="brand-settings-actions">
                            <button class="button primary" id="saveBrandSettings" type="submit" disabled>保存品牌标识</button>
                            <button class="button secondary" id="resetBrandSettings" type="button" disabled>恢复默认</button>
                        </div>
                        <p class="form-message" id="brandSettingsMessage" role="status" aria-live="polite"></p>
                    </form>
                </section>
            </section>
