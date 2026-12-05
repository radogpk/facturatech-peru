<?php

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

test('sensitive actions are recorded with who, what and from where, without secrets', function () {
    Notification::fake();
    $company = Company::factory()->create(['sunat_sol_pass_enc' => 'clave-vieja']);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin', 'email' => 'dueno@comercio.pe']);

    $this->actingAs($admin)->post('/settings/team', ['name' => 'Caja', 'email' => 'caja@comercio.pe', 'role' => 'cashier']);
    $cashier = User::where('email', 'caja@comercio.pe')->sole();
    $this->actingAs($admin)->patch("/settings/team/{$cashier->id}", ['role' => 'admin']);
    $this->actingAs($admin)->delete("/settings/team/{$cashier->id}");
    $this->actingAs($admin)->post('/settings/integrations/tokens', ['name' => 'App delivery']);
    $token = ApiToken::where('company_id', $company->id)->sole();
    $this->actingAs($admin)->delete("/settings/integrations/tokens/{$token->id}");
    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://hooks.example.com/x']);

    $this->actingAs($admin)->post('/settings/company', [
        'ruc' => $company->ruc, 'razon_social' => $company->razon_social, 'direccion' => 'AV. NUEVA 456', 'ubigeo' => '150101',
        'sunat_sol_user' => $company->sunat_sol_user, 'sunat_sol_pass' => 'clave-nueva', 'sunat_env' => $company->sunat_env,
    ])->assertSessionHasNoErrors();

    $actions = AuditLog::where('company_id', $company->id)->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe([
        'member.invited', 'member.role_changed', 'member.removed',
        'api_token.created', 'api_token.revoked', 'webhook.updated', 'company.updated',
    ]);

    $update = AuditLog::where('action', 'company.updated')->sole();
    expect($update->actor)->toBe('dueno@comercio.pe')
        ->and($update->ip)->toBe('127.0.0.1')
        ->and($update->metadata['fields'])->toContain('direccion', 'sunat_sol_pass');

    $everything = AuditLog::all()->toJson();
    expect($everything)->not->toContain('clave-nueva')->not->toContain('clave-vieja')->not->toContain('whsec_')->not->toContain('ft_');

    // The removed cashier's entries keep a readable actor after the user row is gone.
    expect(AuditLog::where('action', 'member.removed')->sole()->metadata['email'])->toBe('caja@comercio.pe');
});

test('sign-ins and failed attempts are recorded for the user company', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id, 'email' => 'caja@comercio.pe']);

    $this->post('/login', ['email' => 'caja@comercio.pe', 'password' => 'incorrecta']);
    $this->post('/login', ['email' => 'caja@comercio.pe', 'password' => 'password']);

    expect(AuditLog::where('company_id', $company->id)->orderBy('id')->pluck('action')->all())->toBe(['auth.failed', 'auth.login'])
        ->and(AuditLog::where('action', 'auth.login')->sole()->user_id)->toBe($user->id);
});

test('the audit log cannot be edited or deleted', function () {
    $company = Company::factory()->create();
    $log = AuditLog::record('company.updated', 'Algo', null, [], $company->id);

    $attempt = fn (Closure $query) => fn () => DB::transaction($query);
    expect($attempt(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['description' => 'Otra cosa'])))->toThrow(QueryException::class, 'no se puede modificar')
        ->and($attempt(fn () => DB::table('audit_logs')->where('id', $log->id)->delete()))->toThrow(QueryException::class, 'no se puede borrar');
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'Triggers only on PostgreSQL');

test('admins see only their company activity, filtered by type; cashiers cannot', function () {
    $this->withoutVite();
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

    AuditLog::record('invoice.issued', 'Emitió la boleta B001-1 por S/ 10.00', null, [], $company->id);
    AuditLog::record('api_token.created', 'Creó el token de API App', null, [], $company->id);
    AuditLog::record('invoice.issued', 'Emitió la boleta de OTRA empresa', null, [], $other->id);

    $this->actingAs($admin)->get('/settings/activity')->assertInertia(fn (Assert $page) => $page
        ->component('settings/Activity')
        ->has('logs.data', 2)
        ->where('logs.data.0.action', 'api_token.created'));

    $this->actingAs($admin)->get('/settings/activity?filter=documents')->assertInertia(fn (Assert $page) => $page
        ->where('filter', 'documents')
        ->has('logs.data', 1)
        ->where('logs.data.0.description', 'Emitió la boleta B001-1 por S/ 10.00'));

    $this->actingAs($cashier)->get('/settings/activity')->assertForbidden();
});
