<?php

namespace App\Services\Content;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use RuntimeException;

class ArticleWordExporter
{
    /**
     * @param  list<array{path: string, caption?: ?string}>  $embeddedImages
     *         仅接受控制器严格校验后的本租户本地私有图片绝对路径，绝不抓取外部 URL。
     */
    public function toDocx(string $title, string $markdown, ?string $summary = null, array $embeddedImages = []): string
    {
        // Only Markdown-generated HTML enters PHPWord; it must never fetch article images
        // or treat user-supplied HTML as file paths, stylesheets, or embedded objects.
        $html = (string) Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
        $dom = new DOMDocument('1.0', 'UTF-8');
        if (! $dom->loadXML('<body>'.$html.'</body>', LIBXML_NONET)) {
            throw new RuntimeException('文章正文无法转换为 Word 文档。');
        }
        foreach (iterator_to_array($dom->getElementsByTagName('img')) as $image) {
            $alt = trim($image->getAttribute('alt'));
            $image->parentNode?->replaceChild(
                $dom->createTextNode($alt !== '' ? '［图片：'.$alt.'］' : '［图片］'),
                $image,
            );
        }

        $document = new PhpWord;
        $document->setDefaultFontName('Microsoft YaHei');
        $document->setDefaultFontSize(11);
        $document->setDefaultParagraphStyle(['spaceAfter' => 120]);
        $document->getDocInfo()->setTitle($title);
        for ($level = 1; $level <= 6; $level++) {
            $document->addTitleStyle($level, ['bold' => true, 'size' => max(12, 22 - $level * 2)]);
        }

        $section = $document->addSection();
        $heading = $dom->getElementsByTagName('h1')->item(0);
        $previousEscaping = Settings::isOutputEscapingEnabled();
        $path = tempnam(sys_get_temp_dir(), 'geo-docx-');
        if ($path === false) {
            throw new RuntimeException('无法创建 Word 导出文件。');
        }
        $tempConvertedImages = [];

        try {
            Settings::setOutputEscapingEnabled(true);
            if ($title !== '' && (! $heading instanceof DOMElement || trim($heading->textContent) !== $title)) {
                $section->addTitle($title, 1);
            }
            $summary = trim((string) $summary);
            if ($summary !== '') {
                $section->addText('摘要', ['bold' => true]);
                $section->addText($summary);
            }
            Html::addHtml($section, $dom->saveXML($dom->documentElement), true, false);
            $this->appendLocalImages($section, $embeddedImages, $tempConvertedImages);
            IOFactory::createWriter($document, 'Word2007')->save($path);
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('无法读取 Word 导出文件。');
            }

            return $bytes;
        } finally {
            Settings::setOutputEscapingEnabled($previousEscaping);
            @unlink($path);
            foreach ($tempConvertedImages as $tmpImg) {
                @unlink($tmpImg);
            }
        }
    }

    /**
     * @param  list<array{path: string, caption?: ?string}>  $embeddedImages
     * @param  list<string>  $tempFiles
     */
    private function appendLocalImages($section, array $embeddedImages, array &$tempFiles): void
    {
        $valid = [];
        foreach ($embeddedImages as $item) {
            $imagePath = (string) ($item['path'] ?? '');
            if ($imagePath === '' || ! is_file($imagePath) || ! is_readable($imagePath)) {
                continue;
            }
            $info = @getimagesize($imagePath);
            if (! is_array($info) || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0) {
                continue;
            }
            $type = (int) ($info[2] ?? 0);
            $embedPath = $imagePath;
            if ($type === IMAGETYPE_WEBP) {
                $converted = $this->convertWebpToTempPng($imagePath);
                if ($converted === null) {
                    continue;
                }
                $embedPath = $converted;
                $tempFiles[] = $converted;
            } elseif (! in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
                continue;
            }

            $valid[] = [
                'path' => $embedPath,
                'width_pt' => min(420, max(120, (int) round(((int) $info[0]) * 0.75))),
                'caption' => trim((string) ($item['caption'] ?? '')),
            ];
        }

        if ($valid === []) {
            return;
        }

        $section->addTitle('文章配图', 2);
        foreach ($valid as $img) {
            $section->addImage($img['path'], ['width' => $img['width_pt']]);
            if ($img['caption'] !== '') {
                $section->addText($img['caption'], ['size' => 9, 'color' => '555555']);
            }
        }
    }

    private function convertWebpToTempPng(string $webpPath): ?string
    {
        if (! function_exists('imagecreatefromwebp') || ! function_exists('imagepng')) {
            return null;
        }
        $resource = @imagecreatefromwebp($webpPath);
        if ($resource === false) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'geo-docx-img-');
        if ($tmp === false) {
            imagedestroy($resource);

            return null;
        }
        $pngPath = $tmp.'.png';
        @unlink($tmp);
        $ok = @imagepng($resource, $pngPath);
        imagedestroy($resource);
        if (! $ok || ! is_file($pngPath)) {
            @unlink($pngPath);

            return null;
        }

        return $pngPath;
    }
}
