<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Changes to the money, the numbers, the claims and the calendar of an organization happen one at a time: the second person waits here
 * for the first to finish.
 *
 * The lock is the FIRST thing the transaction does. Anything read before it would be the state from before the wait, and the
 * database keeps showing that old state until the transaction ends. So: take the lock, then read the record again, then check that it
 * may still be changed. Records loaded before this call are only good for their id.
 */
final class OneAtATime
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(int $companyId, callable $work): mixed
    {
        return DB::transaction(function () use ($companyId, $work) {
            Company::query()->whereKey($companyId)->lockForUpdate()->first();

            return $work();
        });
    }
}
