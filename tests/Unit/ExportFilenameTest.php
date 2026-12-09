<?php

namespace Tests\Unit;

use App\Services\Reports\ExportFilename;
use PHPUnit\Framework\TestCase;

class ExportFilenameTest extends TestCase
{
    public function test_replaces_leading_and_embedded_yao_geo_with_yanji_geo_prefix(): void
    {
        $this->assertSame(
            'yanji-geo-title-optimizer-report-acme.docx',
            ExportFilename::normalize('executions/42/yao-geo-title-optimizer-report-acme.docx'),
        );
        $this->assertSame(
            'yanji-geo-page-blueprint.pdf',
            ExportFilename::normalize('executions/42/yao-geo-page-blueprint.pdf'),
        );
        $this->assertSame(
            'yanji-geo-acme-brand-graph.html',
            ExportFilename::normalize('executions/42/acme-yao-geo-brand-graph.html'),
        );
        $this->assertSame(
            'yanji-geo-lingxu-cn-tracking.docx',
            ExportFilename::normalize('executions/42/lingxu-cn-yao-geo-tracking.docx'),
        );
        $this->assertSame(
            'yanji-geo-intent_miner.md',
            ExportFilename::normalize('executions/42/yao_geo_intent_miner.md'),
        );
        $this->assertSame(
            'yanji-geo-中文品牌-brand-graph.docx',
            ExportFilename::normalize('executions/42/中文品牌-yao-geo-brand-graph.docx'),
        );
    }

    public function test_prefixes_plain_and_legacy_geo_filenames_without_doubling(): void
    {
        $this->assertSame('yanji-geo-report.md', ExportFilename::normalize('executions/9/report.md'));
        $this->assertSame('yanji-geo-panorama.docx', ExportFilename::normalize('executions/9/geo-panorama.docx'));
        $this->assertSame('yanji-geo-brand-graph-acme.md', ExportFilename::normalize('executions/9/yanji-geo-brand-graph-acme.md'));
        $this->assertSame('yanji-geo-title-extra.md', ExportFilename::normalize('executions/9/yanji-geo-title-yao-geo-extra.md'));
        $this->assertSame('yanji-geo-report.md', ExportFilename::normalize('executions/9/yao-geo.md'));
        $this->assertSame('yanji-geo-schema-example.com-7.jsonld.html', ExportFilename::prefixed('schema-example.com-7', 'jsonld.html'));
        $this->assertSame('yanji-geo-analysis-3-8.md', ExportFilename::prefixed('geo-analysis-3-8', 'md'));
    }

    public function test_sanitizes_path_traversal_and_header_control_characters(): void
    {
        $this->assertSame(
            'yanji-geo-evilname.md',
            ExportFilename::normalize("executions/1/../9/evil\"\r\nname.md"),
        );
        $this->assertSame(
            'yanji-geo-skill-execution-12.pdf',
            ExportFilename::normalize('executions/12/""', 'skill-execution-12', 'pdf'),
        );
    }
}
