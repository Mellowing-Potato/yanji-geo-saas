import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { CSS_FILES, parseCssRules } from '../../scripts/ui-component-audit.mjs';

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

// 4. Client Periodic Report uses pure-white publication layout & safe print pagination.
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

// 5. READMEs: zero em-dashes, local brand SVG, no remote shields.io pixels, progressive disclosure.
for (const doc of ['README.md', 'README.en.md']) {
    check(`${doc} 零长破折号、居中本地品牌 Logo、无远程徽章且折叠历史验收记录`, () => {
        const text = read(doc);
        assert.equal(text.includes('\u2014'), false, `${doc} must not contain U+2014 em-dash`);
        assert.equal(text.includes('shields.io'), false, `${doc} must not embed remote shields.io images`);
        assert.ok(text.includes('public/brand/yanji/v1/yanji-horizontal.svg'), `${doc} must embed local SVG logo`);
        assert.ok((text.match(/<details>/g) || []).length >= 3, `${doc} must fold secondary/historical details`);
    });
}

// 6. AGENTS.md provenance stripped to docs/incidents.md.
check('AGENTS.md 保持精简不变量并将历史提交证据归档至 docs/incidents.md', () => {
    const agents = read('AGENTS.md');
    const incidents = read('docs/incidents.md');
    assert.ok(Buffer.byteLength(agents, 'utf8') < 6000, `AGENTS.md should stay concise (<6KB), got ${Buffer.byteLength(agents, 'utf8')}`);
    assert.ok(agents.includes('docs/incidents.md'));
    assert.ok(incidents.includes('Seen 7×') && incidents.includes('17c33ea'));
});

console.log(`\nReading & delivery craft gates passed: ${checks} checks.`);
