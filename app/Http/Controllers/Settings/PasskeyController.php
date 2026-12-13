<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passkeys\Passkey;

class PasskeyController extends Controller
{
    /**
     * Show the user's registered passkeys.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return Inertia::render('settings/Passkeys', [
            'passkeys' => $user->passkeys()
                ->latest()
                ->get()
                ->map(fn (Passkey $passkey): array => [
                    'id' => $passkey->id,
                    'name' => $passkey->name,
                    'authenticator' => $passkey->authenticator,
                    'created_at' => $passkey->created_at?->toIso8601String(),
                    'last_used_at' => $passkey->last_used_at?->toIso8601String(),
                ])
                ->all(),
        ]);
    }
}
