<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * "Excel" on a list: the same rows the screen shows (all of them, not just one page), as a real .xlsx file in the language of the screen.
 * PDF is the browser's print on the same screen (which keeps Arabic right), so a list only needs this for Excel.
 */
final class ListExport
{
    public const LIMIT = 5000;

    public static function wanted(Request $r): bool
    {
        return $r->query('export') === 'xlsx';
    }

    public static function locale(Request $r): string
    {
        return in_array($r->query('lang'), ['en', 'ar'], true) ? $r->query('lang') : app()->getLocale();
    }

    /** Translate a screen word in the language of the export. */
    public static function t(Request $r): \Closure
    {
        $loc = self::locale($r);

        return fn (string $k, array $rep = []) => trans('ui.'.$k, $rep, $loc);
    }

    /**
     * @param list<string> $head   column titles
     * @param list<list<mixed>> $rows a cell is text, or [number, 'n'] for an amount
     * @param list<string> $lines  small lines above the table (company, period, filters)
     */
    public static function send(Request $r, string $file, string $title, array $head, array $rows, array $lines = [], array $widths = []): \Illuminate\Http\Response
    {
        $company = auth()->user()->company;
        $sheet   = [[[$company->nameIn(self::locale($r)), 't']], [[$title, 'b']]];
        foreach ($lines as $l) {
            $sheet[] = [$l];
        }
        $sheet[] = [];
        $sheet[] = array_map(fn ($h) => [$h, 'h'], $head);
        foreach ($rows as $row) {
            $sheet[] = $row;
        }

        $bytes = XlsxWriter::build([['name' => $title, 'rows' => $sheet, 'widths' => $widths ?: array_fill(0, count($head), 18), 'rtl' => self::locale($r) === 'ar']]);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $file).'-'.today()->toDateString().'.xlsx"',
        ]);
    }

    public static function n($v): array
    {
        return [round((float) $v, 2), 'n'];
    }
}
