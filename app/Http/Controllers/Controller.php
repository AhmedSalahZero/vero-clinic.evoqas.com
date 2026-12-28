<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Deleting anything financial or clinical is an owner decision.
     * (Every module's destroy() calls this first.)
     */
    protected function authorizeDelete(): void
    {
        abort_unless(
            auth()->user()?->canManageUsers() === true,
            403,
            __('errors.delete_requires_admin')
        );
    }
}
