import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { CSS_FILES, desktopTokenInventory, parseCssRules } from '../../scripts/ui-component-audit.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(resolve(root, rel), 'utf8');

let checks = 0;
const check = (label, fn) => {
    fn();
    checks++;
    console.log(`  ✓ ${label}`);
};

// 1. Reading typography hierarchy & CJK upright emphasis (fixes h2/h3/h4 collapse & invisible <em>).
const typographyCss = read('public/geo-typography.css');
const tokensCss = read('public/geo-tokens.css');
const reportReaderCss = read('public/geo-report-reader.css');
const readingCss = read('public/geo-reading.css');

check('geo-tokens.css 声明阅读二级标题令牌 --md-type-article-h2（20px/1.4）', () => {
    assert.match(tokensCss, /--md-type-article-h2:\s*600 20px\/1\.4 var\(--md-font-sans\);/);
});

check('geo-typography.css 保持阅读面 h2 / h3 / h4 三档独立字阶，不再折叠到同一档', () => {
    assert.doesNotMatch(typographyCss, /#resultPageBody :is\(h2,\s*h3,\s*h4\)/);
    assert.match(typographyCss, /\.geo-app #resultPageBody h2,\s*\.geo-app\.geo-reading \.article h2\s*\{[^}]*var\(--md-type-article-h2\)/s);
    assert.match(typographyCss, /\.geo-app #resultPageBody h3,\s*\.geo-app\.geo-reading \.article h3\s*\{[^}]*var\(--md-type-section\)/s);
    assert.match(typographyCss, /\.geo-app #resultPageBody :is\(h4,\s*h5,\s*h6,\s*\.reader-subheading\)/);
});

check('geo-typography.css 为中文阅读区 em 提供正体半粗强调，避免 font-synthesis:none 下隐身', () => {
    assert.match(typographyCss, /:is\(#resultPageBody,\s*\.article,\s*\.answer--markdown,\s*\.cl2-markdown\) em\s*\{[^}]*font-style:\s*normal;[^}]*font-weight:\s*var\(--md-weight-semibold\)/s);
    assert.match(typographyCss, /em:lang\(en\)\s*\{[^}]*font-style:\s*italic/s);
});

check('阅读面启用中文微字距与标点悬挂，且报告正文不再叠加 text-indent: 2em', () => {
    assert.match(typographyCss, /letter-spacing:\s*0\.02em;\s*hanging-punctuation:\s*allow-end;/);
    assert.doesNotMatch(reportReaderCss, /text-indent:\s*2em/);
    assert.match(reportReaderCss, /:is\(h2,\s*h3,\s*h4,\s*h5,\s*h6\)\s*\+\s*:not\(h2,\s*h3,\s*h4,\s*h5,\s*h6\)\s*\{\s*margin-top:\s*0;/);
    assert.match(readingCss, /:is\(h1,\s*h2,\s*h3,\s*h4,\s*h5,\s*h6\)\s*\+\s*:not\(h1,\s*h2,\s*h3,\s*h4,\s*h5,\s*h6\)\s*\{\s*margin-top:\s*0;/);
});

// 2. Motion hygiene & audit coverage across all geo-*.css.
check('全站 geo-*.css 禁用 transition: all、ease-in-out 与弹性过冲 cubic-bezier', () => {
    const cssFiles = readdirSync(resolve(root, 'public'))
        .filter((f) => /^geo-.*\.css$/.test(f) && f !== 'geo-fonts.css');
    const violations = [];
    for (const file of cssFiles) {
        for (const rule of parseCssRules(read(`public/${file}`))) {
            for (const decl of rule.declarations) {
                if (decl.property === 'transition' && /\ball\b/.test(decl.value)) {
                    violations.push(`${file}:${decl.line} transition: all`);
                }
                if (['transition', 'animation', 'transition-timing-function', 'animation-timing-function'].includes(decl.property)
                    && /\bease-in-out\b/.test(decl.value)) {
                    violations.push(`${file}:${decl.line} ease-in-out`);
                }
                const bezier = decl.value.match(/cubic-bezier\(\s*[^,]+,\s*([^,]+),\s*[^,]+,\s*([^)]+)\)/);
                if (bezier && (Number.parseFloat(bezier[1]) > 1 || Number.parseFloat(bezier[2]) > 1)) {
                    violations.push(`${file}:${decl.line} overshoot cubic-bezier(${decl.value})`);
                }
            }
        }
    }
    assert.deepEqual(violations, [], `Motion violations:\n${violations.join('\n')}`);
});

check('geo-login.css 与 geo-reading.css 已纳入 ui-component-audit.mjs 静态守门范围', () => {
    assert.ok(CSS_FILES.includes('geo-login.css'));
    assert.ok(CSS_FILES.includes('geo-reading.css'));
});

check('独立运营台 geo-platform-ops.css 遵守阴影/圆角/别名/细线与共享令牌定义卫生门禁', () => {
    const opsCss = read('public/geo-platform-ops.css');
    const inventory = desktopTokenInventory(opsCss, 'geo-platform-ops.css');
    assert.deepEqual(inventory.shadowDisallowed, [], 'geo-platform-ops.css must not use disallowed box-shadow');
    assert.deepEqual(inventory.radiusLiteral, [], 'geo-platform-ops.css must not use literal px border-radius');
    assert.deepEqual(inventory.aliasDefs, [], 'geo-platform-ops.css must not define non-md aliases');

    const sharedTokens = new Set(
        parseCssRules(tokensCss)
            .filter((rule) => rule.selectors.includes(':root'))
            .flatMap((rule) => rule.declarations.filter((d) => d.property.startsWith('--md-')).map((d) => d.property)),
    );
    const badHairlines = [];
    const danglingVars = [];
    for (const rule of parseCssRules(opsCss)) {
        for (const decl of rule.declarations) {
            if (decl.property === 'border-left' && /^[3-9]px\b/.test(decl.value.trim())) {
                badHairlines.push(`geo-platform-ops.css:${decl.line} ${rule.selector}`);
            }
            for (const m of decl.value.matchAll(/var\(\s*(--[A-Za-z_][\w-]*)\s*(?=[,)])/g)) {
                if (!sharedTokens.has(m[1])) {
                    danglingVars.push(`geo-platform-ops.css:${decl.line} ${m[1]}`);
                }
            }
        }
    }
    assert.deepEqual(badHairlines, [], `Disallowed thick border-left:\n${badHairlines.join('\n')}`);
    assert.deepEqual(danglingVars, [], `Undefined CSS variables in geo-platform-ops.css:\n${danglingVars.join('\n')}`);
});

check('阅读区与工作台内容摘录不再使用 border-left: 3px 粗装饰竖条', () => {
    for (const file of [
        'public/geo-entry.css',
        'public/geo-project-home.css',
        'public/geo-visibility.css',
        'public/geo-workspace-ui.css',
        'public/geo-reading.css',
        'public/geo-report-reader.css',
    ]) {
        const rules = parseCssRules(read(file));
        const bad = [];
        for (const rule of rules) {
            for (const decl of rule.declarations) {
                if (decl.property === 'border-left' && /^[3-9]px\b/.test(decl.value.trim())) {
                    bad.push(`${file}:${decl.line} ${rule.selector}`);
                }
            }
        }
        assert.deepEqual(bad, [], `Disallowed thick border-left:\n${bad.join('\n')}`);
    }
});

// 3. WeChat exporter uses Yanji Stone-White & Deep-Pine instead of legacy Tailwind blue/slate.
const wechatPhp = read('app/Services/Content/WeChatArticleExporter.php');
check('WeChatArticleExporter 清除旧 Tailwind 亮蓝与冷灰，对齐素白深松与正体中文 em', () => {
    for (const legacyHex of ['#2563eb', '#93c5fd', '#111827', '#374151', '#475569', '#f8fafc', '#f3f4f6', '#e5e7eb']) {
        assert.equal(wechatPhp.toLowerCase().includes(legacyHex), false, `legacy color ${legacyHex} must be removed`);
    }
    assert.ok(wechatPhp.includes('#2D5F4C'), 'must use Deep Pine accent #2D5F4C');
    assert.ok(wechatPhp.includes('#171A18'), 'must use neutral ink #171A18');
    assert.ok(wechatPhp.includes('max-width:677px'), 'must preserve WeChat 677px container width');
    assert.ok(wechatPhp.includes('data-geo-export="wechat-article"'), 'must preserve WeChat export marker');
    assert.doesNotMatch(wechatPhp, /'em'\s*=>\s*'[^']*font-style:\s*italic/);
    assert.match(wechatPhp, /'em'\s*=>\s*'[^']*font-style:normal;font-weight:600/);
});

// 4. Client Periodic Report & Client Diagnosis Report use pure-white publication layout & safe print pagination.
const periodicPhp = read('app/Services/Reports/ClientPeriodicReportExporter.php');
check('ClientPeriodicReportExporter 采用纯白纸出版物风格、三线表与安全打印断页', () => {
    assert.match(periodicPhp, /body\s*\{[^}]*background:\s*#FFFFFF;/s);
    assert.match(periodicPhp, /th:first-child,\s*td:first-child\s*\{\s*padding-left:\s*0;\s*\}/);
    assert.match(periodicPhp, /thead\s*\{\s*display:\s*table-header-group;\s*\}/);
    assert.match(periodicPhp, /blockquote::before\s*\{[^}]*width:\s*3px;[^}]*border-radius:\s*999px;/s);
    assert.doesNotMatch(periodicPhp, /border-left:\s*3px\s+solid/);
    assert.doesNotMatch(periodicPhp, /\.hero,\s*\.card\s*\{\s*break-inside:\s*avoid;/);
    assert.match(periodicPhp, /@media print\s*\{[\s\S]*break-after:\s*avoid;/);
});

const diagnosisPhp = read('app/Services/Reports/ClientDiagnosisReportRenderer.php');
check('ClientDiagnosisReportRenderer 采用纯白纸出版物风格、圆头引文竖柱与安全打印断页', () => {
    assert.match(diagnosisPhp, /body\s*\{[^}]*background:\s*#FFFFFF;[^}]*hanging-punctuation:\s*allow-end;/s);
    assert.match(diagnosisPhp, /em\s*\{\s*font-style:\s*normal;\s*font-weight:\s*600;/);
    assert.match(diagnosisPhp, /\.qa-a::before\s*\{[^}]*width:\s*3px;[^}]*border-radius:\s*999px;/s);
    assert.doesNotMatch(diagnosisPhp, /border-left:\s*3px\s+solid/);
    assert.match(diagnosisPhp, /@media print\s*\{[\s\S]*break-after:\s*avoid;/);
});

const topbarBlade = read('resources/views/partials/workspace-topbar.blade.php');
check('workspace-topbar.blade.php 顶栏图标统一 SVG 且 #userLabel 不含破折号占位符', () => {
    assert.match(topbarBlade, /<span id="userLabel"><\/span>/);
    assert.doesNotMatch(topbarBlade, /<span id="userLabel">[^<]*\u2014/);
    assert.equal(topbarBlade.includes('＋'), false, 'topbar must use inline SVG instead of full-width plus');
    assert.equal(topbarBlade.includes('⌄'), false, 'topbar must use inline SVG instead of Unicode chevron');
});

// 5. P2: Skill-overlay renderers unified on Yanji Stone-White & Deep-Pine.
// (README.md / AGENTS.md / docs/incidents.md are excluded by .dockerignore and
// verified on the host repository in scripts/checks/test_docs_craft.py.)
check('skill-overlays/report_theme.py 定义言及石白深松色板且 10 份渲染脚本全部接入并清除旧色值', () => {
    const themePy = read('skill-overlays/report_theme.py');
    assert.ok(themePy.includes('BRAND = "#2D5F4C"'));
    assert.ok(themePy.includes('CANVAS = "#F8F8F7"'));
    assert.ok(themePy.includes('PAPER = "#FFFFFF"'));
    const skillDirs = readdirSync(resolve(root, 'skill-overlays'), { withFileTypes: true })
        .filter((entry) => entry.isDirectory() && entry.name.startsWith('yao-geo-'))
        .map((entry) => entry.name)
        .sort();
    assert.equal(skillDirs.length, 10, `expected 10 skill overlays, got ${skillDirs.length}`);
    for (const dir of skillDirs) {
        const scriptsDir = resolve(root, 'skill-overlays', dir, 'scripts');
        const renderers = readdirSync(scriptsDir).filter((f) => /^render_.*\.py$/.test(f));
        assert.equal(renderers.length, 1, `${dir} must have 1 renderer`);
        const src = read(`skill-overlays/${dir}/scripts/${renderers[0]}`);
        assert.ok(src.includes('import report_theme as theme'), `${dir} must import report_theme`);
        assert.doesNotMatch(src, /#(?:1B365D|f5f4ed|faf9f5|3F7A61|F7F4ED|223E36)\b/i, `${dir} must not contain legacy hex`);
        assert.doesNotMatch(src, /scroll-behavior\s*:\s*smooth/i, `${dir} must not use scroll-behavior: smooth`);
    }
});

// 8. P2: Portable CLI help grouping & TTY/pipe/NO_COLOR contract.
check('portable/yanji.php help 保留概要契约并分组呈现，非 TTY status 严格返回纯 JSON，--pretty 返回无 ANSI 几何视图', () => {
    const cli = resolve(root, 'portable/yanji.php');
    const helpOut = execFileSync('php', [cli, 'help'], { encoding: 'utf8' });
    assert.ok(helpOut.includes('yanji start | stop'), 'help must preserve yanji start | stop synopsis');
    assert.ok(helpOut.includes('常用运行') && helpOut.includes('状态与诊断') && helpOut.includes('备份与维护'));
    assert.ok(helpOut.includes('--no-browser skips opening a desktop browser; authentication stays enabled.'));
    assert.equal(/\x1b\[/.test(helpOut), false, 'non-TTY help must not emit ANSI escapes');

    const tmpInstance = mkdtempSync(join(tmpdir(), 'yanji-cli-craft-'));
    try {
        const statusJson = execFileSync('php', [cli, 'status', '--instance', tmpInstance], { encoding: 'utf8' });
        const parsed = JSON.parse(statusJson);
        assert.equal(parsed.ready, false);
        assert.equal(parsed.state, 'stopped');

        const statusPretty = execFileSync('php', [cli, 'status', '--instance', tmpInstance, '--pretty'], {
            encoding: 'utf8',
            env: { ...process.env, NO_COLOR: '1' },
        });
        assert.ok(statusPretty.includes('言及本机服务状态') && statusPretty.includes('○ 状态'));
        assert.ok(statusPretty.includes('↳ '));
        assert.equal(/\x1b\[/.test(statusPretty), false, '--pretty in pipe/NO_COLOR must not emit ANSI escapes');
    } finally {
        rmSync(tmpInstance, { recursive: true, force: true });
    }
});

console.log(`\nReading & delivery craft gates passed: ${checks} checks.`);
