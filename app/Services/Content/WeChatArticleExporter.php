<?php

/**
 * Derived from GEOFlow (Apache-2.0), Copyright 2026 Yao Jingang.
 * Modified by Yanji contributors. Adapted application interfaces, workspace ownership and execution behavior.
 * Upstream: app/Support/Admin/WeChatArticleHtmlExporter.php (v2.3.0).
 * See NOTICE and licenses/ported-files.json for provenance.
 */

namespace App\Services\Content;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;
use Throwable;

/**
 * 微信文章 HTML 导出器（复刻 GEOFlow WeChatArticleHtmlExporter）。
 *
 * 将 Markdown 正文转换为可直接粘贴进微信公众号等富文本编辑器的内联样式 HTML：
 * - markdown → HTML 复用 Laravel 自带的 Str::markdown（与 WordPressRestPublisher 同一渲染器）；
 * - 通过 DOM 解析为各级标签注入微信友好的内联 style，并清理危险/无关属性，避免被编辑器过滤。
 *
 * 与 GEOFlow 的差异：GEOFlow 用专用 ArticleHtmlPresenter::markdownToHtml，本实现及
 * 本仓风险扫描器统一复用 Str::markdown；导出标记由 data-geoflow-export 改为 data-geo-export。
 */
class WeChatArticleExporter
{
    /**
     * Render Markdown into HTML that can be pasted into rich-text editors such as WeChat.
     */
    public function toHtml(string $markdown): string
    {
        $body = trim((string) Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]));
        if ($body === '') {
            return '';
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="utf-8" ?><section data-geo-export="wechat-article">'.$body.'</section>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($dom->childNodes as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $dom->removeChild($node);
                break;
            }
        }

        $root = $dom->getElementsByTagName('section')->item(0);
        if (! $root instanceof DOMElement) {
            return '<section data-geo-export="wechat-article" style="'.$this->baseStyle().'">'.$body.'</section>';
        }

        $this->styleElements($dom);
        $root->setAttribute('style', $this->baseStyle());

        return trim($dom->saveHTML($root) ?: '');
    }

    public function toPlainText(string $html): string
    {
        $html = preg_replace('/<\/(h[1-6]|p|blockquote|li|tr|table|pre)>/iu', "</$1>\n", $html) ?? $html;
        $html = preg_replace('/<br\s*\/?>/iu', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function styleElements(DOMDocument $dom): void
    {
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*');
        if ($nodes === false) {
            return;
        }

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($node->tagName);
            $this->normalizeAttributes($node, $tag);

            $style = match ($tag) {
                'h1' => 'font-size:22px;line-height:1.35;font-weight:600;color:#171A18;letter-spacing:0.01em;margin:0 0 18px;padding-bottom:12px;border-bottom:1px solid #DFE1DF;',
                'h2' => 'font-size:19px;line-height:1.4;font-weight:600;color:#171A18;letter-spacing:0.01em;margin:28px 0 10px;',
                'h3' => 'font-size:17px;line-height:1.45;font-weight:600;color:#2D5F4C;margin:22px 0 8px;',
                'h4' => 'font-size:15px;line-height:1.45;font-weight:600;color:#171A18;margin:18px 0 6px;',
                'p' => 'font-size:16px;line-height:1.72;letter-spacing:0.02em;color:#171A18;margin:0 0 16px;',
                'strong' => 'font-weight:600;color:#171A18;',
                'em' => 'font-style:normal;font-weight:600;color:#214738;',
                'a' => 'color:#2D5F4C;text-decoration:none;border-bottom:1px solid #BDD4CA;',
                'blockquote' => 'margin:18px 0;padding:12px 16px;border-radius:6px;background:#F8F8F7;color:#484E4A;font-size:15px;line-height:1.68;',
                'ul', 'ol' => 'margin:0 0 16px;padding-left:22px;color:#171A18;',
                'li' => 'font-size:16px;line-height:1.72;margin:6px 0;',
                'img' => 'display:block;max-width:100%;height:auto;margin:20px auto;border-radius:8px;',
                'pre' => 'overflow:auto;margin:18px 0;padding:14px 16px;border-radius:8px;background:#F8F8F7;border:1px solid #EAECEB;color:#171A18;font-size:13.5px;line-height:1.6;letter-spacing:0;',
                'code' => $node->parentNode instanceof DOMElement && strtolower($node->parentNode->tagName) === 'pre'
                    ? 'font-family:"SF Mono",Menlo,Consolas,monospace;color:inherit;background:transparent;letter-spacing:0;'
                    : 'font-family:inherit;background:#EFEFED;color:#171A18;border-radius:4px;padding:2px 5px;font-size:15px;',
                'table' => 'width:100%;border-collapse:collapse;margin:18px 0;background:#FFFFFF;font-size:14px;',
                'th' => 'border:none;border-bottom:1px solid #B8BDB9;background:transparent;color:#171A18;padding:8px 10px;font-weight:600;text-align:left;font-size:14px;line-height:1.5;',
                'td' => 'border:none;border-bottom:1px solid #EAECEB;color:#484E4A;padding:8px 10px;text-align:left;font-size:14px;line-height:1.55;vertical-align:top;',
                'hr' => 'border:none;border-top:1px solid #EAECEB;margin:26px 0;',
                'div' => $this->isTableWrapper($node) ? 'overflow-x:auto;margin:18px 0;' : '',
                default => '',
            };

            if ($style !== '') {
                $node->setAttribute('style', $style);
            }
        }
    }

    private function normalizeAttributes(DOMElement $node, string $tag): void
    {
        $allowed = match ($tag) {
            'a' => ['href', 'title', 'target', 'rel'],
            'img' => ['src', 'alt', 'title', 'width', 'height'],
            'td', 'th' => ['colspan', 'rowspan'],
            'section' => ['data-geo-export'],
            default => [],
        };

        for ($i = $node->attributes->length - 1; $i >= 0; $i--) {
            $attribute = $node->attributes->item($i);
            if ($attribute === null) {
                continue;
            }

            $name = strtolower($attribute->name);
            if ($name === 'style' || in_array($name, $allowed, true)) {
                continue;
            }

            $node->removeAttribute($attribute->name);
        }

        if ($tag === 'a') {
            $node->setAttribute('target', '_blank');
            $node->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private function isTableWrapper(DOMElement $node): bool
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'table') {
                return true;
            }
        }

        return false;
    }

    private function baseStyle(): string
    {
        return 'display:block;max-width:677px;margin:0 auto;padding:0;color:#171A18;font-size:16px;line-height:1.72;letter-spacing:0.02em;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Hiragino Sans GB","Noto Sans SC","Microsoft YaHei",sans-serif;';
    }
}
