<?php

namespace Tests\Unit;

use App\Support\SpreadsheetReader;
use App\Support\XlsxWriter;
use Tests\TestCase;

/** Reading Excel and CSV files: ours, ones saved by Excel (shared strings), and the CSV flavours people really send. */
class SpreadsheetReaderTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function file(string $content, string $ext): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rd').'.'.$ext;
        file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    public function test_a_workbook_we_wrote_reads_back_with_its_numbers_and_text_and_skips_empty_rows(): void
    {
        $rows  = [[['Name', 'h'], ['Phone', 'h'], ['Amount', 'h']], ['Sara Adel', '0100123', [1250.5, 'n']], [], ['سارة', null, 7]];
        $bytes = XlsxWriter::build([['name' => 'T', 'rows' => $rows]]);

        $r = SpreadsheetReader::read($this->file($bytes, 'xlsx'), 'xlsx');

        $this->assertFalse($r['truncated']);
        $this->assertSame([1 => ['Name', 'Phone', 'Amount'], 2 => ['Sara Adel', '0100123', 1250.5], 4 => ['سارة', null, 7.0]], $r['rows'], 'rows keep their own row numbers; the empty one is left out');
    }

    public function test_a_workbook_saved_by_excel_uses_shared_strings_rich_text_booleans_and_its_own_sheet_list(): void
    {
        $path = $this->file('', 'xlsx');
        @unlink($path);
        $z = new \ZipArchive();
        $z->open($path, \ZipArchive::CREATE);
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Data" sheetId="1" r:id="rId9"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId9" Type="x" Target="worksheets/data.xml"/></Relationships>');
        $z->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Name</t></si><si><r><t>Dr. </t></r><r><t>Layla</t></r></si><si><t>Yes</t></si></sst>');
        $z->addFromString('xl/worksheets/data.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1" t="s"><v>2</v></c></row><row r="3"><c r="A3" t="s"><v>1</v></c><c r="B3"><v>46328</v></c><c r="C3" t="b"><v>1</v></c></row></sheetData></worksheet>');
        $z->close();

        $r = SpreadsheetReader::read($path, 'xlsx');

        $this->assertSame([1 => ['Name', null, 'Yes'], 3 => ['Dr. Layla', 46328.0, true]], $r['rows'], 'a date arrives as its Excel serial number');
    }

    public function test_csv_with_a_byte_order_mark_a_semicolon_and_a_quoted_line_break(): void
    {
        $r = SpreadsheetReader::read($this->file("\xEF\xBB\xBFName;Phone;Amount\r\nسارة;\"010\n0123\";1,250\r\n\r\nOmar;011;5\r\n", 'csv'), 'csv');

        $this->assertSame([1 => ['Name', 'Phone', 'Amount'], 2 => ['سارة', "010\n0123", '1,250'], 4 => ['Omar', '011', '5']], $r['rows']);
    }

    public function test_csv_in_the_arabic_windows_code_page_and_with_tabs(): void
    {
        $arabic = SpreadsheetReader::read($this->file(iconv('UTF-8', 'Windows-1256', "الاسم,الهاتف\nسارة,010\n"), 'csv'), 'csv');
        $this->assertSame([1 => ['الاسم', 'الهاتف'], 2 => ['سارة', '010']], $arabic['rows']);

        $tabs = SpreadsheetReader::read($this->file("Name\tPhone\nOmar\t011\n", 'txt'), 'txt');
        $this->assertSame([1 => ['Name', 'Phone'], 2 => ['Omar', '011']], $tabs['rows']);
    }

    public function test_something_that_is_not_a_workbook_or_is_too_big_is_refused(): void
    {
        foreach ([['not a zip at all', 'xlsx', 'not_a_workbook'], [str_repeat('a', SpreadsheetReader::MAX_BYTES + 1), 'csv', 'too_big']] as [$content, $ext, $why]) {
            try {
                SpreadsheetReader::read($this->file($content, $ext), $ext);
                $this->fail("{$why} was not refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($why, $e->getMessage());
            }
        }
    }

    public function test_a_zip_that_is_not_a_workbook_is_refused_too(): void
    {
        $path = $this->file('', 'xlsx');
        @unlink($path);
        $z = new \ZipArchive();
        $z->open($path, \ZipArchive::CREATE);
        $z->addFromString('readme.txt', 'hello');
        $z->close();

        $this->expectException(\InvalidArgumentException::class);
        SpreadsheetReader::read($path, 'xlsx');
    }

    public function test_a_file_with_more_than_the_limit_of_rows_says_so(): void
    {
        $rows = [[['Name', 'h']]];
        for ($i = 0; $i < SpreadsheetReader::MAX_ROWS + 5; $i++) {
            $rows[] = ["Person {$i}"];
        }

        $r = SpreadsheetReader::read($this->file(XlsxWriter::build([['name' => 'T', 'rows' => $rows]]), 'xlsx'), 'xlsx');

        $this->assertTrue($r['truncated']);
        $this->assertCount(SpreadsheetReader::MAX_ROWS + 1, $r['rows']);
    }
}
