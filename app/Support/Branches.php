<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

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

    /**
     * The branch this person is locked to, or null when nothing is locked: they work in all branches, or the group has one branch only
     * (a stopped branch counts, its records are still there). The switcher never locks anything.
     */
    public static function pinned(): ?int
    {
        $user = auth()->user();

        if (! $user?->branch_id || ! $user->company_id) {
            return null;
        }

        $key = "branches.pinned.{$user->company_id}.{$user->branch_id}";
        $memo = request()->attributes;
        if (! $memo->has($key)) {
            $memo->set($key, Branch::withoutGlobalScopes()->where('company_id', $user->company_id)->count() > 1);
        }

        return $memo->get($key) ? (int) $user->branch_id : null;
    }

    /** May this person open the record? The rule of the lists, asked for one record: for a link on a page, not for the rows of a list. */
    public static function canSee(?Model $record): bool
    {
        return $record !== null && (self::pinned() === null || $record->newQuery()->inMyBranch()->whereKey($record->getKey())->exists());
    }

    /** May this person change a record of this branch? A record without a branch belongs to the whole group. */
    public static function allows(int|string|null $branchId): bool
    {
        $pinned = self::pinned();

        return $pinned === null || $branchId === null || (int) $branchId === $pinned;
    }

    /**
     * The name of the record's branch when it is not the person's own, for a list that also holds records of other branches. The names are read once.
     *
     * @return array{name: ?string, name_ar: ?string}|null
     */
    public static function elsewhere(int|string|null $branchId): ?array
    {
        if (self::allows($branchId)) {
            return null;
        }

        $memo = request()->attributes;
        if (! $memo->has('branches.names')) {
            $memo->set('branches.names', Branch::query()->get(['id', 'name', 'name_ar'])->keyBy('id'));
        }

        return $memo->get('branches.names')->get((int) $branchId)?->only(['name', 'name_ar']);
    }

    /** Refuse unless every one of these branches is this person's: the branch of each record the action changes. */
    public static function assertAllows(int|string|null ...$branchIds): void
    {
        foreach ($branchIds as $id) {
            abort_unless(self::allows($id), 403, __('ui.branch_other_forbidden'));
        }
    }

    /** The rules for a branch sent by a form: a branch of the clinic, and the person's own one when they are pinned. */
    public static function rule(int $companyId): array
    {
        $pinned = self::pinned();

        return array_merge(
            ['integer', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            $pinned === null ? [] : [Rule::in([$pinned])],
        );
    }

    /** Limit a query of people to the ones of the person's branch and the ones who work in all branches (who may be booked, or linked to an employee). */
    public static function limitPeople($query)
    {
        return $query->when(self::pinned(), fn ($q, $branch) => $q->where(fn ($w) => $w->whereNull('users.branch_id')->orWhere('users.branch_id', $branch)));
    }

    /** The branches a form offers. */
    public static function choices(): Collection
    {
        $pinned = self::pinned();

        return Branch::query()->where('is_active', true)->when($pinned, fn ($q) => $q->whereKey($pinned))->orderBy('id')->get(['id', 'name', 'name_ar']);
    }

    /** The "Branch" cell of an Excel file: branch id => one cell with its name, or $shared for a cost of the whole clinic. No cell when the clinic has one branch. */
    public static function column(bool $arabic, string $shared): \Closure
    {
        $names = Branch::query()->get(['id', 'name', 'name_ar'])->mapWithKeys(fn (Branch $b) => [$b->id => $arabic && $b->name_ar ? $b->name_ar : $b->name]);

        return fn (?int $id): array => $names->count() > 1 ? [$id === null ? $shared : (string) $names->get($id)] : [];
    }
}
