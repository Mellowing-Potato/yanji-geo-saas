<?php

namespace Tests\Unit;

use App\Exceptions\IngestionFailure;
use App\Services\Knowledge\OfficeDocumentExtractor;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class OfficeDocumentExtractorTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    public function test_extracts_pptx_slides_in_presentation_order_including_tables_and_speaker_notes(): void
    {
        $path = $this->createZipFile('pptx', [
            'ppt/presentation.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
                xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <p:sldIdLst>
    <p:sldId id="256" r:id="rId2"/>
    <p:sldId id="257" r:id="rId1"/>
  </p:sldIdLst>
</p:presentation>',
            'ppt/_rels/presentation.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide2.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide1.xml"/>
</Relationships>',
            'ppt/slides/slide1.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
       xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <p:cSld><p:spTree>
    <p:sp><p:txBody><a:p><a:r><a:t>北辰储能 2026 产品白皮书</a:t></a:r></a:p></p:txBody></p:sp>
    <p:graphicFrame><a:graphic><a:graphicData><a:tbl>
      <a:tr><a:tc><a:txBody><a:p><a:r><a:t>型号</a:t></a:r></a:p></a:txBody></a:tc><a:tc><a:txBody><a:p><a:r><a:t>容量</a:t></a:r></a:p></a:txBody></a:tc></a:tr>
      <a:tr><a:tc><a:txBody><a:p><a:r><a:t>BC-200</a:t></a:r></a:p></a:txBody></a:tc><a:tc><a:txBody><a:p><a:r><a:t>215 kWh</a:t></a:r></a:p></a:txBody></a:tc></a:tr>
    </a:tbl></a:graphicData></a:graphic></p:graphicFrame>
  </p:spTree></p:cSld>
</p:sld>',
            'ppt/slides/_rels/slide1.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide" Target="../notesSlides/notesSlide1.xml"/>
</Relationships>',
            'ppt/notesSlides/notesSlide1.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:notes xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
         xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <p:cSld><p:spTree>
    <p:sp><p:nvSpPr><p:nvPr><p:ph type="body"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>标准质保 10 年，已通过 IEC 62619 认证</a:t></a:r></a:p></p:txBody></p:sp>
    <p:sp><p:nvSpPr><p:nvPr><p:ph type="sldNum"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>1</a:t></a:r></a:p></p:txBody></p:sp>
  </p:spTree></p:cSld>
</p:notes>',
            'ppt/slides/slide2.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"
       xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <p:cSld><p:spTree>
    <p:sp><p:txBody><a:p><a:r><a:t>第二页：交付周期 30 天</a:t></a:r></a:p></p:txBody></p:sp>
  </p:spTree></p:cSld>
</p:sld>',
        ]);

        $extractor = new OfficeDocumentExtractor;
        $result = $extractor->extractPptx($path);

        $this->assertSame(2, $result['pages']);
        $this->assertArrayHasKey(1, $result['page_starts']);
        $this->assertArrayHasKey(2, $result['page_starts']);
        $this->assertLessThan($result['page_starts'][2], $result['page_starts'][1]);
        $this->assertStringContainsString('## 第 1 页', $result['text']);
        $this->assertStringContainsString('北辰储能 2026 产品白皮书', $result['text']);
        $this->assertStringContainsString('型号 | 容量', $result['text']);
        $this->assertStringContainsString('BC-200 | 215 kWh', $result['text']);
        $this->assertStringContainsString('【演讲备注】', $result['text']);
        $this->assertStringContainsString('标准质保 10 年，已通过 IEC 62619 认证', $result['text']);
        $this->assertStringContainsString('## 第 2 页', $result['text']);
        $this->assertStringContainsString('第二页：交付周期 30 天', $result['text']);
    }

    public function test_image_only_pptx_fails_with_clear_chinese_guidance(): void
    {
        $path = $this->createZipFile('pptx', [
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
<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">
  <p:cSld><p:spTree><p:pic/></p:spTree></p:cSld>
</p:sld>',
        ]);

        $this->expectException(IngestionFailure::class);
        $this->expectExceptionMessage('纯图片页面');
        (new OfficeDocumentExtractor)->extractPptx($path);
    }

    public function test_extracts_xlsx_shared_strings_rich_text_sparse_columns_and_multiple_sheets(): void
    {
        $path = $this->createZipFile('xlsx', [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
          xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="问题清单" sheetId="1" r:id="rId1"/>
    <sheet name="参数对比" sheetId="2" r:id="rId2"/>
  </sheets>
</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
</Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="3" uniqueCount="3">
  <si><t>问题</t></si>
  <si><r><t>含品牌</t></r><r><t>词</t></r></si>
  <si><t>工商业储能怎么选？</t></si>
</sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="s"><v>0</v></c>
      <c r="B1" t="s"><v>1</v></c>
      <c r="C1" t="inlineStr"><is><t>意图分层</t></is></c>
    </row>
    <row r="2">
      <c r="A2" t="s"><v>2</v></c>
      <c r="C2" t="inlineStr"><is><t>research</t></is></c>
    </row>
  </sheetData>
</worksheet>',
            'xl/worksheets/sheet2.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    <row r="1">
      <c r="A1" t="inlineStr"><is><t>报价</t></is></c>
      <c r="B1"><v>198000</v></c>
      <c r="C1" t="b"><v>1</v></c>
    </row>
  </sheetData>
</worksheet>',
        ]);

        $extractor = new OfficeDocumentExtractor;
        $sheets = $extractor->extractXlsxRows($path);
        $this->assertCount(2, $sheets);
        $this->assertSame('问题清单', $sheets[0]['name']);
        $this->assertSame(['问题', '含品牌词', '意图分层'], $sheets[0]['rows'][0]);
        // Sparse B2 cell stays empty without shifting C2 into column B!
        $this->assertSame(['工商业储能怎么选？', '', 'research'], $sheets[0]['rows'][1]);
        $this->assertSame(['报价', '198000', 'TRUE'], $sheets[1]['rows'][0]);

        $textResult = $extractor->extractXlsxText($path);
        $this->assertSame(2, $textResult['pages']);
        $this->assertStringContainsString('## 工作表：问题清单', $textResult['text']);
        $this->assertStringContainsString('## 工作表：参数对比', $textResult['text']);
        $this->assertStringContainsString('报价 | 198000 | TRUE', $textResult['text']);
    }

    public function test_parses_utf8_bom_and_gbk_csv_cleanly(): void
    {
        $extractor = new OfficeDocumentExtractor;

        $utf8Bom = "\xEF\xBB\xBF问题,含品牌词,意图分层\n\"工商业储能,怎么选？\",否,research\n";
        $rows = $extractor->parseCsvRows($utf8Bom);
        $this->assertSame([
            ['问题', '含品牌词', '意图分层'],
            ['工商业储能,怎么选？', '否', 'research'],
        ], $rows);

        $gbk = mb_convert_encoding("型号,价格\n标准版,999元\n", 'GB18030', 'UTF-8');
        $gbkRows = $extractor->parseCsvRows($gbk);
        $this->assertSame([
            ['型号', '价格'],
            ['标准版', '999元'],
        ], $gbkRows);
    }

    public function test_rejects_xxe_doctype_in_ooxml_entries(): void
    {
        $path = $this->createZipFile('pptx', [
            'ppt/presentation.xml' => '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE foo [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>
<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:sldIdLst/></p:presentation>',
        ]);

        $this->expectException(IngestionFailure::class);
        $this->expectExceptionMessage('不安全的 XML 实体声明');
        (new OfficeDocumentExtractor)->extractPptx($path);
    }

    public function test_rejects_fake_zip_disguised_as_pptx(): void
    {
        $path = $this->createZipFile('pptx', [
            'README.txt' => 'not a presentation',
        ]);

        $this->expectException(IngestionFailure::class);
        $this->expectExceptionMessage('缺少 presentation.xml');
        (new OfficeDocumentExtractor)->extractPptx($path);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function createZipFile(string $ext, array $entries): string
    {
        $base = tempnam(sys_get_temp_dir(), 'office_test_');
        $path = $base.'.'.$ext;
        @unlink($base);

        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->assertTrue($opened === true, 'Failed to create fixture ZIP');
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $this->tempFiles[] = $path;

        return $path;
    }
}
