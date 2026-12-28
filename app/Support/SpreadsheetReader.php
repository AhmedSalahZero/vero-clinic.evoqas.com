<?php

namespace App\Support;

/**
 * Reads the first sheet of an Excel file (.xlsx — ours or one saved by Excel) or a CSV file into rows of plain values. Nothing is evaluated and nothing is executed:
 * a formula's last result is read as the text or number it shows; macros, pictures and other sheets are ignored.
 *
 *  · Rows are keyed by their row number in the file (so an error can say "row 14"); a row with nothing in it is left out.
 *  · A cell is text (string), a number (float; an Excel date arrives as its serial number), true/false, or null.
 *  · CSV: UTF-8 (with or without the byte-order mark) or the Arabic Windows code page; the separator may be a comma, a semicolon or a tab.
 *  · At most MAX_ROWS rows are read; more than that sets "truncated" and the caller refuses the file.
 */
final class SpreadsheetReader
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** @return array{rows: array<int, array<int, string|float|bool|null>>, truncated: bool} */
    public static function read(string $path, string $extension): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('too_big');
        }

        return in_array(strtolower($extension), ['xlsx', 'xlsm'], true) ? self::xlsx($path) : self::csv($path);
    }

    // ── Excel ───────────────────────────────────────────────────────────

    private static function xlsx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('not_a_workbook');
        }

        try {
            $sheet = self::firstSheetName($zip);
            $stat  = $zip->statName($sheet);
            if ($stat === false || $stat['size'] > 60 * 1024 * 1024) {
                throw new \InvalidArgumentException('not_a_workbook');                   // missing, or unreasonably big once unpacked
            }

            $strings = self::sharedStrings($zip);
            $xml     = $zip->getFromName($sheet);
        } finally {
            $zip->close();
        }

        $reader = new \XMLReader();
        if (! $reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new \InvalidArgumentException('not_a_workbook');
        }

        $rows = [];
        $truncated = false;

        while ($reader->read()) {
            if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }

            $n = (int) $reader->getAttribute('r') ?: (count($rows) ? array_key_last($rows) + 1 : 1);
            $row = self::xlsxRow($reader->readOuterXml(), $strings);

            if (array_filter($row, fn ($v) => $v !== null && $v !== '') !== []) {
                if (count($rows) >= self::MAX_ROWS + 1) {
                    $truncated = true;

                    break;
                }
                $rows[$n] = $row;
            }
        }
        $reader->close();

        return ['rows' => $rows, 'truncated' => $truncated];
    }

    private static function xlsxRow(string $xml, array $strings): array
    {
        $row = new \SimpleXMLElement($xml, LIBXML_NONET);
        $out = [];
        $col = 0;

        foreach ($row->c as $c) {
            $ref = (string) $c['r'];
            $col = $ref !== '' ? self::columnIndex($ref) : $col;
            $type = (string) $c['t'];

            $out[$col] = match ($type) {
                's'         => $strings[(int) $c->v] ?? null,
                'inlineStr' => self::stringOf($c->is),
                'str'       => (string) $c->v === '' ? null : (string) $c->v,
                'b'         => ((string) $c->v) === '1',
                'e'         => null,
                default     => ((string) $c->v) === '' ? null : (float) $c->v,
            };
            $col++;
        }

        if ($out) {
            $max = max(array_keys($out));
            for ($i = 0; $i <= $max; $i++) {
                $out[$i] ??= null;
            }
            ksort($out);
        }

        return array_values($out);
    }

    /** "AB12" → 27 (zero based) */
    private static function columnIndex(string $ref): int
    {
        preg_match('/^[A-Za-z]+/', $ref, $m);
        $n = 0;
        foreach (str_split(strtoupper($m[0] ?? 'A')) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function stringOf($si): ?string
    {
        if ($si === null) {
            return null;
        }
        $text = '';
        if (isset($si->t)) {
            $text .= (string) $si->t;
        }
        foreach ($si->r ?? [] as $run) {                                                 // rich text: the pieces together
            $text .= (string) $run->t;
        }

        return $text === '' ? null : $text;
    }

    /** @return array<int, ?string> */
    private static function sharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $out = [];
        $doc = new \SimpleXMLElement($xml, LIBXML_NONET);
        foreach ($doc->si as $si) {
            $out[] = self::stringOf($si);
        }

        return $out;
    }

    /** The first sheet in the book, by the workbook's own list (not by its name). */
    private static function firstSheetName(\ZipArchive $zip): string
    {
        $book = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($book === false) {
            throw new \InvalidArgumentException('not_a_workbook');
        }

        if ($rels !== false) {
            $b = new \SimpleXMLElement($book, LIBXML_NONET);
            $first = $b->sheets->sheet[0] ?? null;
            $id = $first ? (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';

            foreach ((new \SimpleXMLElement($rels, LIBXML_NONET))->Relationship as $r) {
                if ((string) $r['Id'] === $id && $id !== '') {
                    $target = (string) $r['Target'];

                    return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    // ── CSV ─────────────────────────────────────────────────────────────

    private static function csv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = (function_exists('iconv') ? @iconv('Windows-1256', 'UTF-8//IGNORE', $raw) : false) ?: mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');   // what Excel in Arabic calls "CSV"
        }

        $first = strtok($raw, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $h = fopen('php://temp', 'r+');
        fwrite($h, $raw);
        rewind($h);

        $rows = [];
        $truncated = false;
        $n = 0;

        while (($cells = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            $n++;
            $cells = array_map(fn ($v) => $v === null || trim($v) === '' ? null : trim($v), $cells);

            if (array_filter($cells, fn ($v) => $v !== null) === []) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS + 1) {
                $truncated = true;

                break;
            }
            $rows[$n] = $cells;
        }
        fclose($h);

        return ['rows' => $rows, 'truncated' => $truncated];
    }
}
