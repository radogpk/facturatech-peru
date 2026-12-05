<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile settings.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return to_route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // Without these accounts nobody could manage the platform or the company (its documents stay).
        if ($user->is_platform_admin) {
            throw ValidationException::withMessages(['password' => 'Eres el administrador de la plataforma: tu cuenta no se puede borrar desde aquí.']);
        }
        if ($user->company_id && $user->role === 'admin'
            && ! User::where('company_id', $user->company_id)->where('role', 'admin')->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['password' => 'Eres el único administrador de tu empresa: nombra a otro administrador en Equipo antes de borrar tu cuenta.']);
        }

        if ($user->company_id) {
            AuditLog::record('member.removed', "{$user->email} borró su propia cuenta", null, ['user_id' => $user->id, 'email' => $user->email], $user->company_id);
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
