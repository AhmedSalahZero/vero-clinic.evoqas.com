<?php

namespace App\Support;

/** Which branch the signed-in person is looking at: the one they are pinned to, or the one picked in the switcher (0 = all). */
class Branches
{
    public static function current(): int
    {
        $user = auth()->user();

        if (! $user) {
            return 0;
        }

        return $user->branch_id ? (int) $user->branch_id : (int) session('branch_id', 0);
    }
}
