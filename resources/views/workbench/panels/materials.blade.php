<section class="materials-panel workspace-view md-app" id="materialsPanel" data-workspace-view="materials" hidden>
                    <div class="view-title">
                        <h1>素材</h1>
                        <span class="vt-sub">管理标题、关键词、图片与作者，供内容生成时选用。</span>
                        <span class="spacer"></span>
                        <button class="md-btn md-btn--secondary" id="matGenerateButton" type="button" hidden>批量生成标题</button>
                        <button class="md-btn md-btn--secondary" id="matImageGenerateButton" type="button" hidden>AI 生成配图</button>
                        <button class="md-btn md-btn--primary" id="matAddButton" type="button">＋ 新增</button>
                    </div>
                    <div class="md-panel mat-form-panel" id="matFormPanel" hidden>
                        <div class="md-panel-head"><h2 id="matFormTitle">新增素材</h2><div class="spacer"></div><button class="md-btn md-btn--ghost md-btn--sm" id="matCancelFormButton" type="button">收起</button></div>
                        <div class="md-panel-body">
                        <form class="form-sheet" id="matForm" novalidate></form>
                        </div>
                    </div>

                    <div class="md-panel mat-form-panel" id="matGeneratePanel" hidden>
                        <div class="md-panel-head"><h2>批量生成标题</h2><div class="spacer"></div><button class="md-btn md-btn--ghost md-btn--sm" id="matCancelGenerateButton" type="button">收起</button></div>
                        <div class="md-panel-body">
                        <form class="form-sheet" id="matGenerateForm" novalidate>
                            <div class="frow">
                                <label for="materialGenerate-keywords">种子关键词 <span class="req">*</span></label>
                                <div class="fwrap"><textarea aria-describedby="materialGenerate-keywords-help" id="materialGenerate-keywords" name="keywords" rows="3" required placeholder="每行一个关键词，例如：&#10;SaaS 协作&#10;远程办公"></textarea><div class="hint" id="materialGenerate-keywords-help">基于这些关键词让 AI 生成标题，生成结果直接写入标题库。</div></div>
                            </div>
                            <div class="frow">
                                <label for="materialGenerate-count">数量</label>
                                <div class="fwrap"><input aria-describedby="materialGenerate-count-help" id="materialGenerate-count" name="count" type="number" min="1" max="50" value="5"><div class="hint" id="materialGenerate-count-help">1–50，默认 5。</div></div>
                            </div>
                            <div class="frow">
                                <label for="materialGenerate-style">风格</label>
                                <div class="fwrap">
                                    <select id="materialGenerate-style" name="style">
                                        <option value="professional" selected>专业</option>
                                        <option value="attractive">吸引人</option>
                                        <option value="seo">SEO</option>
                                        <option value="creative">创意</option>
                                        <option value="question">疑问</option>
                                    </select>
                                </div>
                            </div>
                            <div class="frow">
                                <label for="materialGenerate-category">分类</label>
                                <div class="fwrap"><input id="materialGenerate-category" name="category" maxlength="120" placeholder="可选，统一打标"></div>
                            </div>
                            <div class="frow">
                                <div class="fwrap"><button class="button primary" type="submit" id="matGenerateSubmit">生成并写入标题库</button><span id="matGenerateError" class="at-form-error" role="alert"></span></div>
                            </div>
                        </form>
                        </div>
                    </div>

                    <div class="md-panel mat-form-panel" id="matImageGeneratePanel" hidden>
                        <div class="md-panel-head"><h2>AI 生成配图</h2><div class="spacer"></div><button class="md-btn md-btn--ghost md-btn--sm" id="matCancelImageGenerateButton" type="button">收起</button></div>
                        <div class="md-panel-body">
                        <form class="form-sheet" id="matImageGenerateForm" novalidate>
                            <div class="frow">
                                <label for="matImagePrompt">画面描述 <span class="req">*</span></label>
                                <div class="fwrap"><textarea aria-describedby="matImagePromptHelp" id="matImagePrompt" name="prompt" rows="3" required minlength="2" maxlength="2000" placeholder="描述需要生成的配图主题、构图与风格，例如：简洁扁平科技风插画，展示企业知识图谱与 AI 搜索引用关系，浅绿与白色主调，无文字"></textarea><div class="hint" id="matImagePromptHelp">使用你在「模型配置」中绑定的文生图模型（支持本机 Magpie 或第三方生图 API）；生成后自动保存到图片库。</div></div>
                            </div>
                            <div class="frow">
                                <label for="matImageSize">尺寸比例</label>
                                <div class="fwrap">
                                    <select id="matImageSize" name="size">
                                        <option value="1024x1024" selected>1:1 方形（1024×1024）</option>
                                        <option value="1536x1024">3:2 横图（1536×1024）</option>
                                        <option value="1024x1536">2:3 竖图（1024×1536）</option>
                                        <option value="1280x720">16:9 宽屏（1280×720）</option>
                                        <option value="1664x928">16:9 高清（1664×928）</option>
                                    </select>
                                </div>
                            </div>
                            <div class="frow">
                                <label for="matImageTitle">素材标题</label>
                                <div class="fwrap"><input id="matImageTitle" name="title" maxlength="255" placeholder="可选，留空自动取画面描述前 60 字"></div>
                            </div>
                            <div class="frow">
                                <div class="fwrap mat-image-gen-actions">
                                    <button class="button primary" type="submit" id="matImageGenerateSubmit">生成并存入图片库</button>
                                    <button class="md-btn md-btn--ghost md-btn--sm" type="button" id="matImageConfigLink" hidden>前往配置生图模型 →</button>
                                </div>
                            </div>
                            <p id="matImageGenerateStatus" class="form-message" role="status" aria-live="polite"></p>
                            <div id="matImageGeneratePreview" class="mat-image-gen-preview" hidden></div>
                        </form>
                        </div>
                    </div>

                    <div class="md-panel">
                    <div class="md-panel-head mat-panel-head">
                        <div class="mat-seg-tabs md-tabs" role="tablist" aria-label="素材类型" id="matTabs">
                            <button class="md-tab" role="tab" aria-selected="true" data-mat-tab="title">标题库</button>
                            <button class="md-tab" role="tab" aria-selected="false" data-mat-tab="keyword">关键词库</button>
                            <button class="md-tab" role="tab" aria-selected="false" data-mat-tab="image">图片库</button>
                            <button class="md-tab" role="tab" aria-selected="false" data-mat-tab="author">作者库</button>
                        </div>
                    </div>
                    <div class="callout" id="matMessage"></div>
                    <div data-state-host id="matHost">
                        <div data-state="populated">
                            <div class="md-tablewrap">
                                <table class="md-table">
                                    <thead id="matHead"></thead>
                                    <tbody id="matRows"></tbody>
                                </table>
                            </div>
                        </div>
                        <div data-state="loading" hidden>
                            <div class="md-skeleton" role="status" aria-label="加载中"><div class="md-sk md-sk--w80"></div><div class="md-sk md-sk--w60"></div><div class="md-sk md-sk--w80"></div><div class="md-sk md-sk--w40"></div></div>
                        </div>
                        <div data-state="empty" hidden>
                            <div class="md-empty">
                                <div class="em-icon">✎</div>
                                <div class="md-empty-title">素材还是空的</div>
                                <p>点右上角「＋ 新增」把素材写进来；标题库可用「批量生成标题」，图片库可用「AI 生成配图」。</p>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="matEmptyImageGenerateButton" type="button" hidden>AI 生成配图</button>
                            </div>
                        </div>
                        <div data-state="error" hidden>
                            <div class="md-empty">
                                <div class="em-icon">!</div>
                                <div class="md-empty-title">素材加载失败</div>
                                <p>服务暂时不可用，你的素材数据没有丢失。错误编号 <code id="matErrorNo">—</code>，重试无效时可联系支持并附上编号。</p>
                                <button class="md-btn md-btn--secondary md-btn--sm" id="matRetryButton" type="button">重试</button>
                            </div>
                        </div>
                    </div>
                    </div>
                </section>