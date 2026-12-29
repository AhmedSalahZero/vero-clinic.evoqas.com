<?php

namespace App\Support\Concerns;

/** An address with the number of a record of another branch answers 404, by the same rule as the lists (use with BelongsToBranch). */
trait BindsToBranch
{
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->inMyBranch();
    }
}
