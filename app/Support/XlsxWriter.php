<?php

namespace App\Support;

use ZipArchive;

/**
 * A small writer for real .xlsx files (several sheets, bold, numbers, right-to-left), so no extra package is needed.
 * A cell is a value, or [value, style] where style is: 'b' bold · 'n' number · 'bn' bold number · 't' title · 'h' heading.
 */
final class XlsxWriter
{
    private const STYLES = ['' => 0, 'b' => 1, 'n' => 2, 'bn' => 3, 't' => 4, 'h' => 5];

    /** @param list<array{name:string,rows:list<list<mixed>>,widths?:list<int>,rtl?:bool}> $sheets */
    public static function build(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);

        $n = count($sheets);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .implode('', array_map(fn ($i) => '<Override PartName="/xl/worksheets/sheet'.($i + 1).'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', range(0, $n - 1))).'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            .implode('', array_map(fn ($i, $s) => '<sheet name="'.self::esc(self::sheetName($s['name'], $i)).'" sheetId="'.($i + 1).'" r:id="rId'.($i + 1).'"/>', array_keys($sheets), $sheets)).'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .implode('', array_map(fn ($i) => '<Relationship Id="rId'.($i + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.($i + 1).'.xml"/>', range(0, $n - 1)))
            .'<Relationship Id="rId'.($n + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00;[Red]-#,##0.00"/></numFmts>'
            .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="16"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F4E5F"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');

        foreach ($sheets as $i => $s) {
            $zip->addFromString('xl/worksheets/sheet'.($i + 1).'.xml', self::sheet($s));
        }

        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private static function sheetName(string $name, int $i): string
    {
        $name = trim(mb_substr(preg_replace('/[\[\]\:\*\?\/\\\\]/u', ' ', $name), 0, 31));

        return $name !== '' ? $name : 'Sheet'.($i + 1);
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private static function sheet(array $s): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"'.(! empty($s['rtl']) ? ' rightToLeft="1"' : '').'/></sheetViews>';
        if (! empty($s['widths'])) {
            $xml .= '<cols>'.implode('', array_map(fn ($i, $w) => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$w.'" customWidth="1"/>', array_keys($s['widths']), $s['widths'])).'</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($s['rows'] as $r => $row) {
            $xml .= '<row r="'.($r + 1).'">';
            foreach ($row as $c => $cell) {
                [$v, $style] = is_array($cell) ? [$cell[0], $cell[1] ?? ''] : [$cell, ''];
                if ($v === null || $v === '') {
                    if ($style === 'h') {
                        $xml .= '<c r="'.self::col($c).($r + 1).'" s="5"/>';
                    }

                    continue;
                }
                $ref = self::col($c).($r + 1);
                $st  = self::STYLES[$style] ?? 0;
                $xml .= is_int($v) || is_float($v)
                    ? '<c r="'.$ref.'" s="'.$st.'"><v>'.(float) $v.'</v></c>'
                    : '<c r="'.$ref.'" s="'.$st.'" t="inlineStr"><is><t xml:space="preserve">'.self::esc((string) $v).'</t></is></c>';
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }
}
