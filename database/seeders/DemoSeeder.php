<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use App\Modules\Tenancy\Services\CertificateService;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Demo data for local development and sales demos: a merchant in SUNAT beta (public MODDATOS credentials
 * and a self-signed certificate, which beta accepts), a cashier, a pending invitation and real documents.
 *
 *   php artisan db:seed --class=DemoSeeder
 *   php artisan queue:work --stop-when-empty   # sends the documents to SUNAT beta
 *
 * Every demo account uses the password "password". Never run it in production.
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'password';

    public function run(CertificateService $certificates, IssueInvoiceAction $issue): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder crea cuentas con contraseña conocida: no se ejecuta en producción.');
        }

        $operator = $this->user('plataforma@demo.test', 'Operador de la plataforma', null, 'admin');
        $operator->forceFill(['is_platform_admin' => true])->save();

        $company = Company::updateOrCreate(['ruc' => '20000000001'], [
            'razon_social' => 'POLLERIA DEMO SAC',
            'nombre_comercial' => 'Pollería Demo',
            'direccion' => 'AV. LARCO 123, MIRAFLORES',
            'cta_detraccion' => '00-000-123456',
            'ubigeo' => '150122',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass_enc' => 'moddatos',
            'sunat_env' => 'beta',
            'monthly_quota' => 500,
            'is_active' => true,
        ]);
        $certificates->installFromPem($company, $this->selfSignedPem($company->ruc));
        $certificates->seedDefaultSeries($company);
        $certificates->seedDefaultCustomer($company);

        $this->user('dueno@demo.test', 'Rosa Quispe', $company->id, 'admin');
        $this->user('caja@demo.test', 'Carlos Caja', $company->id, 'cashier');
        $this->user('nuevo@demo.test', 'Comercio por registrar', null, 'admin');

        if (Invoice::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            return;
        }

        TenantContext::set($company->id);
        try {
            $walkIn = Customer::withoutGlobalScopes()->where('company_id', $company->id)->where('doc_number', '00000000')->firstOrFail();
            $person = Customer::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '45678912'],
                ['name' => 'ANA TORRES', 'phone' => '999888777'],
            );
            $business = Customer::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20100066603'],
                ['name' => 'CORPORACION CLIENTE SAC', 'address' => 'JR. DE LA UNION 456, LIMA'],
            );

            $line = fn (string $description, float $quantity, float $price, string $unit = 'NIU') => new InvoiceLineDto(null, $unit, $description, $quantity, $price, '10');

            $issue->execute($company, new InvoiceInputDto('03', $person->id, [
                $line('Pollo a la brasa 1/4', 2, 18.50),
                $line('Gaseosa 500 ml', 2, 4.00),
                $line('Costo de envío', 1, 5.00, 'ZZ'),
            ], externalId: 'PED-DEMO-1', channel: 'api'));

            $issue->execute($company, new InvoiceInputDto('03', $walkIn->id, [
                $line('Pollo a la brasa 1/2', 1, 34.00),
                $line('Papas familiares', 1, 12.00),
            ], externalId: 'PED-DEMO-2', channel: 'api'));

            $issue->execute($company, new InvoiceInputDto('01', $business->id, [
                $line('Almuerzo corporativo', 20, 22.00),
                $line('Costo de envío', 1, 15.00, 'ZZ'),
            ]));
        } finally {
            TenantContext::clear();
        }
    }

    private function user(string $email, string $name, ?int $companyId, string $role): User
    {
        $user = User::updateOrCreate(['email' => $email], [
            'name' => $name,
            'password' => Hash::make(self::PASSWORD),
            'company_id' => $companyId,
            'role' => $role,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /** SUNAT beta accepts any well-formed certificate; production needs a real one from an authorized entity. */
    private function selfSignedPem(string $ruc): string
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (! getenv('OPENSSL_CONF') && is_file($cnf)) {
            $options['config'] = $cnf;
        }

        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => $ruc], $key, $options);
        $x509 = openssl_csr_sign($csr, null, $key, 365, $options);
        openssl_pkey_export($key, $keyPem, null, $options);
        openssl_x509_export($x509, $certPem);

        return $keyPem."\n".$certPem;
    }
}
