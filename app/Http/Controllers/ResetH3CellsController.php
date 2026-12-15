<?php

namespace App\Http\Controllers;

use App\Services\H3\ResetH3Cells;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ResetH3CellsController extends Controller
{
    public function __invoke(Request $request, ResetH3Cells $reset): RedirectResponse
    {
        $token = config('maps.stats_reset_token');
        abort_unless(is_string($token) && $token !== '', 403);

        $validated = $request->validate(['password' => ['required', 'string']]);

        if (! hash_equals($token, $validated['password'])) {
            throw ValidationException::withMessages(['password' => 'The reset token is incorrect.']);
        }

        $reset->handle();

        return redirect()->route('stats')->with('status', 'All H3 cells were cleared. New requests will regenerate them.');
    }
}
