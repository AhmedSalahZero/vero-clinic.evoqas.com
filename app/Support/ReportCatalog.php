<?php

namespace App\Support;

use App\Models\User;
use App\Services\AnalysisService;

/**
 * The Reports centre: every report of the clinic in one place, in groups. A report is listed only when this person may open it — the same rule as the side menu
 * (their screens, their role, the modules the clinic has switched on) — so the centre never offers a door that is shut.
 *
 * An item is either a screen that already exists (found by its menu id) or one of the analysis reports (found by its tab).
 */
final class ReportCatalog
{
    /** group → [item key, icon, where it comes from: a menu id, or "analysis"] */
    private const GROUPS = [
        'financial' => ['blue', [
            ['is', 'trend', 'menu'], ['bs', 'pie', 'menu'], ['cf', 'refresh', 'menu'], ['trial', 'scale', 'menu'], ['ledger', 'folder', 'menu'], ['journal', 'book', 'menu'], ['coa', 'layers', 'menu'],
            ['aging', 'clock', 'menu'], ['tax', 'percent', 'menu'], ['periods', 'lock', 'menu'], ['expenses', 'receipt', 'menu'], ['payables', 'truck', 'menu'], ['assets', 'building', 'menu'],
        ]],
        'clinical' => ['teal', [
            ['revenue', 'trend', 'analysis'], ['visits', 'users', 'analysis'], ['patients', 'heart', 'analysis'], ['doctors', 'steth', 'analysis'], ['cash', 'cash', 'analysis'], ['cashier', 'wallet', 'menu'],
        ]],
        'insurance' => ['violet', [['insurance', 'shield', 'analysis'], ['claims', 'shield', 'menu'], ['contracts', 'book', 'menu']]],
        'lab' => ['amber', [['lab', 'flask', 'analysis'], ['labscreen', 'flask', 'menu:lab'], ['radiology', 'scan', 'menu']]],
        'people' => ['green', [['people', 'briefcase', 'analysis'], ['commissions', 'briefcase', 'menu:doctors'], ['payroll', 'wallet', 'menu'], ['attendance', 'clock', 'menu'], ['hr', 'users', 'menu']]],
    ];

    /** @return array<int, array{key: string, color: string, items: array<int, array{key: string, icon: string, href: string}>}> */
    public static function for(User $user): array
    {
        $menu = collect(Navigation::for($user))->flatMap(fn ($g) => $g['items'])->pluck('href', 'id');
        $tabs = AnalysisService::tabsFor($user);
        $out  = [];

        foreach (self::GROUPS as $group => [$color, $items]) {
            $list = [];

            foreach ($items as [$key, $icon, $from]) {
                if ($from === 'analysis') {
                    in_array($key, $tabs, true) && $list[] = ['key' => $key === 'lab' ? 'an_lab' : $key, 'icon' => $icon, 'href' => '/reports/'.$key];

                    continue;
                }

                $id = str_starts_with($from, 'menu:') ? substr($from, 5) : $key;
                isset($menu[$id]) && $list[] = ['key' => $key, 'icon' => $icon, 'href' => $key === 'is' ? '/statements?tab=pl' : $menu[$id]];
            }

            $list && $out[] = ['key' => $group, 'color' => $color, 'items' => $list];
        }

        return $out;
    }
}
