<?php

namespace Tests\Unit;

use App\Support\MarkdownExcerptCleaner;
use Tests\TestCase;

class MarkdownExcerptCleanerTest extends TestCase
{
    public function test_cleans_headings_bold_tables_links_and_truncated_markers(): void
    {
        $raw = "### 核心结论\n**青岚协作**在[官网文档](https://example.com/docs)中支持 `私有化部署`。\n| 品牌 | 特点 |\n| --- | --- |\n| 青岚协作 | 权限隔离 |\n--- **截断未闭合";

        $cleaned = MarkdownExcerptCleaner::clean($raw);

        $this->assertStringContainsString('核心结论', $cleaned);
        $this->assertStringContainsString('青岚协作', $cleaned);
        $this->assertStringContainsString('官网文档', $cleaned);
        $this->assertStringContainsString('私有化部署', $cleaned);
        $this->assertStringContainsString('权限隔离', $cleaned);
        $this->assertStringContainsString('截断未闭合', $cleaned);

        $this->assertStringNotContainsString('###', $cleaned);
        $this->assertStringNotContainsString('**', $cleaned);
        $this->assertStringNotContainsString('| --- |', $cleaned);
        $this->assertStringNotContainsString('](https://', $cleaned);
        $this->assertStringNotContainsString('`', $cleaned);
    }

    public function test_preserves_plain_text_and_leaves_html_escaping_to_caller(): void
    {
        $raw = '<script>alert(1)</script> 普通回答摘录';
        $cleaned = MarkdownExcerptCleaner::clean($raw);

        $this->assertSame('<script>alert(1)</script> 普通回答摘录', $cleaned);
        $this->assertSame('', MarkdownExcerptCleaner::clean(null));
        $this->assertSame('', MarkdownExcerptCleaner::clean('   '));
    }
}
