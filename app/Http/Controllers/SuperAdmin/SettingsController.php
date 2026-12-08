<?php

// Ye Super Admin ke platform settings dikhata aur save karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    // Super Admin settings page dikhata hai.
    public function index(): Response
    {
        return Inertia::render('SuperAdmin/Settings/Index', [
            'platform' => Inertia::defer(fn () => [
                'display_name' => DB::table('platform_settings')->where('key', 'display_name')->value('value') ?? config('branding.name'),
                'environment' => config('app.env'),
                'timezone' => config('app.timezone'),
            ]),
        ]);
    }

    // Platform settings update karta hai.
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['display_name' => ['required', 'string', 'max:120']]);
        DB::table('platform_settings')->upsert([
            ['key' => 'display_name', 'value' => $data['display_name']],
        ], ['key'], ['value']);

        return back()->with('success', 'Platform display name updated.');
    }
}
