<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BranchSwitchController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $id = (int) $request->validate(['branch_id' => ['required', 'integer', 'min:0']])['branch_id'];

        if ($id !== 0) {
            // Branch::query() is already limited to the user's own clinic group.
            abort_unless(Branch::query()->whereKey($id)->where('is_active', true)->exists(), 404);
        }

        // A user pinned to one branch cannot look at the others.
        $pinned = $request->user()->branch_id;
        if ($pinned && $id !== (int) $pinned) {
            abort(403, __('errors.forbidden'));
        }

        $request->session()->put('branch_id', $id);

        return back();
    }
}
