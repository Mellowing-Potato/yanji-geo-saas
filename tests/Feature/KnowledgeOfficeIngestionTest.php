<?php

namespace Tests\Feature;

use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AI\MockAiProvider;
use App\Services\Contracts\AiProvider;
use App\Services\Knowledge\DocumentIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FixtureIdentity;
use Tests\Support\KnowledgeProjectFixtures;
use Tests\Support\UsesWorkspaceModels;
use Tests\TestCase;
use ZipArchive;

class KnowledgeOfficeIngestionTest extends TestCase
{
    use KnowledgeProjectFixtures, RefreshDatabase, UsesWorkspaceModels;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.tenant_domain' => 'geo.example.test', 'geo.async_ingest' => false]);
        $this->app->bind(AiProvider::class, fn () => new MockAiProvider);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        \App\Support\TenantContext::forget();
        parent::tearDown();
    }

    public function test_ingests_pptx_xlsx_and_csv_uploads_into_ready_knowledge_chunks(): void
    {
        [$tenant, $user, $kb] = $this->createWorkspace('office-ingest');
        $service = $this->app->make(DocumentIngestionService::class);

        // 1. PPTX uploaded even when client/finfo reports generic application/zip
        $pptxPath = $this->createZipFixture('pptx', [
            'ppt/presentation.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <p:sldIdLst><p:sldId id="256" r:id="rId1"/></p:sldIdLst>
</p:presentation>',
            'ppt/_rels/presentation.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide1.xml"/>
</Relationships>',
            'ppt/slides/slide1.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
       xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <p:cSld><p:spTree>
    <p:sp><p:txBody><a:p><a:r><a:t>星河工业云平台 2026 核心指标与私有化部署方案，支持本地知识库与多模型接入，交付周期 15 个工作日。</a:t></a:r></a:p></p:txBody></p:sp>
  </p:spTree></p:cSld>
</p:sld>',
        ]);

        $pptxFile = new UploadedFile($pptxPath, 'client-deck.pptx', 'application/zip', null, true);
        $pptxDoc = $service->ingestFile($kb->id, $pptxFile, '客户提案 PPT', $kb->project_id, $user->id);

        $this->assertSame('ready', $pptxDoc->status);
        $this->assertGreaterThan(0, $pptxDoc->chunk_count);
        $this->assertSame(1, data_get($pptxDoc->metadata, 'extraction.pages'));
        $pptxChunks = KnowledgeChunk::query()->where('document_id', $pptxDoc->id)->pluck('content')->implode("\n");
        $this->assertStringContainsString('星河工业云平台 2026 核心指标', $pptxChunks);

        // 2. XLSX upload
        $xlsxPath = $this->createZipFixture('xlsx', [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
          xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="规格表" sheetId="1" r:id="rId1"/></sheets>
</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1"><c r="A1" t="inlineStr"><is><t>产品线</t></is></c><c r="B1" t="inlineStr"><is><t>标准参考价</t></is></c></row>
    <row r="2"><c r="A2" t="inlineStr"><is><t>星河私有版</t></is></c><c r="B2" t="inlineStr"><is><t>198000元/套，含一年技术支持与培训服务</t></is></c></row>
  </sheetData>
</worksheet>',
        ]);

        $xlsxFile = new UploadedFile($xlsxPath, 'pricing.xlsx', 'application/zip', null, true);
        $xlsxDoc = $service->ingestFile($kb->id, $xlsxFile, '价格与规格表', $kb->project_id, $user->id);

        $this->assertSame('ready', $xlsxDoc->status);
        $this->assertSame(1, data_get($xlsxDoc->metadata, 'extraction.pages'));
        $xlsxChunks = KnowledgeChunk::query()->where('document_id', $xlsxDoc->id)->pluck('content')->implode("\n");
        $this->assertStringContainsString('星河私有版 | 198000元/套', $xlsxChunks);

        // 3. CSV upload (with UTF-8 BOM)
        $csvPath = tempnam(sys_get_temp_dir(), 'csv_test_').'.csv';
        file_put_contents($csvPath, "\xEF\xBB\xBF维度,标准口径\n官方网址,https://xinghe.example.com，仅通过官网发布正式公告与版本更新。\n");
        $this->tempFiles[] = $csvPath;

        $csvFile = new UploadedFile($csvPath, 'facts.csv', 'text/csv', null, true);
        $csvDoc = $service->ingestFile($kb->id, $csvFile, '口径表 CSV', $kb->project_id, $user->id);

        $this->assertSame('ready', $csvDoc->status);
        $csvChunks = KnowledgeChunk::query()->where('document_id', $csvDoc->id)->pluck('content')->implode("\n");
        $this->assertStringContainsString('https://xinghe.example.com', $csvChunks);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: KnowledgeBase}
     */
    private function createWorkspace(string $subdomain): array
    {
        $tenant = Tenant::query()->create([
            'subdomain' => $subdomain,
            'name' => strtoupper($subdomain),
            'plan' => 'basic',
            'status' => 'active',
        ]);
        $this->configureWorkspaceModelSlots($tenant);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'phone' => FixtureIdentity::phone($subdomain),
            'role' => 'admin',
        ]);
        Sanctum::actingAs($user, ['knowledge:read', 'knowledge:write']);
        \App\Support\TenantContext::set($tenant);

        $kb = KnowledgeBase::query()->create([
            'tenant_id' => $tenant->id,
            'project_id' => self::knowledgeProjectId($tenant->id),
            'name' => 'Office Ingest KB',
            'status' => 'active',
        ]);

        return [$tenant, $user, $kb];
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function createZipFixture(string $ext, array $entries): string
    {
        $base = tempnam(sys_get_temp_dir(), 'office_feat_');
        $path = $base.'.'.$ext;
        @unlink($base);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $this->tempFiles[] = $path;

        return $path;
    }
}
