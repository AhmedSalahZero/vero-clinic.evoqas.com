<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Session;

class PreferencesController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'language' => ['sometimes', 'in:en,ar'],
            'theme'    => ['sometimes', 'in:light,dark'],
        ]);

        $request->user()->update($data);

        if (isset($data['language'])) {
            Session::put('locale', $data['language']);
        }

        return back();
    }
}
