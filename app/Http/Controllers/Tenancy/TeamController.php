<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use App\Support\AccountInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Company admins invite cashiers/admins, change roles and remove access, without the platform owner. */
class TeamController extends Controller
{
    private const ROLE_LABELS = ['admin' => 'administrador', 'cashier' => 'cajero'];

    public function index(Request $request): Response
    {
        $company = $this->adminCompany($request);

        return Inertia::render('settings/Team', [
            'members' => User::where('company_id', $company->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'created_at'])
                ->map(fn (User $user) => [...$user->only(['id', 'name', 'email', 'role', 'created_at']), 'is_me' => $user->id === $request->user()->id]),
            'inviteLink' => $request->session()->get('inviteLink'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = $this->adminCompany($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'in:admin,cashier'],
        ], [
            'email.unique' => 'Ese correo ya tiene una cuenta. Si es de otra empresa, usa otro correo.',
        ]);

        $user = AccountInvitation::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'company_id' => $company->id,
            'role' => $validated['role'],
        ]);
        $link = AccountInvitation::send($user);
        AuditLog::record('member.invited', "Invitó a {$user->email} como ".self::ROLE_LABELS[$user->role], $user, ['role' => $user->role], $company->id);

        return redirect('/settings/team')
            ->with('inviteLink', ['email' => $user->email, 'url' => $link])
            ->with('success', "Invitación creada para {$user->email}.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $company = $this->adminCompany($request);
        $validated = $request->validate(['role' => ['required', 'in:admin,cashier']]);
        $member = $this->member($company, $id);

        if ($validated['role'] !== 'admin') {
            $this->ensureAnotherAdminRemains($company, $member);
        }

        $previousRole = $member->role;
        $member->forceFill(['role' => $validated['role']])->save();
        if ($previousRole !== $member->role) {
            AuditLog::record('member.role_changed', "Cambió el rol de {$member->email} a ".self::ROLE_LABELS[$member->role], $member, ['from' => $previousRole, 'to' => $member->role], $company->id);
        }

        return redirect('/settings/team')->with('success', "Rol de {$member->email} actualizado.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $company = $this->adminCompany($request);
        $member = $this->member($company, $id);

        if ($member->id === $request->user()->id) {
            throw ValidationException::withMessages(['member' => 'No puedes quitarte el acceso a ti mismo.']);
        }
        $this->ensureAnotherAdminRemains($company, $member);

        $email = $member->email;
        $member->delete();
        AuditLog::record('member.removed', "Quitó el acceso a {$email}", null, ['user_id' => $id, 'email' => $email], $company->id);

        return redirect('/settings/team')->with('success', "Se quitó el acceso a {$email}.");
    }

    private function adminCompany(Request $request): Company
    {
        $user = $request->user();
        abort_unless($user->role === 'admin', 403);

        return $user->company;
    }

    private function member(Company $company, int $id): User
    {
        return User::where('company_id', $company->id)->findOrFail($id);
    }

    private function ensureAnotherAdminRemains(Company $company, User $member): void
    {
        $otherAdmins = User::where('company_id', $company->id)
            ->where('role', 'admin')
            ->whereKeyNot($member->id)
            ->exists();

        if ($member->role === 'admin' && ! $otherAdmins) {
            throw ValidationException::withMessages(['member' => 'La empresa debe tener al menos un administrador.']);
        }
    }
}
