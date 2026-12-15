<?php

namespace App\Services\Publishing;

use App\Models\ManualPublication;
use App\Services\Content\WeChatArticleExporter;
use DomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;

/**
 * Generates platform-specific paste-ready copy payloads for manual publications.
 *
 * Formatting or copying content never saves remotely or marks a publication as published.
 */
final class PublicationCopyFormatter
{
    public const FORMAT_WECHAT_HTML = 'wechat_html';

    public const FORMAT_RICH_HTML = 'rich_html';

    public const FORMAT_MARKDOWN = 'markdown';

    public const FORMAT_PLAIN_TEXT = 'plain_text';

    private const RICH_HTML_PLATFORMS = ['toutiao', 'baijiahao', 'sohu', 'netease'];

    private const MARKDOWN_PLATFORMS = ['csdn', 'juejin', 'tencent_cloud'];

    private const FORBIDDEN_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'svg'];

    public function __construct(private readonly WeChatArticleExporter $wechatExporter) {}

    public static function formatFor(string $platform, string $type = ManualPublication::TYPE_POST): string
    {
        if ($type !== ManualPublication::TYPE_POST) {
            return self::FORMAT_PLAIN_TEXT;
        }
        if ($platform === 'wechat') {
            return self::FORMAT_WECHAT_HTML;
        }
        if (in_array($platform, self::RICH_HTML_PLATFORMS, true)) {
            return self::FORMAT_RICH_HTML;
        }
        if (in_array($platform, self::MARKDOWN_PLATFORMS, true)) {
            return self::FORMAT_MARKDOWN;
        }

        return self::FORMAT_PLAIN_TEXT;
    }

    /** @return array<string, string> */
    public static function platformFormatMap(): array
    {
        $map = [];
        foreach (PublicationPlatform::keys() as $platform) {
            $map[$platform] = self::formatFor($platform);
        }

        return $map;
    }

    public static function formatLabel(string $format): string
    {
        return match ($format) {
            self::FORMAT_WECHAT_HTML => '公众号内联样式 HTML',
            self::FORMAT_RICH_HTML => '通用富文本',
            self::FORMAT_MARKDOWN => '原生 Markdown',
            default => '纯文本',
        };
    }

    public static function copyButtonLabel(string $format): string
    {
        return match ($format) {
            self::FORMAT_WECHAT_HTML => '复制公众号排版正文',
            self::FORMAT_RICH_HTML => '复制富文本正文',
            self::FORMAT_MARKDOWN => '复制 Markdown 正文',
            default => '复制正文',
        };
    }

    public function build(ManualPublication $publication, ?string $titleOverride = null): array
    {
        if ($publication->risk_status === 'blocked') {
            throw new DomainException('该发布单已被风险拦截，禁止复制导出。');
        }

        $sourceTitle = trim((string) data_get($publication->source_snapshot, 'title'));
        $title = trim((string) ($titleOverride ?? $sourceTitle));
        $rawContent = (string) $publication->content;
        if (trim($rawContent) === '') {
            throw new DomainException('发布单正文为空，无法生成复制内容。');
        }

        $format = self::formatFor((string) $publication->platform, (string) $publication->type);
        $bodyMarkdown = $publication->type === ManualPublication::TYPE_POST
            ? $this->separateBareUrlsFromCjkPunctuation($this->stripDuplicateLeadingH1($rawContent, $sourceTitle))
            : trim($rawContent);

        $html = null;
        $markdown = null;
        $plainText = '';
        $imageCount = 0;

        if ($format === self::FORMAT_WECHAT_HTML) {
            $html = $this->wechatExporter->toHtml($bodyMarkdown);
            $dom = $this->loadHtmlDocument($html);
            $imageCount = $dom->getElementsByTagName('img')->length;
            $plainText = $this->plainTextWithLinks($dom);
        } elseif ($format === self::FORMAT_RICH_HTML) {
            $html = $this->toGenericRichHtml($bodyMarkdown);
            $dom = $this->loadHtmlDocument($html);
            $imageCount = $dom->getElementsByTagName('img')->length;
            $plainText = $this->plainTextWithLinks($dom);
        } elseif ($format === self::FORMAT_MARKDOWN) {
            $markdown = trim($bodyMarkdown);
            $rendered = $this->toGenericRichHtml($markdown);
            $imageCount = $rendered !== '' ? $this->loadHtmlDocument($rendered)->getElementsByTagName('img')->length : 0;
            $plainText = $markdown;
        } else {
            if ($publication->type === ManualPublication::TYPE_POST) {
                $rendered = $this->toGenericRichHtml($bodyMarkdown);
                $dom = $this->loadHtmlDocument($rendered);
                $imageCount = $dom->getElementsByTagName('img')->length;
                $plainText = $this->plainTextWithLinks($dom);
            } else {
                $plainText = trim($rawContent);
            }
        }

        if ($plainText === '' && $imageCount === 0) {
            throw new DomainException('发布单正文为空，无法生成复制内容。');
        }

        return [
            'publication_id' => $publication->id,
            'revision' => (int) $publication->revision,
            'platform' => (string) $publication->platform,
            'platform_label' => $publication->platform === 'wechat'
                ? '微信公众号'
                : PublicationPlatform::label((string) $publication->platform, $publication->custom_platform),
            'format' => $format,
            'format_label' => self::formatLabel($format),
            'copy_button_label' => self::copyButtonLabel($format),
            'title' => $title,
            'source_title' => $sourceTitle,
            'html' => $html,
            'markdown' => $markdown,
            'plain_text' => $plainText,
            'image_count' => $imageCount,
            'content_fingerprint' => (string) $publication->content_fingerprint,
            'automatic_remote_save' => false,
        ];
    }

    public function toGenericRichHtml(string $markdown): string
    {
        $body = trim((string) Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]));
        if ($body === '') {
            return '';
        }

        $dom = $this->loadHtmlDocument('<article>'.$body.'</article>');
        $root = $dom->getElementsByTagName('article')->item(0);
        if (! $root instanceof DOMElement) {
            return '<article>'.$body.'</article>';
        }

        $xpath = new DOMXPath($dom);
        foreach (self::FORBIDDEN_TAGS as $forbidden) {
            $badNodes = $xpath->query('//'.$forbidden);
            if ($badNodes === false) {
                continue;
            }
            foreach (iterator_to_array($badNodes) as $badNode) {
                $badNode->parentNode?->removeChild($badNode);
            }
        }

        $nodes = $xpath->query('//*');
        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }
                $this->sanitizeRichAttributes($node, strtolower($node->tagName));
            }
        }

        return trim($dom->saveHTML($root) ?: '');
    }

    private function separateBareUrlsFromCjkPunctuation(string $markdown): string
    {
        if (! str_contains($markdown, 'http://') && ! str_contains($markdown, 'https://')) {
            return $markdown;
        }

        $pattern = '/(?P<fence>(?:^|\R)[ \t]*(?:```|~~~)[^\r\n]*\R[\s\S]*?(?:\R[ \t]*(?:```|~~~)[ \t]*(?=\R|\z)|\z))'
            .'|(?P<code>`[^`\r\n]+`)'
            .'|(?P<mdlink>!?\[[^\]]*\]\([^)\r\n]+\))'
            .'|(?P<autolink><https?:\/\/[^>\s]+>)'
            .'|(?P<url>https?:\/\/[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]+)(?P<punct>[，。；：、！？）》】」』])/u';

        $normalized = preg_replace_callback(
            $pattern,
            static fn (array $m): string => ($m['url'] ?? '') !== ''
                ? $m['url'].' '.$m['punct']
                : $m[0],
            $markdown,
        );

        return is_string($normalized) ? $normalized : $markdown;
    }

    private function stripDuplicateLeadingH1(string $markdown, string $sourceTitle): string
    {
        if ($sourceTitle !== ''
            && preg_match('/\A[ \t]*#[ \t]+([^\r\n]+)(?:\r?\n|$)/u', $markdown, $match)
            && trim($match[1]) === $sourceTitle) {
            return ltrim(substr($markdown, strlen($match[0])), "\r\n");
        }

        return $markdown;
    }

    private function loadHtmlDocument(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="utf-8" ?>'.$html,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($dom->childNodes as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $dom->removeChild($node);
                break;
            }
        }

        return $dom;
    }

    private function sanitizeRichAttributes(DOMElement $node, string $tag): void
    {
        $allowed = match ($tag) {
            'a' => ['href', 'title', 'target', 'rel'],
            'img' => ['src', 'alt', 'title', 'width', 'height'],
            'td', 'th' => ['colspan', 'rowspan'],
            default => [],
        };

        for ($i = $node->attributes->length - 1; $i >= 0; $i--) {
            $attribute = $node->attributes->item($i);
            if ($attribute === null) {
                continue;
            }
            if (! in_array(strtolower($attribute->name), $allowed, true)) {
                $node->removeAttribute($attribute->name);
            }
        }

        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            if ($href === '' || ! preg_match('~^https?://~i', $href)) {
                $node->removeAttribute('href');
                $node->removeAttribute('target');
                $node->removeAttribute('rel');
            } else {
                $node->setAttribute('target', '_blank');
                $node->setAttribute('rel', 'noopener noreferrer');
            }
        }

        if ($tag === 'img') {
            $src = trim($node->getAttribute('src'));
            if ($src === '' || ! preg_match('~^https?://~i', $src)) {
                $node->removeAttribute('src');
            }
        }
    }

    private function plainTextWithLinks(DOMDocument $dom): string
    {
        foreach (iterator_to_array($dom->getElementsByTagName('a')) as $anchor) {
            $href = $anchor->getAttribute('href');
            if (preg_match('~^https?://~i', $href) && trim($anchor->textContent) !== $href) {
                $anchor->appendChild($dom->createTextNode('（'.$href.'）'));
            }
        }
        foreach (iterator_to_array($dom->getElementsByTagName('img')) as $image) {
            if ($image instanceof DOMElement) {
                $alt = trim($image->getAttribute('alt'));
                $image->parentNode?->replaceChild(
                    $dom->createTextNode('【图片'.($alt !== '' ? '：'.$alt : '').'，请在平台补充】'),
                    $image,
                );
            }
        }

        return $this->wechatExporter->toPlainText($dom->saveHTML() ?: '');
    }
}
