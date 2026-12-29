<?php

namespace App\Support\Concerns;

use App\Support\Branches;
use Illuminate\Database\Eloquent\Builder;

/**
 * inMyBranch() limits a query to what a person pinned to one branch may see: the records of the branch and the ones that belong to
 * no branch. Nobody else is limited. It is a scope a list asks for, not a global one: a patient's credit, a doctor's free times and
 * the payroll have to count every branch.
 *
 * A model whose rule is different (a claim follows its invoices, a leave follows its employee) writes its own branchRule().
 */
trait BelongsToBranch
{
    public function scopeInMyBranch(Builder $query): Builder
    {
        $branch = Branches::pinned();

        return $branch === null ? $query : $query->where(fn (Builder $q) => $this->branchRule($q, $branch));
    }

    /** What a list shows: the records of the person's branch, or for everybody else of the branch picked in the switcher. */
    public function scopeInCurrentBranch(Builder $query): Builder
    {
        $picked = Branches::current();

        return Branches::pinned() !== null
            ? $query->inMyBranch()
            : $query->when($picked, fn (Builder $q) => $q->where($this->qualifyColumn('branch_id'), $picked));
    }

    protected function branchRule(Builder $query, int $branch): void
    {
        $column = $this->qualifyColumn('branch_id');

        $query->where($column, $branch)->orWhereNull($column);
    }
}
