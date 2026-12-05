<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\ActiveSessions;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/password', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);
        // Whoever knew the old password is signed out of every other device.
        $closed = ActiveSessions::closeOthers($request->user(), $request->session()->getId());
        AuditLog::record('auth.password_changed', 'Cambió su contraseña', $request->user(), ['sessions_closed' => $closed], $request->user()->company_id);

        return back()->with('success', $closed > 0 ? 'Contraseña actualizada. Cerramos tu sesión en los demás dispositivos.' : 'Contraseña actualizada.');
    }
}
