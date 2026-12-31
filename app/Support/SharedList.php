<?php

namespace App\Support;

/** Two people have the same list open. A row changed on this screen follows this screen, every other row stays as it is now. */
final class SharedList
{
    /**
     * @param array<int|string, mixed> $mine the rows this screen sent, by key
     * @param list<int|string>|null $touched the keys added, changed or removed on this screen. Null: a page opened before this existed, its list replaces
     * @param array<int|string, mixed> $now the rows in the database, by the same key
     *
     * @return array<int|string, mixed> this screen's rows first, then the others
     */
    public static function merge(array $mine, ?array $touched, array $now): array
    {
        if ($touched === null) {
            return $mine;
        }
        $here = array_flip($touched);
        $kept = array_diff_key($now, $here);

        return array_replace(array_filter($mine, fn ($key) => isset($here[$key]) || array_key_exists($key, $now), ARRAY_FILTER_USE_KEY), $kept);
    }
}
