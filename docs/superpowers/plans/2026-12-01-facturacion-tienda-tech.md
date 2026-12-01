# Sistema de Facturación Electrónica (MVP Tienda Tecnológica) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Construir el MVP multi-tenant de facturación electrónica SUNAT (Facturas, Boletas, Notas de Crédito, Cotizaciones, Órdenes de Mantenimiento y Detracciones) con firma local síncrona, cola anti-caídas y PWA móvil/PC.

**Architecture:** Monolito modular en Laravel 12 (PHP 8.3+) con aislamiento lógico por `company_id` en PostgreSQL 16 y frontend React/TypeScript vía Inertia.js + Tailwind PWA. La emisión firma el XML localmente con `greenter/greenter` y entrega el PDF A4 al instante para cobrar, mientras `SendInvoiceToSunatJob` transmite el XML a SUNAT en segundo plano con recuperación de error `1033` vía `ConsultCdrService`.

**Tech Stack:** PHP 8.3+/8.4, Laravel 12, PostgreSQL 16/17, `greenter/greenter`, `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`, React + TypeScript + Inertia.js + Tailwind CSS, Pest PHP.

## Global Constraints

- Ámbito normativo: Perú (SUNAT — SEE del Contribuyente), moneda fija `PEN` en MVP, IGV 18% (redondeo `PHP_ROUND_HALF_UP` a 2 decimales).
- Multi-tenant lógico estricto: todas las tablas operativas filtradas por `company_id` excepto `ruc_dni_cache`.
- Credenciales protegidas: `sunat_sol_pass_enc` cifrada en BD (`encrypted` cast) y `cert.pem` guardado en storage privado fuera de `public/`.
- Custodia legal 5 años: persistir XML firmado y CDR (`.zip`) en `storage/app/private/cpe/{company_id}/{YYYY}/{MM}/...`; regenerar PDF A4 bajo demanda.
- Detracción asistida: código `020`, `12.00%` y `operation_type = '1001'` automáticos únicamente en Factura (`01`) con al menos un ítem `is_detraction_eligible = true` y `total > 700.00`.
- Boleta (`03`): si `total > 700.00`, prohíbe `customer.doc_type === '0'` (exige DNI `1`, RUC `6` u otro documento válido).
- Nota de Crédito (`07`): solo permitida si el comprobante padre tiene `sunat_status` en `['accepted', 'accepted_with_obs']`; usa serie `FC01` (para `01`) o `BC01` (para `03`).
- Plazos SUNAT y backoff: `sunat_deadline_at` = fin de día a `+3` días calendario para Factura (`01`) y sus notas, `+7` días calendario para Boleta (`03`) y sus notas; backoff progresivo `1m → 5m → 15m → 1h → 3h → 6h`.
- Cola Laravel con driver `database` y Scheduler cada 10 minutos para rescate.
- Prohibido cambiar el correlativo ante error `1033`; usar `pending_cdr_recovery` + `ConsultCdrService::getStatusCdr`.

---

## File Structure

```text
app/
├── Http/
│   ├── Controllers/
│   │   ├── Billing/
│   │   │   ├── InvoiceController.php          # Emitir, listar, reintentar, descargar PDF/XML/CDR
│   │   │   └── CreditNoteController.php       # Emitir Nota de Crédito desde comprobante padre
│   │   ├── Catalog/
│   │   │   ├── CustomerController.php         # CRUD clientes + endpoint consulta RUC/DNI
│   │   │   └── ItemController.php             # CRUD productos NIU y servicios ZZ
│   │   ├── DashboardController.php            # Contadores semáforo SUNAT + alerta vencimiento CDT
│   │   ├── PublicDocumentController.php       # Portal público /p/{token} y /q/{token}
│   │   ├── ServiceDesk/
│   │   │   ├── QuotationController.php        # CRUD cotizaciones + convertir a comprobante
│   │   │   └── ServiceOrderController.php     # CRUD órdenes de mantenimiento + estados
│   │   └── Tenancy/
│   │       └── CompanySettingsController.php  # Configuración RUC, Clave SOL, CDT (.pfx/.pem), series
│   └── Middleware/
│       └── EnsureCompanyConfigured.php        # Redirige si falta configurar empresa/CDT
├── Jobs/
│   └── SendInvoiceToSunatJob.php              # Envío asíncrono, backoff y recuperación 1033
├── Console/Commands/
│   └── RescuePendingInvoicesCommand.php       # Reencola pending_send/pending_cdr_recovery/stuck sending
├── Modules/
│   ├── BillingCore/
│   │   ├── DTOs/
│   │   │   ├── InvoiceInputDto.php
│   │   │   ├── InvoiceLineDto.php
│   │   │   └── TaxCalculationResult.php
│   │   └── Services/
│   │       ├── IssueInvoiceAction.php         # Validación + bloqueo serie + firma + dispatch job
│   │       └── TaxCalculator.php              # Subtotal, IGV 18%, detracción 12%
│   ├── Contacts/
│   │   ├── Contracts/DocumentLookupInterface.php
│   │   ├── DTOs/LookupResultDto.php
│   │   └── Services/
│   │       ├── CachedDocumentLookupService.php
│   │       └── HttpDocumentLookupAdapter.php
│   ├── DocumentDelivery/
│   │   └── Services/
│   │       ├── InvoicePdfGenerator.php        # PDF A4 Factura/Boleta/NC + QR
│   │       └── QuotationPdfGenerator.php      # PDF A4 Cotización
│   ├── ServiceDesk/
│   │   └── Services/
│   │       └── QuotationToInvoiceMapper.php   # Mapea cotización/orden hacia InvoiceInputDto
│   ├── SunatGateway/
│   │   ├── Contracts/SunatGatewayInterface.php
│   │   ├── DTOs/
│   │   │   ├── SunatBuildResult.php
│   │   │   └── SunatSendResult.php
│   │   ├── Enums/SunatSendOutcome.php
│   │   └── Services/
│   │       ├── GreenterSunatGateway.php       # Único archivo acoplado a greenter/greenter
│   │       └── SunatErrorClassifier.php       # Mapeo códigos SUNAT 0, 1033, 0100-1999, 2000-3999
│   └── Tenancy/
│       └── Services/
│           └── CertificateService.php         # Conversión .pfx/.p12 -> .pem, lectura expiración
└── Models/
    ├── Concerns/BelongsToCompany.php          # Global scope + auto-asignación company_id
    ├── Company.php
    ├── Customer.php
    ├── Invoice.php
    ├── InvoiceItem.php
    ├── Item.php
    ├── Quotation.php
    ├── QuotationItem.php
    ├── RucDniCache.php
    ├── Series.php
    ├── ServiceOrder.php
    └── User.php
resources/
├── views/pdf/
│   ├── invoice.blade.php                      # Plantilla A4 comprobante electrónico + QR
│   └── quotation.blade.php                    # Plantilla A4 cotización
└── js/
    ├── layouts/AppLayout.tsx                  # Shell responsive + barra móvil inferior
    ├── components/
    │   ├── SunatStatusBadge.tsx               # Semáforo Amarillo / Verde / Rojo
    │   └── CustomerLookupField.tsx            # Input RUC/DNI con fallback manual
    └── pages/
        ├── Dashboard.tsx                      # Contadores alertas SUNAT + vencimiento CDT
        ├── Invoices/
        │   ├── Index.tsx
        │   ├── Create.tsx                     # Wizard 3 pasos + badge detracción
        │   └── Show.tsx                       # Botón WhatsApp + descargas
        ├── Quotations/
        │   ├── Index.tsx
        │   └── Create.tsx
        ├── ServiceOrders/
        │   ├── Index.tsx
        │   └── Form.tsx
        ├── Customers/Index.tsx
        ├── Items/Index.tsx
        └── Settings/Company.tsx               # Subida .pfx/.pem + Clave SOL + series
```

---

### Task 1: Prerrequisitos de Entorno, Scaffold Laravel 12 + React + Greenter y PostgreSQL

**Files:**
- Create: `composer.json`, `package.json`, `.env`, `.env.example`, `phpunit.xml`, `bootstrap/app.php`, `tests/Pest.php`, `tests/Feature/ExampleTest.php`

**Interfaces:**
- Consumes: Ninguno (task inicial).
- Produces: Proyecto Laravel 12 operativo en PostgreSQL (`facturacion` / `facturacion_test`), `greenter/greenter`, `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`, `pestphp/pest` y build Vite React+TypeScript+Tailwind funcionando.

- [ ] **Step 1: Verificar e instalar PHP 8.3/8.4 y Composer con extensiones requeridas**

*(Nota de entorno verificada: `node v24.16.0` y `PostgreSQL 17` están instalados; `php` y `composer` deben instalarse si aún no figuran en `PATH`.)*

Run in PowerShell (como Administrador si usa instalador sistema):
```powershell
php -v
if (-not $?) {
    Set-ExecutionPolicy Bypass -Scope Process -Force
    [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072
    iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.4'))
}
php -m | Select-String -Pattern "soap|openssl|pdo_pgsql|curl|fileinfo|mbstring|zip|gd"
composer --version
```
Expected: PHP 8.3+ o 8.4+, Composer 2.x, y todas las extensiones (`soap`, `openssl`, `pdo_pgsql`, `curl`, `fileinfo`, `mbstring`, `zip`, `gd`) listadas en `php.ini`.

- [ ] **Step 2: Crear las bases de datos en PostgreSQL 17**

Run:
```powershell
psql -U postgres -c "CREATE DATABASE facturacion;"
psql -U postgres -c "CREATE DATABASE facturacion_test;"
```
Expected: `CREATE DATABASE` para ambas bases (si pide contraseña, usar la configurada en PostgreSQL local).

- [ ] **Step 3: Inicializar Laravel 12 con React Starter Kit (Inertia + TypeScript + Pest) preservando `docs/` y `.git/`**

Run:
```powershell
composer create-project laravel/react-starter-kit _scaffold --prefer-dist
Move-Item _scaffold\* . -Force
Move-Item _scaffold\.env.example .env.example -Force
Move-Item _scaffold\.gitignore .gitignore -Force
Remove-Item _scaffold -Recurse -Force
Copy-Item .env.example .env
php artisan key:generate
```

- [ ] **Step 4: Instalar paquetes de negocio (`greenter/greenter`, `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`)**

Run:
```powershell
composer require greenter/greenter barryvdh/laravel-dompdf chillerlan/php-qrcode
npm install
npm run build
```
Expected: `composer.json` incluye `greenter/greenter`, `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`; `npm run build` compila sin errores.

- [ ] **Step 5: Configurar `.env` y `phpunit.xml` para PostgreSQL y Queue `database`**

Modify `.env` and `phpunit.xml`:
```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=facturacion
DB_USERNAME=postgres
DB_PASSWORD=tu_password_local
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
```
In `phpunit.xml`, ensure `<env name="DB_CONNECTION" value="pgsql"/>` and `<env name="DB_DATABASE" value="facturacion_test"/>` and `<env name="QUEUE_CONNECTION" value="sync"/>`.

- [ ] **Step 6: Ejecutar migraciones iniciales y test base**

Run:
```powershell
php artisan migrate
php artisan test
```
Expected: Migraciones exitosas y suite base de Pest/PHPUnit en verde (`PASS`).

- [ ] **Step 7: Commit**

```bash
git add -A
git commit -m "chore: scaffold Laravel 12 React Inertia starter with Greenter and PostgreSQL"
```

---

### Task 2: Esquema Multi-Tenant, Modelos Núcleo y Scope de Aislamiento (`Tenancy`)

**Files:**
- Create: `database/migrations/2026_12_01_000001_create_tenancy_and_catalog_tables.php`
- Create: `database/migrations/2026_12_01_000002_create_service_desk_and_billing_tables.php`
- Create: `app/Models/Concerns/BelongsToCompany.php`
- Create: `app/Models/Company.php`, `app/Models/Series.php`, `app/Models/RucDniCache.php`, `app/Models/Customer.php`, `app/Models/Item.php`, `app/Models/ServiceOrder.php`, `app/Models/Quotation.php`, `app/Models/QuotationItem.php`, `app/Models/Invoice.php`, `app/Models/InvoiceItem.php`
- Modify: `app/Models/User.php`
- Create: `database/factories/CompanyFactory.php`, `database/factories/CustomerFactory.php`, `database/factories/ItemFactory.php`, `database/factories/UserFactory.php` (update)
- Test: `tests/Feature/Tenancy/TenantIsolationTest.php`

**Interfaces:**
- Consumes: Laravel Eloquent + `Auth`.
- Produces: Trait `App\Models\Concerns\BelongsToCompany`, modelos con relación `company()`, casts cifrados en `Company::sunat_sol_pass_enc`, y esquema BD completo según spec.

- [ ] **Step 1: Escribir el test de aislamiento multi-tenant que falla**

Create `tests/Feature/Tenancy/TenantIsolationTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('authenticated user only sees records from their own company', function () {
    $companyA = Company::factory()->create(['ruc' => '20111111111']);
    $companyB = Company::factory()->create(['ruc' => '20222222222']);

    $userA = User::factory()->create(['company_id' => $companyA->id, 'role' => 'admin']);
    $userB = User::factory()->create(['company_id' => $companyB->id, 'role' => 'admin']);

    $this->actingAs($userA);
    Customer::create([
        'doc_type' => '6',
        'doc_number' => '20333333333',
        'name' => 'CLIENTE A SAC',
    ]);

    $this->actingAs($userB);
    Customer::create([
        'doc_type' => '6',
        'doc_number' => '20444444444',
        'name' => 'CLIENTE B SAC',
    ]);

    $this->actingAs($userA);
    $customersA = Customer::all();
    expect($customersA)->toHaveCount(1)
        ->and($customersA->first()->name)->toBe('CLIENTE A SAC');
});

test('company sunat_sol_pass_enc is encrypted at rest and decrypted on read', function () {
    $company = Company::factory()->create([
        'sunat_sol_pass_enc' => 'MiClaveSecreta123',
    ]);

    $raw = \Illuminate\Support\Facades\DB::table('companies')->where('id', $company->id)->value('sunat_sol_pass_enc');

    expect($raw)->not->toBe('MiClaveSecreta123')
        ->and($company->fresh()->sunat_sol_pass_enc)->toBe('MiClaveSecreta123');
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/Tenancy/TenantIsolationTest.php`
Expected: FAIL (`Class "App\Models\Company" not found`).

- [ ] **Step 3: Crear migraciones del esquema completo**

Create `database/migrations/2026_12_01_000001_create_tenancy_and_catalog_tables.php`:
```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('ruc', 11)->unique();
            $table->string('razon_social');
            $table->string('nombre_comercial')->nullable();
            $table->string('direccion');
            $table->string('ubigeo', 6)->default('150101');
            $table->string('logo_path')->nullable();
            $table->string('cta_detraccion', 40)->nullable();
            $table->string('sunat_sol_user', 50)->nullable();
            $table->text('sunat_sol_pass_enc')->nullable();
            $table->string('cdt_pem_path')->nullable();
            $table->timestamp('cdt_expires_at')->nullable();
            $table->string('sunat_env', 10)->default('beta');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->cascadeOnDelete();
            $table->string('role', 20)->default('admin')->after('password');
        });

        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('doc_type', 2);
            $table->string('prefix', 4);
            $table->unsignedInteger('current_number')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'prefix']);
        });

        Schema::create('ruc_dni_cache', function (Blueprint $table) {
            $table->id();
            $table->string('doc_type', 1);
            $table->string('doc_number', 15);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('ubigeo', 6)->nullable();
            $table->string('condition', 30)->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamp('fetched_at');
            $table->unique(['doc_type', 'doc_number']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('doc_type', 1);
            $table->string('doc_number', 15);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'doc_type', 'doc_number']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('type', 10);
            $table->string('code', 40);
            $table->string('name');
            $table->string('unit_code', 5)->default('NIU');
            $table->decimal('price_pen', 12, 2);
            $table->string('igv_type', 2)->default('10');
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('ruc_dni_cache');
        Schema::dropIfExists('series');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('role');
        });
        Schema::dropIfExists('companies');
    }
};
```

Create `database/migrations/2026_12_01_000002_create_service_desk_and_billing_tables.php`:
```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('service_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('code', 20);
            $table->string('device_type', 60);
            $table->string('brand_model', 120);
            $table->string('serial_number', 80)->nullable();
            $table->text('problem_description');
            $table->text('diagnosis')->nullable();
            $table->string('status', 20)->default('received');
            $table->decimal('estimated_total', 12, 2)->default(0);
            $table->timestamp('received_at');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('service_order_id')->nullable()->constrained('service_orders')->nullOnDelete();
            $table->string('code', 20);
            $table->date('valid_until');
            $table->string('currency', 3)->default('PEN');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('igv', 12, 2);
            $table->decimal('total', 12, 2);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('public_token', 64)->unique();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('unit_code', 5);
            $table->string('description');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->string('igv_type', 2)->default('10');
            $table->decimal('line_total', 12, 2);
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->foreignId('service_order_id')->nullable()->constrained('service_orders')->nullOnDelete();
            $table->string('doc_type', 2);
            $table->string('series', 4);
            $table->unsignedInteger('number');
            $table->date('issue_date');
            $table->timestamp('issued_at');
            $table->timestamp('sunat_deadline_at');
            $table->string('currency', 3)->default('PEN');
            $table->string('operation_type', 4)->default('0101');
            $table->string('detraction_code', 4)->nullable();
            $table->decimal('detraction_percent', 5, 2)->nullable();
            $table->decimal('detraction_amount', 12, 2)->nullable();
            $table->string('detraction_account', 40)->nullable();
            $table->foreignId('related_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('credit_note_reason_code', 2)->nullable();
            $table->string('credit_note_reason_desc')->nullable();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('igv', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('hash_cpe');
            $table->text('qr_payload');
            $table->string('xml_path');
            $table->string('cdr_path')->nullable();
            $table->string('sunat_status', 30)->index();
            $table->string('sunat_code', 10)->nullable();
            $table->text('sunat_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->string('public_token', 64)->unique();
            $table->timestamps();
            $table->unique(['company_id', 'series', 'number']);
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('unit_code', 5);
            $table->string('description');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_value', 12, 4);
            $table->decimal('unit_price', 12, 2);
            $table->string('igv_type', 2);
            $table->decimal('igv_amount', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
        Schema::dropIfExists('service_orders');
    }
};
```

- [ ] **Step 4: Implementar `BelongsToCompany` y todos los modelos Eloquent + Factories**

Create `app/Models/Concerns/BelongsToCompany.php`:
```php
<?php

namespace App\Models\Concerns;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $user = Auth::user();
            if ($user && $user->company_id) {
                $builder->where($builder->qualifyColumn('company_id'), $user->company_id);
            }
        });

        static::creating(function (Model $model): void {
            $user = Auth::user();
            if (empty($model->company_id) && $user && $user->company_id) {
                $model->company_id = $user->company_id;
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
```

Create `app/Models/Company.php`:
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'sunat_sol_pass_enc' => 'encrypted',
            'cdt_expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function series(): HasMany
    {
        return $this->hasMany(Series::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
```

Create `app/Models/Series.php`, `app/Models/RucDniCache.php`, `app/Models/Customer.php`, `app/Models/Item.php`, `app/Models/ServiceOrder.php`, `app/Models/Quotation.php`, `app/Models/QuotationItem.php`, `app/Models/Invoice.php`, `app/Models/InvoiceItem.php`:

```php
// app/Models/Series.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class Series extends Model
{
    use BelongsToCompany;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'current_number' => 'integer'];
    }
}

// app/Models/RucDniCache.php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RucDniCache extends Model
{
    protected $table = 'ruc_dni_cache';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['fetched_at' => 'datetime'];
    }
}

// app/Models/Customer.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use BelongsToCompany, HasFactory;
    protected $guarded = ['id'];
}

// app/Models/Item.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    use BelongsToCompany, HasFactory;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'price_pen' => 'float',
            'is_detraction_eligible' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}

// app/Models/ServiceOrder.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceOrder extends Model
{
    use BelongsToCompany;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'estimated_total' => 'float',
            'received_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
}

// app/Models/Quotation.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quotation extends Model
{
    use BelongsToCompany;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['valid_until' => 'date', 'subtotal' => 'float', 'igv' => 'float', 'total' => 'float'];
    }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function serviceOrder(): BelongsTo { return $this->belongsTo(ServiceOrder::class); }
    public function items(): HasMany { return $this->hasMany(QuotationItem::class); }
}

// app/Models/QuotationItem.php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_price' => 'float', 'line_total' => 'float', 'is_detraction_eligible' => 'boolean'];
    }
    public function quotation(): BelongsTo { return $this->belongsTo(Quotation::class); }
}

// app/Models/Invoice.php
<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use BelongsToCompany;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'issued_at' => 'datetime',
            'sunat_deadline_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'subtotal' => 'float',
            'igv' => 'float',
            'total' => 'float',
            'detraction_percent' => 'float',
            'detraction_amount' => 'float',
            'retry_count' => 'integer',
        ];
    }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function relatedInvoice(): BelongsTo { return $this->belongsTo(Invoice::class, 'related_invoice_id'); }
    public function items(): HasMany { return $this->hasMany(InvoiceItem::class); }
}

// app/Models/InvoiceItem.php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_value' => 'float', 'unit_price' => 'float', 'igv_amount' => 'float', 'line_total' => 'float', 'is_detraction_eligible' => 'boolean'];
    }
    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }
}
```

Modify `app/Models/User.php` añadiendo `'company_id'` y `'role'` a `$fillable` y la relación `company()`:
```php
protected $fillable = ['company_id', 'name', 'email', 'password', 'role'];

public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
{
    return $this->belongsTo(Company::class);
}
```

Create Factories (`database/factories/CompanyFactory.php`, `CustomerFactory.php`, `ItemFactory.php` y actualizar `UserFactory.php`):
```php
// database/factories/CompanyFactory.php
public function definition(): array
{
    return [
        'ruc' => '20' . fake()->unique()->numerify('#########'),
        'razon_social' => fake()->company() . ' SAC',
        'direccion' => fake()->streetAddress(),
        'ubigeo' => '150101',
        'sunat_sol_user' => 'MODDATOS',
        'sunat_sol_pass_enc' => 'moddatos',
        'sunat_env' => 'beta',
        'is_active' => true,
    ];
}

// database/factories/CustomerFactory.php
public function definition(): array
{
    return [
        'company_id' => \App\Models\Company::factory(),
        'doc_type' => '6',
        'doc_number' => '20' . fake()->unique()->numerify('#########'),
        'name' => fake()->company(),
        'address' => fake()->address(),
        'phone' => '9' . fake()->numerify('########'),
        'email' => fake()->safeEmail(),
    ];
}

// database/factories/ItemFactory.php
public function definition(): array
{
    return [
        'company_id' => \App\Models\Company::factory(),
        'type' => 'product',
        'code' => strtoupper(fake()->unique()->bothify('ITM-####')),
        'name' => fake()->words(3, true),
        'unit_code' => 'NIU',
        'price_pen' => 100.00,
        'igv_type' => '10',
        'is_detraction_eligible' => false,
        'detraction_code' => null,
        'is_active' => true,
    ];
}

// database/factories/UserFactory.php (añadir en definition)
'company_id' => \App\Models\Company::factory(),
'role' => 'admin',
```

- [ ] **Step 5: Ejecutar migraciones y tests**

Run:
```powershell
php artisan migrate
php artisan test tests/Feature/Tenancy/TenantIsolationTest.php
```
Expected: `PASS` (ambos tests verdes).

- [ ] **Step 6: Commit**

```bash
git add database/ app/Models/ tests/Feature/Tenancy/TenantIsolationTest.php
git commit -m "feat(tenancy): add multi-tenant schema, models, encrypted casts, and isolation scope"
```

---

### Task 3: Gestión de Certificados CDT y Configuración de Empresa (`Tenancy` Onboarding)

**Files:**
- Create: `app/Modules/Tenancy/Services/CertificateService.php`
- Create: `app/Http/Controllers/Tenancy/CompanySettingsController.php`
- Create: `app/Http/Middleware/EnsureCompanyConfigured.php`
- Modify: `routes/web.php`, `bootstrap/app.php`
- Test: `tests/Feature/Tenancy/CertificateAndOnboardingTest.php`

**Interfaces:**
- Consumes: `Company`, `Series`, PHP `openssl_*` functions.
- Produces:
  - `CertificateService::installFromPkcs12(Company $company, string $pfxBinary, string $password): CarbonImmutable` (devuelve `validTo` tras guardar `storage/app/private/tenants/{company_id}/cert.pem`)
  - `CertificateService::installFromPem(Company $company, string $pemContent): CarbonImmutable`
  - `CertificateService::seedDefaultSeries(Company $company): void` (crea `F001`, `B001`, `FC01`, `BC01` si no existen)

- [ ] **Step 1: Escribir tests de conversión PKCS#12 a PEM, lectura de vencimiento y seed de series**

Create `tests/Feature/Tenancy/CertificateAndOnboardingTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\User;
use App\Modules\Tenancy\Services\CertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeTestPkcs12(string $password): string
{
    $privkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => '20111111111'], $privkey);
    $x509 = openssl_csr_sign($csr, null, $privkey, 365);
    openssl_pkcs12_export($x509, $pfxOut, $privkey, $password);
    return $pfxOut;
}

test('installFromPkcs12 converts pfx to private pem and records expiry', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);
    $pfx = makeTestPkcs12('secret123');

    $expiresAt = $service->installFromPkcs12($company, $pfx, 'secret123');
    $company->refresh();

    expect($company->cdt_pem_path)->toBe("tenants/{$company->id}/cert.pem")
        ->and($expiresAt->isFuture())->toBeTrue();

    $pem = Storage::disk('local')->get($company->cdt_pem_path);
    expect($pem)->toContain('BEGIN PRIVATE KEY')
        ->and($pem)->toContain('BEGIN CERTIFICATE');
});

test('installFromPkcs12 rejects wrong password with validation exception', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);
    $pfx = makeTestPkcs12('secret123');

    expect(fn () => $service->installFromPkcs12($company, $pfx, 'wrong-pass'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

test('seedDefaultSeries creates F001 B001 FC01 BC01 idempotently', function () {
    $company = Company::factory()->create();
    $service = app(CertificateService::class);

    $service->seedDefaultSeries($company);
    $service->seedDefaultSeries($company);

    expect($company->series()->pluck('prefix')->sort()->values()->all())
        ->toBe(['B001', 'BC01', 'F001', 'FC01']);
});

test('admin can update company settings and upload pfx via controller', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $pfxFile = \Illuminate\Http\UploadedFile::fake()->createWithContent('cdt.pfx', makeTestPkcs12('clave123'));

    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => '20600123456',
            'razon_social' => 'TECH STORE SAC',
            'direccion' => 'AV. WILSON 1020 LIMA',
            'ubigeo' => '150101',
            'cta_detraccion' => '00-000-123456',
            'sunat_sol_user' => 'FACTURAD',
            'sunat_sol_pass' => 'SolPass123',
            'sunat_env' => 'beta',
            'cdt_file' => $pfxFile,
            'cdt_password' => 'clave123',
        ])
        ->assertRedirect('/settings/company');

    $company->refresh();
    expect($company->ruc)->toBe('20600123456')
        ->and($company->cdt_pem_path)->not->toBeNull()
        ->and($company->series()->count())->toBe(4);
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/Tenancy/CertificateAndOnboardingTest.php`
Expected: FAIL (`CertificateService` does not exist).

- [ ] **Step 3: Implementar `CertificateService`, `CompanySettingsController`, middleware y rutas**

Create `app/Modules/Tenancy/Services/CertificateService.php`:
```php
<?php

namespace App\Modules\Tenancy\Services;

use App\Models\Company;
use App\Models\Series;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CertificateService
{
    public function installFromPkcs12(Company $company, string $pfxBinary, string $password): CarbonImmutable
    {
        $certs = [];
        if (!@openssl_pkcs12_read($pfxBinary, $certs, $password)) {
            throw ValidationException::withMessages([
                'cdt_file' => 'No se pudo leer el certificado .pfx/.p12. Verifica la contraseña.',
            ]);
        }

        $pemContent = ($certs['pkey'] ?? '') . "\n" . ($certs['cert'] ?? '');
        if (!empty($certs['extracerts']) && is_array($certs['extracerts'])) {
            $pemContent .= "\n" . implode("\n", $certs['extracerts']);
        }

        return $this->installFromPem($company, $pemContent);
    }

    public function installFromPem(Company $company, string $pemContent): CarbonImmutable
    {
        $parsed = @openssl_x509_parse($pemContent);
        $hasKey = @openssl_pkey_get_private($pemContent) !== false;

        if (!$parsed || !$hasKey || empty($parsed['validTo_time_t'])) {
            throw ValidationException::withMessages([
                'cdt_file' => 'El certificado no contiene clave privada y certificado X.509 válidos.',
            ]);
        }

        $expiresAt = CarbonImmutable::createFromTimestamp((int) $parsed['validTo_time_t']);
        $path = "tenants/{$company->id}/cert.pem";

        Storage::disk('local')->put($path, $pemContent);
        $company->update([
            'cdt_pem_path' => $path,
            'cdt_expires_at' => $expiresAt,
        ]);

        return $expiresAt;
    }

    public function seedDefaultSeries(Company $company): void
    {
        $defaults = [
            ['doc_type' => '01', 'prefix' => 'F001'],
            ['doc_type' => '03', 'prefix' => 'B001'],
            ['doc_type' => '07', 'prefix' => 'FC01'],
            ['doc_type' => '07', 'prefix' => 'BC01'],
        ];

        foreach ($defaults as $item) {
            Series::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'prefix' => $item['prefix']],
                ['doc_type' => $item['doc_type'], 'current_number' => 0, 'is_active' => true]
            );
        }
    }
}
```

Create `app/Http/Controllers/Tenancy/CompanySettingsController.php`:
```php
<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Modules\Tenancy\Services\CertificateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CompanySettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        $company = $request->user()->company()->with('series')->firstOrFail();

        return Inertia::render('Settings/Company', [
            'company' => [
                'id' => $company->id,
                'ruc' => $company->ruc,
                'razon_social' => $company->razon_social,
                'nombre_comercial' => $company->nombre_comercial,
                'direccion' => $company->direccion,
                'ubigeo' => $company->ubigeo,
                'cta_detraccion' => $company->cta_detraccion,
                'sunat_sol_user' => $company->sunat_sol_user,
                'sunat_env' => $company->sunat_env,
                'has_cdt' => !empty($company->cdt_pem_path),
                'cdt_expires_at' => $company->cdt_expires_at?->toIso8601String(),
                'series' => $company->series,
            ],
        ]);
    }

    public function update(Request $request, CertificateService $certService): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $validated = $request->validate([
            'ruc' => ['required', 'digits:11'],
            'razon_social' => ['required', 'string', 'max:255'],
            'nombre_comercial' => ['nullable', 'string', 'max:255'],
            'direccion' => ['required', 'string', 'max:255'],
            'ubigeo' => ['required', 'digits:6'],
            'cta_detraccion' => ['nullable', 'string', 'max:40'],
            'sunat_sol_user' => ['required', 'string', 'max:50'],
            'sunat_sol_pass' => ['nullable', 'string', 'max:100'],
            'sunat_env' => ['required', 'in:beta,prod'],
            'cdt_file' => ['nullable', 'file', 'max:2048'],
            'cdt_password' => ['nullable', 'string', 'max:100'],
        ]);

        $company = $request->user()->company;
        $updateData = [
            'ruc' => $validated['ruc'],
            'razon_social' => $validated['razon_social'],
            'nombre_comercial' => $validated['nombre_comercial'] ?? null,
            'direccion' => $validated['direccion'],
            'ubigeo' => $validated['ubigeo'],
            'cta_detraccion' => $validated['cta_detraccion'] ?? null,
            'sunat_sol_user' => $validated['sunat_sol_user'],
            'sunat_env' => $validated['sunat_env'],
        ];

        if (!empty($validated['sunat_sol_pass'])) {
            $updateData['sunat_sol_pass_enc'] = $validated['sunat_sol_pass'];
        }

        $company->update($updateData);

        if ($request->hasFile('cdt_file')) {
            $content = file_get_contents($request->file('cdt_file')->getRealPath());
            $ext = strtolower($request->file('cdt_file')->getClientOriginalExtension());
            if ($ext === 'pem') {
                $certService->installFromPem($company, $content);
            } else {
                $certService->installFromPkcs12($company, $content, (string) ($validated['cdt_password'] ?? ''));
            }
        }

        $certService->seedDefaultSeries($company);

        return redirect('/settings/company')->with('success', 'Configuración guardada.');
    }
}
```

Create `app/Http/Middleware/EnsureCompanyConfigured.php`, registra alias `'company.configured'` en `bootstrap/app.php` y rutas en `routes/web.php`:
```php
// app/Http/Middleware/EnsureCompanyConfigured.php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyConfigured
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->user()?->company;
        if (!$company || empty($company->cdt_pem_path) || empty($company->sunat_sol_user)) {
            return redirect('/settings/company');
        }
        return $next($request);
    }
}

// bootstrap/app.php (dentro de withMiddleware)
$middleware->alias([
    'company.configured' => \App\Http\Middleware\EnsureCompanyConfigured::class,
]);

// routes/web.php (dentro de middleware auth)
Route::get('/settings/company', [CompanySettingsController::class, 'edit'])->name('settings.company.edit');
Route::post('/settings/company', [CompanySettingsController::class, 'update'])->name('settings.company.update');
```

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Feature/Tenancy/CertificateAndOnboardingTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Tenancy/ app/Http/Controllers/Tenancy/ app/Http/Middleware/ routes/web.php tests/Feature/Tenancy/
git commit -m "feat(tenancy): add CDT certificate conversion, series seeding, and company onboarding"
```

---

### Task 4: Contactos, Caché Compartida RUC/DNI y Catálogo (`Contacts` & `Catalog`)

**Files:**
- Create: `app/Modules/Contacts/Contracts/DocumentLookupInterface.php`
- Create: `app/Modules/Contacts/DTOs/LookupResultDto.php`
- Create: `app/Modules/Contacts/Services/CachedDocumentLookupService.php`
- Create: `app/Modules/Contacts/Services/HttpDocumentLookupAdapter.php`
- Create: `app/Http/Controllers/Catalog/CustomerController.php`
- Create: `app/Http/Controllers/Catalog/ItemController.php`
- Modify: `app/Providers/AppServiceProvider.php`, `config/services.php`, `routes/web.php`
- Test: `tests/Feature/Contacts/DocumentLookupAndCatalogTest.php`

**Interfaces:**
- Consumes: `RucDniCache`, `Customer`, `Item`, `config('services.peru_api')`.
- Produces:
  - `DocumentLookupInterface::lookup(string $docType, string $docNumber): ?LookupResultDto`
  - `CachedDocumentLookupService::findOrFetch(string $docType, string $docNumber): ?LookupResultDto`
  - Endpoints `/customers`, `/customers/lookup`, `/items`.

- [ ] **Step 1: Escribir tests de caché compartida RUC/DNI, tolerancia a fallo API y CRUD catálogo**

Create `tests/Feature/Contacts/DocumentLookupAndCatalogTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\RucDniCache;
use App\Models\User;
use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('lookup queries external adapter once and caches across tenants', function () {
    $calls = 0;
    $fake = new class($calls) implements DocumentLookupInterface {
        public function __construct(private int &$calls) {}
        public function lookup(string $docType, string $docNumber): ?LookupResultDto
        {
            $this->calls++;
            return new LookupResultDto($docType, $docNumber, 'EMPRESA DEMO SAC', 'AV. PROGRESO 100', '150101', 'HABIDO', 'ACTIVO');
        }
    };
    app()->instance(DocumentLookupInterface::class, $fake);

    $userA = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $userB = User::factory()->create(['company_id' => Company::factory()->create()->id]);

    $this->actingAs($userA)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20555555555')
        ->assertOk()
        ->assertJsonPath('data.name', 'EMPRESA DEMO SAC');

    $this->actingAs($userB)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20555555555')
        ->assertOk()
        ->assertJsonPath('data.name', 'EMPRESA DEMO SAC');

    expect($calls)->toBe(1)
        ->and(RucDniCache::count())->toBe(1);
});

test('lookup returns graceful fallback flag when external API fails', function () {
    $failing = new class implements DocumentLookupInterface {
        public function lookup(string $docType, string $docNumber): ?LookupResultDto
        {
            throw new \RuntimeException('API timeout');
        }
    };
    app()->instance(DocumentLookupInterface::class, $failing);

    $user = User::factory()->create();
    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20666666666')
        ->assertOk()
        ->assertJson([
            'found' => false,
            'manual_fallback' => true,
        ]);
});

test('company can create detraction-eligible service item and regular product item', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/items', [
            'type' => 'service',
            'code' => 'SRV-MANT',
            'name' => 'Mantenimiento Preventivo PC',
            'unit_code' => 'ZZ',
            'price_pen' => 150.00,
            'igv_type' => '10',
            'is_detraction_eligible' => true,
            'detraction_code' => '020',
        ])
        ->assertRedirect();

    $item = Item::first();
    expect($item->unit_code)->toBe('ZZ')
        ->and($item->is_detraction_eligible)->toBeTrue()
        ->and($item->detraction_code)->toBe('020');
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/Contacts/DocumentLookupAndCatalogTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `Contacts` (`DocumentLookupInterface`, `CachedDocumentLookupService`, `HttpDocumentLookupAdapter`) y `Catalog` controllers**

Create `app/Modules/Contacts/DTOs/LookupResultDto.php`:
```php
<?php

namespace App\Modules\Contacts\DTOs;

readonly class LookupResultDto
{
    public function __construct(
        public string $docType,
        public string $docNumber,
        public string $name,
        public ?string $address,
        public ?string $ubigeo,
        public ?string $condition,
        public ?string $status,
    ) {}
}
```

Create `app/Modules/Contacts/Contracts/DocumentLookupInterface.php`:
```php
<?php

namespace App\Modules\Contacts\Contracts;

use App\Modules\Contacts\DTOs\LookupResultDto;

interface DocumentLookupInterface
{
    public function lookup(string $docType, string $docNumber): ?LookupResultDto;
}
```

Create `app/Modules/Contacts/Services/CachedDocumentLookupService.php`:
```php
<?php

namespace App\Modules\Contacts\Services;

use App\Models\RucDniCache;
use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Throwable;

class CachedDocumentLookupService
{
    public function __construct(private DocumentLookupInterface $adapter) {}

    public function findOrFetch(string $docType, string $docNumber): array
    {
        $cached = RucDniCache::where('doc_type', $docType)
            ->where('doc_number', $docNumber)
            ->first();

        if ($cached && $cached->fetched_at->gt(now()->subDays(30))) {
            return [
                'found' => true,
                'manual_fallback' => false,
                'data' => new LookupResultDto(
                    $cached->doc_type,
                    $cached->doc_number,
                    $cached->name,
                    $cached->address,
                    $cached->ubigeo,
                    $cached->condition,
                    $cached->status,
                ),
            ];
        }

        try {
            $result = $this->adapter->lookup($docType, $docNumber);
            if (!$result) {
                return ['found' => false, 'manual_fallback' => true, 'data' => null];
            }

            RucDniCache::updateOrCreate(
                ['doc_type' => $docType, 'doc_number' => $docNumber],
                [
                    'name' => $result->name,
                    'address' => $result->address,
                    'ubigeo' => $result->ubigeo,
                    'condition' => $result->condition,
                    'status' => $result->status,
                    'fetched_at' => now(),
                ]
            );

            return ['found' => true, 'manual_fallback' => false, 'data' => $result];
        } catch (Throwable) {
            if ($cached) {
                return [
                    'found' => true,
                    'manual_fallback' => false,
                    'data' => new LookupResultDto(
                        $cached->doc_type,
                        $cached->doc_number,
                        $cached->name,
                        $cached->address,
                        $cached->ubigeo,
                        $cached->condition,
                        $cached->status,
                    ),
                ];
            }

            return ['found' => false, 'manual_fallback' => true, 'data' => null];
        }
    }
}
```

Create `app/Modules/Contacts/Services/HttpDocumentLookupAdapter.php`:
```php
<?php

namespace App\Modules\Contacts\Services;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Illuminate\Support\Facades\Http;

class HttpDocumentLookupAdapter implements DocumentLookupInterface
{
    public function lookup(string $docType, string $docNumber): ?LookupResultDto
    {
        $baseUrl = rtrim((string) config('services.peru_api.base_url'), '/');
        $token = (string) config('services.peru_api.token');

        if ($baseUrl === '' || $token === '') {
            return null;
        }

        $endpoint = $docType === '6' ? "{$baseUrl}/ruc/{$docNumber}" : "{$baseUrl}/dni/{$docNumber}";
        $response = Http::timeout(4)->withToken($token)->get($endpoint);

        if (!$response->successful()) {
            return null;
        }

        $json = $response->json();
        $name = $json['nombre_o_razon_social'] ?? $json['nombreCompleto'] ?? $json['razonSocial'] ?? null;
        if (!$name) {
            return null;
        }

        return new LookupResultDto(
            docType: $docType,
            docNumber: $docNumber,
            name: (string) $name,
            address: $json['direccion'] ?? null,
            ubigeo: $json['ubigeo'] ?? null,
            condition: $json['condicion'] ?? null,
            status: $json['estado'] ?? null,
        );
    }
}
```

Create `app/Http/Controllers/Catalog/CustomerController.php` and `app/Http/Controllers/Catalog/ItemController.php`:
```php
// app/Http/Controllers/Catalog/CustomerController.php
<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Modules\Contacts\Services\CachedDocumentLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Customers/Index', [
            'customers' => Customer::latest()->get(),
        ]);
    }

    public function lookup(Request $request, CachedDocumentLookupService $lookup): JsonResponse
    {
        $validated = $request->validate([
            'doc_type' => ['required', 'in:1,6'],
            'doc_number' => ['required', 'string', 'max:15'],
        ]);

        return response()->json($lookup->findOrFetch($validated['doc_type'], $validated['doc_number']));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'doc_type' => ['required', 'in:0,1,4,6,7'],
            'doc_number' => ['required', 'string', 'max:15'],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        Customer::updateOrCreate(
            [
                'company_id' => $request->user()->company_id,
                'doc_type' => $validated['doc_type'],
                'doc_number' => $validated['doc_number'],
            ],
            $validated
        );

        return back()->with('success', 'Cliente guardado.');
    }
}

// app/Http/Controllers/Catalog/ItemController.php
<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ItemController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Items/Index', [
            'items' => Item::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:product,service'],
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:255'],
            'unit_code' => ['required', 'in:NIU,ZZ'],
            'price_pen' => ['required', 'numeric', 'min:0.01'],
            'igv_type' => ['required', 'in:10,20,30'],
            'is_detraction_eligible' => ['boolean'],
            'detraction_code' => ['nullable', 'string', 'max:4'],
        ]);

        Item::create($validated);

        return back()->with('success', 'Ítem guardado.');
    }
}
```

Add to `config/services.php`, `app/Providers/AppServiceProvider.php`, and `routes/web.php`:
```php
// config/services.php
'peru_api' => [
    'base_url' => env('PERU_API_BASE_URL', ''),
    'token' => env('PERU_API_TOKEN', ''),
],

// app/Providers/AppServiceProvider.php (en register())
$this->app->bind(
    \App\Modules\Contacts\Contracts\DocumentLookupInterface::class,
    \App\Modules\Contacts\Services\HttpDocumentLookupAdapter::class
);

// routes/web.php (dentro de middleware auth)
Route::get('/customers', [CustomerController::class, 'index']);
Route::get('/customers/lookup', [CustomerController::class, 'lookup']);
Route::post('/customers', [CustomerController::class, 'store']);
Route::get('/items', [ItemController::class, 'index']);
Route::post('/items', [ItemController::class, 'store']);
```

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Feature/Contacts/DocumentLookupAndCatalogTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Contacts/ app/Http/Controllers/Catalog/ app/Providers/AppServiceProvider.php config/services.php routes/web.php tests/Feature/Contacts/
git commit -m "feat(contacts-catalog): add shared RUC/DNI cache lookup and products/services catalog"
```

---

### Task 5: Órdenes de Mantenimiento y Cotizaciones (`ServiceDesk`)

**Files:**
- Create: `app/Modules/ServiceDesk/Services/QuotationToInvoiceMapper.php`
- Create: `app/Http/Controllers/ServiceDesk/ServiceOrderController.php`
- Create: `app/Http/Controllers/ServiceDesk/QuotationController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/ServiceDesk/ServiceDeskFlowTest.php`

**Interfaces:**
- Consumes: `ServiceOrder`, `Quotation`, `QuotationItem`, `Customer`, `Item`, `TaxCalculator` (o cálculo subtotal/IGV consistente).
- Produces:
  - `QuotationToInvoiceMapper::fromQuotation(Quotation $quotation, string $docType): array` (estructura prellenada para formulario/emisión)
  - Rutas `/service-orders`, `/service-orders/{order}/status`, `/quotations`, `/quotations/{quotation}/convert`

- [ ] **Step 1: Escribir tests de orden de mantenimiento, cotización y aislamiento multi-tenant**

Create `tests/Feature/ServiceDesk/ServiceDeskFlowTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('tech store creates service order, advances status, and creates quotation', function () {
    $user = User::factory()->create();
    $customer = Customer::factory()->create(['company_id' => $user->company_id]);
    $serviceItem = Item::factory()->create([
        'company_id' => $user->company_id,
        'type' => 'service',
        'unit_code' => 'ZZ',
        'price_pen' => 800.00,
        'is_detraction_eligible' => true,
        'detraction_code' => '020',
    ]);

    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'brand_model' => 'Lenovo ThinkPad T14',
            'serial_number' => 'SN-998877',
            'problem_description' => 'No enciende tras corte de luz',
            'estimated_total' => 800.00,
        ])
        ->assertRedirect();

    $order = ServiceOrder::firstOrFail();
    expect($order->code)->toBe('OS-0001')
        ->and($order->status)->toBe('received');

    $this->actingAs($user)
        ->patch("/service-orders/{$order->id}/status", [
            'status' => 'ready',
            'diagnosis' => 'Cambio de placa y mantenimiento general',
        ])
        ->assertRedirect();

    expect($order->fresh()->status)->toBe('ready');

    $this->actingAs($user)
        ->post('/quotations', [
            'customer_id' => $customer->id,
            'service_order_id' => $order->id,
            'valid_until' => now()->addDays(7)->toDateString(),
            'items' => [
                [
                    'item_id' => $serviceItem->id,
                    'unit_code' => 'ZZ',
                    'description' => 'Cambio de placa y mantenimiento',
                    'quantity' => 1,
                    'unit_price' => 800.00,
                    'igv_type' => '10',
                    'is_detraction_eligible' => true,
                    'detraction_code' => '020',
                ],
            ],
        ])
        ->assertRedirect();

    $quote = Quotation::firstOrFail();
    expect($quote->code)->toBe('COT-0001')
        ->and((float) $quote->total)->toBe(800.00)
        ->and($quote->public_token)->not->toBeEmpty();
});

test('user cannot attach customer from another tenant to a service order', function () {
    $userA = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $companyB = Company::factory()->create();
    $customerB = Customer::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA)
        ->postJson('/service-orders', [
            'customer_id' => $customerB->id,
            'device_type' => 'PC',
            'brand_model' => 'Custom',
            'problem_description' => 'Falla fuente',
            'estimated_total' => 120.00,
        ])
        ->assertStatus(422);
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/ServiceDesk/ServiceDeskFlowTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `ServiceOrderController`, `QuotationController` y `QuotationToInvoiceMapper`**

Create `app/Modules/ServiceDesk/Services/QuotationToInvoiceMapper.php`:
```php
<?php

namespace App\Modules\ServiceDesk\Services;

use App\Models\Quotation;

class QuotationToInvoiceMapper
{
    public function fromQuotation(Quotation $quotation, string $docType): array
    {
        $quotation->loadMissing(['customer', 'items']);

        return [
            'doc_type' => $docType,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'service_order_id' => $quotation->service_order_id,
            'items' => $quotation->items->map(fn ($item) => [
                'item_id' => $item->item_id,
                'unit_code' => $item->unit_code,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'igv_type' => $item->igv_type,
                'is_detraction_eligible' => $item->is_detraction_eligible,
                'detraction_code' => $item->detraction_code,
            ])->all(),
        ];
    }
}
```

Create `app/Http/Controllers/ServiceDesk/ServiceOrderController.php` and `QuotationController.php`:
```php
// app/Http/Controllers/ServiceDesk/ServiceOrderController.php
<?php

namespace App\Http\Controllers\ServiceDesk;

use App\Http\Controllers\Controller;
use App\Models\ServiceOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ServiceOrderController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('ServiceOrders/Index', [
            'orders' => ServiceOrder::with('customer')->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'device_type' => ['required', 'string', 'max:60'],
            'brand_model' => ['required', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:80'],
            'problem_description' => ['required', 'string'],
            'estimated_total' => ['required', 'numeric', 'min:0'],
        ]);

        $nextNumber = ServiceOrder::count() + 1;
        ServiceOrder::create([
            ...$validated,
            'code' => sprintf('OS-%04d', $nextNumber),
            'status' => 'received',
            'received_at' => now(),
        ]);

        return redirect('/service-orders')->with('success', 'Orden registrada.');
    }

    public function updateStatus(Request $request, ServiceOrder $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:received,diagnosing,waiting_parts,ready,delivered,cancelled'],
            'diagnosis' => ['nullable', 'string'],
        ]);

        $order->update([
            'status' => $validated['status'],
            'diagnosis' => $validated['diagnosis'] ?? $order->diagnosis,
            'delivered_at' => $validated['status'] === 'delivered' ? now() : $order->delivered_at,
        ]);

        return back()->with('success', 'Estado actualizado.');
    }
}

// app/Http/Controllers/ServiceDesk/QuotationController.php
<?php

namespace App\Http\Controllers\ServiceDesk;

use App\Http\Controllers\Controller;
use App\Models\Quotation;
use App\Modules\ServiceDesk\Services\QuotationToInvoiceMapper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QuotationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Quotations/Index', [
            'quotations' => Quotation::with('customer')->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'service_order_id' => ['nullable', Rule::exists('service_orders', 'id')->where('company_id', $companyId)],
            'valid_until' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_code' => ['required', 'in:NIU,ZZ'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.igv_type' => ['required', 'in:10,20,30'],
            'items.*.is_detraction_eligible' => ['boolean'],
            'items.*.detraction_code' => ['nullable', 'string', 'max:4'],
        ]);

        DB::transaction(function () use ($validated) {
            $subtotal = 0.0;
            $igv = 0.0;
            $total = 0.0;
            $lines = [];

            foreach ($validated['items'] as $row) {
                $lineTotal = round($row['quantity'] * $row['unit_price'], 2);
                $lineBase = $row['igv_type'] === '10' ? round($lineTotal / 1.18, 2) : $lineTotal;
                $lineIgv = round($lineTotal - $lineBase, 2);
                $subtotal = round($subtotal + $lineBase, 2);
                $igv = round($igv + $lineIgv, 2);
                $total = round($total + $lineTotal, 2);
                $lines[] = [...$row, 'line_total' => $lineTotal];
            }

            $quotation = Quotation::create([
                'customer_id' => $validated['customer_id'],
                'service_order_id' => $validated['service_order_id'] ?? null,
                'code' => sprintf('COT-%04d', Quotation::count() + 1),
                'valid_until' => $validated['valid_until'],
                'currency' => 'PEN',
                'subtotal' => $subtotal,
                'igv' => $igv,
                'total' => $total,
                'notes' => $validated['notes'] ?? null,
                'status' => 'sent',
                'public_token' => Str::random(48),
            ]);
            $quotation->items()->createMany($lines);
        });

        return redirect('/quotations')->with('success', 'Cotización generada.');
    }

    public function convert(Request $request, Quotation $quotation, QuotationToInvoiceMapper $mapper): Response
    {
        $docType = $request->query('doc_type', $quotation->customer->doc_type === '6' ? '01' : '03');
        return Inertia::render('Invoices/Create', [
            'prefill' => $mapper->fromQuotation($quotation, $docType),
        ]);
    }
}
```

Register routes in `routes/web.php`:
```php
Route::get('/service-orders', [ServiceOrderController::class, 'index']);
Route::post('/service-orders', [ServiceOrderController::class, 'store']);
Route::patch('/service-orders/{order}/status', [ServiceOrderController::class, 'updateStatus']);
Route::get('/quotations', [QuotationController::class, 'index']);
Route::post('/quotations', [QuotationController::class, 'store']);
Route::get('/quotations/{quotation}/convert', [QuotationController::class, 'convert']);
```

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Feature/ServiceDesk/ServiceDeskFlowTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/ServiceDesk/ app/Http/Controllers/ServiceDesk/ routes/web.php tests/Feature/ServiceDesk/
git commit -m "feat(service-desk): add maintenance service orders and quotations with tenant checks"
```

---

### Task 6: Adaptador `SunatGateway` con `Greenter` (`buildAndSign`, `sendSignedXml`, `consultCdr`)

**Files:**
- Create: `app/Modules/SunatGateway/Enums/SunatSendOutcome.php`
- Create: `app/Modules/SunatGateway/DTOs/SunatBuildResult.php`
- Create: `app/Modules/SunatGateway/DTOs/SunatSendResult.php`
- Create: `app/Modules/SunatGateway/Contracts/SunatGatewayInterface.php`
- Create: `app/Modules/SunatGateway/Services/SunatErrorClassifier.php`
- Create: `app/Modules/SunatGateway/Services/GreenterSunatGateway.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Unit/SunatGateway/GreenterSunatGatewayTest.php`

**Interfaces:**
- Consumes: `Company`, `Invoice` (o DTO de documento), `greenter/greenter` (`See`, `BillSender`, `ConsultCdrService`, `SoapClient`, `SunatEndpoints`, `XmlUtils`).
- Produces:
  - `SunatGatewayInterface::buildAndSign(Company $company, array $payload): SunatBuildResult`
  - `SunatGatewayInterface::sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult`
  - `SunatGatewayInterface::consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult`

- [ ] **Step 1: Escribir tests unitarios de `GreenterSunatGateway` y `SunatErrorClassifier`**

Create `tests/Unit/SunatGateway/GreenterSunatGatewayTest.php`:
```php
<?php

use App\Models\Company;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Modules\SunatGateway\Services\SunatErrorClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function generateTestPem(): string
{
    $priv = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => '20600123456'], $priv);
    $x509 = openssl_csr_sign($csr, null, $priv, 365);
    openssl_pkey_export($priv, $privPem);
    openssl_x509_export($x509, $certPem);
    return $privPem . "\n" . $certPem;
}

test('buildAndSign generates signed UBL 2.1 XML with detraction node and QR payload', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'razon_social' => 'TECH STORE SAC',
        'direccion' => 'AV. WILSON 1020',
        'ubigeo' => '150101',
        'cta_detraccion' => '00-000-123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/1/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway();
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 15,
        'issue_date' => '2026-12-01',
        'operation_type' => '1001',
        'subtotal' => 847.46,
        'igv' => 152.54,
        'total' => 1000.00,
        'detraction' => [
            'code' => '020',
            'percent' => 12.00,
            'amount' => 120.00,
            'account' => '00-000-123456',
        ],
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'ZZ',
                'description' => 'Mantenimiento integral de servidores',
                'quantity' => 1,
                'unit_value' => 847.4576,
                'unit_price' => 1000.00,
                'igv_type' => '10',
                'igv_amount' => 152.54,
                'line_total' => 1000.00,
            ],
        ],
    ]);

    expect($result->xmlContent)->toContain('<ds:Signature')
        ->and($result->xmlContent)->toContain('1001')
        ->and($result->xmlContent)->toContain('00-000-123456')
        ->and($result->hashCpe)->not->toBeEmpty()
        ->and($result->qrPayload)->toContain('20600123456|01|F001|15|152.54|1000.00|2026-12-01|6|20100000001|');
});

test('buildAndSign generates signed Credit Note XML referencing parent document', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/1/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway();
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '07',
        'series' => 'FC01',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'operation_type' => '0101',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'related_doc_type' => '01',
        'related_series_number' => 'F001-15',
        'credit_note_reason_code' => '01',
        'credit_note_reason_desc' => 'ANULACION DE LA OPERACION',
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'NIU',
                'description' => 'Teclado mecanico',
                'quantity' => 1,
                'unit_value' => 100.00,
                'unit_price' => 118.00,
                'igv_type' => '10',
                'igv_amount' => 18.00,
                'line_total' => 118.00,
            ],
        ],
    ]);

    expect($result->xmlContent)->toContain('<CreditNote')
        ->and($result->xmlContent)->toContain('F001-15')
        ->and($result->xmlContent)->toContain('ANULACION DE LA OPERACION');
});

test('error classifier distinguishes 1033, transient errors, and definitive tax rejections', function () {
    $classifier = new SunatErrorClassifier();

    expect($classifier->classifyErrorCode('1033'))->toBe(SunatSendOutcome::AlreadyExists1033)
        ->and($classifier->classifyErrorCode('0130'))->toBe(SunatSendOutcome::TransientFailure)
        ->and($classifier->classifyErrorCode('HTTP'))->toBe(SunatSendOutcome::TransientFailure)
        ->and($classifier->classifyErrorCode('2335'))->toBe(SunatSendOutcome::Rejected);
});
```

- [ ] **Step 2: Ejecutar tests para verificar que fallan**

Run: `php artisan test tests/Unit/SunatGateway/GreenterSunatGatewayTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar enums, DTOs, `SunatGatewayInterface`, `SunatErrorClassifier` y `GreenterSunatGateway`**

Create `app/Modules/SunatGateway/Enums/SunatSendOutcome.php`:
```php
<?php

namespace App\Modules\SunatGateway\Enums;

enum SunatSendOutcome: string
{
    case Accepted = 'accepted';
    case AcceptedWithObs = 'accepted_with_obs';
    case TransientFailure = 'transient_failure';
    case AlreadyExists1033 = 'already_exists_1033';
    case Rejected = 'rejected';
}
```

Create `app/Modules/SunatGateway/DTOs/SunatBuildResult.php`:
```php
<?php

namespace App\Modules\SunatGateway\DTOs;

readonly class SunatBuildResult
{
    public function __construct(
        public string $xmlContent,
        public string $hashCpe,
        public string $qrPayload,
    ) {}
}
```

Create `app/Modules/SunatGateway/DTOs/SunatSendResult.php`:
```php
<?php

namespace App\Modules\SunatGateway\DTOs;

use App\Modules\SunatGateway\Enums\SunatSendOutcome;

readonly class SunatSendResult
{
    public function __construct(
        public SunatSendOutcome $outcome,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $cdrZip = null,
    ) {}
}
```

Create `app/Modules/SunatGateway/Contracts/SunatGatewayInterface.php`:
```php
<?php

namespace App\Modules\SunatGateway\Contracts;

use App\Models\Company;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;

interface SunatGatewayInterface
{
    public function buildAndSign(Company $company, array $payload): SunatBuildResult;

    public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult;

    public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult;
}
```

Create `app/Modules/SunatGateway/Services/SunatErrorClassifier.php`:
```php
<?php

namespace App\Modules\SunatGateway\Services;

use App\Modules\SunatGateway\Enums\SunatSendOutcome;

class SunatErrorClassifier
{
    public function classifyErrorCode(string $code): SunatSendOutcome
    {
        if ($code === '1033') {
            return SunatSendOutcome::AlreadyExists1033;
        }

        if (ctype_digit($code)) {
            $numeric = (int) $code;
            if ($numeric >= 2000 && $numeric <= 3999) {
                return SunatSendOutcome::Rejected;
            }
        }

        return SunatSendOutcome::TransientFailure;
    }

    public function formatFriendlyMessage(string $code, string $rawMessage): string
    {
        return match ($code) {
            '1033' => 'El comprobante ya figuraba registrado en SUNAT. Se recuperará el CDR automáticamente.',
            '2017' => 'El RUC del cliente no se encuentra activo o habido en SUNAT.',
            '2324' => 'El comprobante ya fue anulado o modificado previamente.',
            default => "[{$code}] {$rawMessage}",
        };
    }
}
```

Create `app/Modules/SunatGateway/Services/GreenterSunatGateway.php`:
```php
<?php

namespace App\Modules\SunatGateway\Services;

use App\Models\Company;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use DateTime;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company as GreenterCompany;
use Greenter\Model\Sale\Detraction;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice as GreenterInvoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note as GreenterNote;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Report\XmlUtils;
use Greenter\See;
use Greenter\Ws\Services\BillSender;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SunatEndpoints;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GreenterSunatGateway implements SunatGatewayInterface
{
    public function __construct(
        private SunatErrorClassifier $classifier = new SunatErrorClassifier()
    ) {}

    public function buildAndSign(Company $company, array $payload): SunatBuildResult
    {
        $pemContent = Storage::disk('local')->get($company->cdt_pem_path);

        $see = new See();
        $see->setCertificate($pemContent);

        $greenterCompany = (new GreenterCompany())
            ->setRuc($company->ruc)
            ->setRazonSocial($company->razon_social)
            ->setNombreComercial($company->nombre_comercial ?: $company->razon_social)
            ->setAddress((new Address())
                ->setUbigueo($company->ubigeo)
                ->setDepartamento('LIMA')
                ->setProvincia('LIMA')
                ->setDistrito('LIMA')
                ->setDireccion($company->direccion));

        $client = (new Client())
            ->setTipoDoc($payload['customer']['doc_type'])
            ->setNumDoc($payload['customer']['doc_number'])
            ->setRznSocial($payload['customer']['name']);

        $details = [];
        $mtoOperGravadas = 0.0;
        $mtoOperExoneradas = 0.0;
        $mtoOperInafectas = 0.0;

        foreach ($payload['items'] as $line) {
            $base = round($line['line_total'] - $line['igv_amount'], 2);
            if ($line['igv_type'] === '10') {
                $mtoOperGravadas += $base;
            } elseif ($line['igv_type'] === '20') {
                $mtoOperExoneradas += $base;
            } else {
                $mtoOperInafectas += $base;
            }

            $details[] = (new SaleDetail())
                ->setUnidad($line['unit_code'])
                ->setDescripcion($line['description'])
                ->setCantidad((float) $line['quantity'])
                ->setMtoValorUnitario((float) $line['unit_value'])
                ->setMtoValorVenta($base)
                ->setMtoBaseIgv($base)
                ->setPorcentajeIgv($line['igv_type'] === '10' ? 18.00 : 0.00)
                ->setIgv((float) $line['igv_amount'])
                ->setTipAfeIgv($line['igv_type'])
                ->setTotalImpuestos((float) $line['igv_amount'])
                ->setMtoPrecioUnitario((float) $line['unit_price']);
        }

        if ($payload['doc_type'] === '07') {
            $doc = (new GreenterNote())
                ->setUblVersion('2.1')
                ->setTipoDoc('07')
                ->setSerie($payload['series'])
                ->setCorrelativo((string) $payload['number'])
                ->setFechaEmision(new DateTime($payload['issue_date']))
                ->setTipDocAfectado($payload['related_doc_type'])
                ->setNumDocfectado($payload['related_series_number'])
                ->setCodMotivo($payload['credit_note_reason_code'])
                ->setDesMotivo($payload['credit_note_reason_desc'])
                ->setTipoMoneda('PEN')
                ->setCompany($greenterCompany)
                ->setClient($client);
        } else {
            $doc = (new GreenterInvoice())
                ->setUblVersion('2.1')
                ->setTipoOperacion($payload['operation_type'])
                ->setTipoDoc($payload['doc_type'])
                ->setSerie($payload['series'])
                ->setCorrelativo((string) $payload['number'])
                ->setFechaEmision(new DateTime($payload['issue_date']))
                ->setFormaPago(new FormaPagoContado())
                ->setTipoMoneda('PEN')
                ->setCompany($greenterCompany)
                ->setClient($client);

            if (!empty($payload['detraction'])) {
                $doc->setDetraccion((new Detraction())
                    ->setCodBienDetraccion($payload['detraction']['code'])
                    ->setCodMedioPago('001')
                    ->setCtaBanco($payload['detraction']['account'])
                    ->setPercent((float) $payload['detraction']['percent'])
                    ->setMount((float) $payload['detraction']['amount']));
            }
        }

        if ($mtoOperGravadas > 0) {
            $doc->setMtoOperGravadas(round($mtoOperGravadas, 2));
        }
        if ($mtoOperExoneradas > 0) {
            $doc->setMtoOperExoneradas(round($mtoOperExoneradas, 2));
        }
        if ($mtoOperInafectas > 0) {
            $doc->setMtoOperInafectas(round($mtoOperInafectas, 2));
        }

        $doc->setMtoIGV((float) $payload['igv'])
            ->setTotalImpuestos((float) $payload['igv'])
            ->setValorVenta(round($payload['subtotal'], 2))
            ->setSubTotal((float) $payload['total'])
            ->setMtoImpVenta((float) $payload['total'])
            ->setDetails($details)
            ->setLegends([
                (new Legend())
                    ->setCode('1000')
                    ->setValue('SON ' . number_format((float) $payload['total'], 2, '.', '') . ' SOLES'),
            ]);

        $xmlSigned = $see->getXmlSigned($doc);
        $hashCpe = (new XmlUtils())->getHashSign($xmlSigned) ?? '';

        $qrPayload = implode('|', [
            $company->ruc,
            $payload['doc_type'],
            $payload['series'],
            $payload['number'],
            number_format((float) $payload['igv'], 2, '.', ''),
            number_format((float) $payload['total'], 2, '.', ''),
            $payload['issue_date'],
            $payload['customer']['doc_type'],
            $payload['customer']['doc_number'],
            $hashCpe,
        ]);

        return new SunatBuildResult($xmlSigned, $hashCpe, $qrPayload);
    }

    public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
    {
        try {
            $endpoint = $company->sunat_env === 'prod'
                ? SunatEndpoints::FE_PRODUCCION
                : SunatEndpoints::FE_BETA;

            $soap = new SoapClient();
            $soap->setService($endpoint);
            $soap->setCredentials($company->ruc . $company->sunat_sol_user, (string) $company->sunat_sol_pass_enc);

            $sender = new BillSender();
            $sender->setClient($soap);
            $result = $sender->send($xmlFileNameWithoutExt, $xmlContent);

            if (!$result->isSuccess()) {
                $error = $result->getError();
                $code = (string) ($error?->getCode() ?? 'SOAP');
                $msg = (string) ($error?->getMessage() ?? 'Error de conexión con SUNAT');
                return new SunatSendResult(
                    $this->classifier->classifyErrorCode($code),
                    $code,
                    $this->classifier->formatFriendlyMessage($code, $msg)
                );
            }

            $cdr = $result->getCdrResponse();
            $cdrCode = (string) $cdr->getCode();
            $outcome = $cdrCode === '0' ? SunatSendOutcome::Accepted : SunatSendOutcome::AcceptedWithObs;

            return new SunatSendResult($outcome, $cdrCode, $cdr->getDescription(), $result->getCdrZip());
        } catch (Throwable $e) {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', $e->getMessage());
        }
    }

    public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
    {
        if ($company->sunat_env !== 'prod') {
            return new SunatSendResult(
                SunatSendOutcome::TransientFailure,
                'BETA',
                'La consulta CDR (billConsultService) solo está habilitada en SUNAT Producción.'
            );
        }

        try {
            $soap = new SoapClient(SunatEndpoints::FE_CONSULTA_CDR . '?wsdl');
            $soap->setCredentials($company->ruc . $company->sunat_sol_user, (string) $company->sunat_sol_pass_enc);

            $service = new ConsultCdrService();
            $service->setClient($soap);
            $result = $service->getStatusCdr($company->ruc, $docType, $series, $number);

            if (!$result->isSuccess()) {
                $error = $result->getError();
                return new SunatSendResult(
                    SunatSendOutcome::TransientFailure,
                    (string) ($error?->getCode() ?? 'CDR'),
                    (string) ($error?->getMessage() ?? 'No se pudo consultar el CDR')
                );
            }

            $cdr = $result->getCdrResponse();
            $cdrCode = (string) $cdr->getCode();
            $outcome = $cdrCode === '0' ? SunatSendOutcome::Accepted : SunatSendOutcome::AcceptedWithObs;

            return new SunatSendResult($outcome, $cdrCode, $cdr->getDescription(), $result->getCdrZip());
        } catch (Throwable $e) {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', $e->getMessage());
        }
    }
}
```
Bind `SunatGatewayInterface::class` -> `GreenterSunatGateway::class` in `AppServiceProvider`.

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Unit/SunatGateway/GreenterSunatGatewayTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/SunatGateway/ app/Providers/AppServiceProvider.php tests/Unit/SunatGateway/
git commit -m "feat(sunat-gateway): add Greenter UBL signing, SOAP sending, CDR consultation, and error classifier"
```

---

### Task 7: Motor `BillingCore` (Validaciones, Cálculos, Correlativos y Emisión Síncrona)

**Files:**
- Create: `app/Modules/BillingCore/DTOs/InvoiceLineDto.php`
- Create: `app/Modules/BillingCore/DTOs/InvoiceInputDto.php`
- Create: `app/Modules/BillingCore/DTOs/TaxCalculationResult.php`
- Create: `app/Modules/BillingCore/Services/TaxCalculator.php`
- Create: `app/Modules/BillingCore/Services/IssueInvoiceAction.php`
- Create: `app/Jobs/SendInvoiceToSunatJob.php` (esqueleto mínimo para que `IssueInvoiceAction` lo despache; lógica completa de reintentos en Task 8)
- Create: `app/Http/Controllers/Billing/InvoiceController.php`
- Create: `app/Http/Controllers/Billing/CreditNoteController.php`
- Modify: `routes/web.php`
- Test: `tests/Unit/BillingCore/TaxCalculatorTest.php`
- Test: `tests/Feature/Billing/IssueInvoiceTest.php`

**Interfaces:**
- Consumes: `SunatGatewayInterface`, `Company`, `Series`, `Customer`, `Quotation`, `ServiceOrder`, `Invoice`, `InvoiceItem`.
- Produces:
  - `TaxCalculator::calculate(string $docType, array $lines, ?string $ctaDetraccion): TaxCalculationResult`
  - `IssueInvoiceAction::execute(Company $company, InvoiceInputDto $input): Invoice`
  - Endpoints `POST /invoices`, `POST /invoices/{invoice}/credit-notes`.

- [ ] **Step 1: Escribir tests unitarios de `TaxCalculator` y tests de emisión síncrona en `IssueInvoiceTest`**

Create `tests/Unit/BillingCore/TaxCalculatorTest.php`:
```php
<?php

use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\TaxCalculator;

test('activates 12 percent detraction 020 only for factura with eligible service above 700.00', function () {
    $calc = new TaxCalculator();

    $exact700 = $calc->calculate('01', [
        new InvoiceLineDto(null, 'ZZ', 'Mantenimiento PC', 1, 700.00, '10', true, '020'),
    ], '00-000-123456');

    expect($exact700->operationType)->toBe('0101')
        ->and($exact700->detractionAmount)->toBeNull();

    $above700 = $calc->calculate('01', [
        new InvoiceLineDto(null, 'ZZ', 'Mantenimiento Servidor', 1, 700.01, '10', true, '020'),
    ], '00-000-123456');

    expect($above700->operationType)->toBe('1001')
        ->and($above700->detractionCode)->toBe('020')
        ->and($above700->detractionPercent)->toBe(12.00)
        ->and($above700->detractionAmount)->toBe(84.00);

    $boletaAbove700 = $calc->calculate('03', [
        new InvoiceLineDto(null, 'ZZ', 'Mantenimiento Servidor', 1, 800.00, '10', true, '020'),
    ], '00-000-123456');

    expect($boletaAbove700->operationType)->toBe('0101');
});
```

Create `tests/Feature/Billing/IssueInvoiceTest.php`:
```php
<?php

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Series;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    app()->instance(SunatGatewayInterface::class, new class implements SunatGatewayInterface {
        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<Invoice>signed</Invoice>', 'HASH123', "{$company->ruc}|{$payload['doc_type']}|{$payload['series']}|{$payload['number']}|HASH123");
        }
        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
    });
});

test('synchronous issuance assigns sequential correlative, saves XML, sets deadline, and dispatches job', function () {
    $company = Company::factory()->create(['cta_detraccion' => '00-000-999']);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $customer->id,
        'items' => [
            [
                'unit_code' => 'ZZ',
                'description' => 'Servicio mantenimiento preventivo',
                'quantity' => 1,
                'unit_price' => 1000.00,
                'igv_type' => '10',
                'is_detraction_eligible' => true,
                'detraction_code' => '020',
            ],
        ],
    ])->assertRedirect();

    $invoice = Invoice::firstOrFail();
    expect($invoice->series)->toBe('F001')
        ->and($invoice->number)->toBe(1)
        ->and($invoice->sunat_status)->toBe('pending_send')
        ->and($invoice->operation_type)->toBe('1001')
        ->and((float) $invoice->detraction_amount)->toBe(120.00);

    Storage::disk('local')->assertExists($invoice->xml_path);
    Queue::assertPushed(SendInvoiceToSunatJob::class);
});

test('boleta above 700 rejects generic doc_type 0', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '03', 'prefix' => 'B001', 'current_number' => 0]);
    $genericCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $genericCustomer->id,
        'items' => [
            ['unit_code' => 'NIU', 'description' => 'Monitor 27', 'quantity' => 1, 'unit_price' => 700.01, 'igv_type' => '10', 'is_detraction_eligible' => false],
        ],
    ])->assertSessionHasErrors('customer_id');
});

test('credit note cannot be emitted while parent invoice is pending_send', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 1]);
    Series::create(['company_id' => $company->id, 'doc_type' => '07', 'prefix' => 'FC01', 'current_number' => 0]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $parent = Invoice::create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '01', 'series' => 'F001', 'number' => 1,
        'issue_date' => '2026-12-01', 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'pending_send', 'public_token' => 'tok1',
    ]);

    $this->actingAs($user)->post("/invoices/{$parent->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'ANULACION DE LA OPERACION',
    ])->assertSessionHasErrors('related_invoice_id');
});
```

- [ ] **Step 2: Ejecutar tests para verificar que fallan**

Run: `php artisan test tests/Unit/BillingCore/TaxCalculatorTest.php tests/Feature/Billing/IssueInvoiceTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `BillingCore` DTOs, `TaxCalculator`, `IssueInvoiceAction`, `InvoiceController` y `CreditNoteController`**

Create `app/Modules/BillingCore/DTOs/InvoiceLineDto.php`:
```php
<?php

namespace App\Modules\BillingCore\DTOs;

readonly class InvoiceLineDto
{
    public function __construct(
        public ?int $itemId,
        public string $unitCode,
        public string $description,
        public float $quantity,
        public float $unitPrice,
        public string $igvType,
        public bool $isDetractionEligible = false,
        public ?string $detractionCode = null,
    ) {}
}
```

Create `app/Modules/BillingCore/DTOs/InvoiceInputDto.php`:
```php
<?php

namespace App\Modules\BillingCore\DTOs;

readonly class InvoiceInputDto
{
    /** @param InvoiceLineDto[] $items */
    public function __construct(
        public string $docType,
        public int $customerId,
        public array $items,
        public ?int $quotationId = null,
        public ?int $serviceOrderId = null,
        public ?int $relatedInvoiceId = null,
        public ?string $creditNoteReasonCode = null,
        public ?string $creditNoteReasonDesc = null,
    ) {}
}
```

Create `app/Modules/BillingCore/DTOs/TaxCalculationResult.php`:
```php
<?php

namespace App\Modules\BillingCore\DTOs;

readonly class TaxCalculationResult
{
    public function __construct(
        public float $subtotal,
        public float $igv,
        public float $total,
        public string $operationType,
        public ?string $detractionCode,
        public ?float $detractionPercent,
        public ?float $detractionAmount,
        public ?string $detractionAccount,
        public array $computedLines,
    ) {}
}
```

Create `app/Modules/BillingCore/Services/TaxCalculator.php`:
```php
<?php

namespace App\Modules\BillingCore\Services;

use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\DTOs\TaxCalculationResult;

class TaxCalculator
{
    /** @param InvoiceLineDto[] $lines */
    public function calculate(string $docType, array $lines, ?string $ctaDetraccion): TaxCalculationResult
    {
        $subtotal = 0.0;
        $igv = 0.0;
        $total = 0.0;
        $hasDetractionEligible = false;
        $detractionCode = '020';
        $computedLines = [];

        foreach ($lines as $line) {
            $lineTotal = round($line->quantity * $line->unitPrice, 2, PHP_ROUND_HALF_UP);
            if ($line->igvType === '10') {
                $lineBase = round($lineTotal / 1.18, 2, PHP_ROUND_HALF_UP);
                $lineIgv = round($lineTotal - $lineBase, 2, PHP_ROUND_HALF_UP);
                $unitValue = round($line->unitPrice / 1.18, 4, PHP_ROUND_HALF_UP);
            } else {
                $lineBase = $lineTotal;
                $lineIgv = 0.00;
                $unitValue = round($line->unitPrice, 4, PHP_ROUND_HALF_UP);
            }

            $subtotal = round($subtotal + $lineBase, 2, PHP_ROUND_HALF_UP);
            $igv = round($igv + $lineIgv, 2, PHP_ROUND_HALF_UP);
            $total = round($total + $lineTotal, 2, PHP_ROUND_HALF_UP);

            if ($line->isDetractionEligible) {
                $hasDetractionEligible = true;
                $detractionCode = $line->detractionCode ?: '020';
            }

            $computedLines[] = [
                'item_id' => $line->itemId,
                'unit_code' => $line->unitCode,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_value' => $unitValue,
                'unit_price' => $line->unitPrice,
                'igv_type' => $line->igvType,
                'igv_amount' => $lineIgv,
                'line_total' => $lineTotal,
                'is_detraction_eligible' => $line->isDetractionEligible,
                'detraction_code' => $line->detractionCode,
            ];
        }

        $appliesDetraction = $docType === '01' && $hasDetractionEligible && $total > 700.00;

        return new TaxCalculationResult(
            subtotal: $subtotal,
            igv: $igv,
            total: $total,
            operationType: $appliesDetraction ? '1001' : '0101',
            detractionCode: $appliesDetraction ? $detractionCode : null,
            detractionPercent: $appliesDetraction ? 12.00 : null,
            detractionAmount: $appliesDetraction ? round($total * 0.12, 2, PHP_ROUND_HALF_UP) : null,
            detractionAccount: $appliesDetraction ? $ctaDetraccion : null,
            computedLines: $computedLines,
        );
    }
}
```

Create `app/Modules/BillingCore/Services/IssueInvoiceAction.php`:
```php
<?php

namespace App\Modules\BillingCore\Services;

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Series;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueInvoiceAction
{
    public function __construct(
        private TaxCalculator $calculator,
        private SunatGatewayInterface $gateway,
    ) {}

    public function execute(Company $company, InvoiceInputDto $input): Invoice
    {
        $customer = Customer::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($input->customerId);

        if ($input->docType === '01' && $customer->doc_type !== '6') {
            throw ValidationException::withMessages(['customer_id' => 'La Factura requiere un cliente con RUC (tipo 6).']);
        }

        $calc = $this->calculator->calculate($input->docType, $input->items, $company->cta_detraccion);

        if ($input->docType === '03' && $calc->total > 700.00 && $customer->doc_type === '0') {
            throw ValidationException::withMessages(['customer_id' => 'Para Boletas mayores a S/ 700.00 el cliente debe tener DNI, RUC u otro documento.']);
        }

        if ($calc->operationType === '1001' && empty($company->cta_detraccion)) {
            throw ValidationException::withMessages(['cta_detraccion' => 'Configura tu cuenta de detracciones del Banco de la Nación antes de emitir facturas sujetas a detracción.']);
        }

        $relatedInvoice = null;
        $targetSeriesPrefix = match ($input->docType) {
            '01' => 'F001',
            '03' => 'B001',
            '07' => null,
        };

        if ($input->docType === '07') {
            $relatedInvoice = Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail($input->relatedInvoiceId);

            if (!in_array($relatedInvoice->sunat_status, ['accepted', 'accepted_with_obs'], true)) {
                throw ValidationException::withMessages([
                    'related_invoice_id' => 'Solo puedes emitir Nota de Crédito cuando SUNAT haya aceptado el comprobante original.',
                ]);
            }

            $targetSeriesPrefix = $relatedInvoice->doc_type === '01' ? 'FC01' : 'BC01';
        }

        $invoice = DB::transaction(function () use ($company, $customer, $input, $calc, $relatedInvoice, $targetSeriesPrefix) {
            $series = Series::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('prefix', $targetSeriesPrefix)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $nextNumber = $series->current_number + 1;
            $series->update(['current_number' => $nextNumber]);

            $now = now();
            $issueDate = $now->toDateString();
            $deadlineDays = ($input->docType === '03' || ($relatedInvoice && $relatedInvoice->doc_type === '03')) ? 7 : 3;
            $deadlineAt = $now->copy()->addDays($deadlineDays)->endOfDay();

            $buildResult = $this->gateway->buildAndSign($company, [
                'doc_type' => $input->docType,
                'series' => $series->prefix,
                'number' => $nextNumber,
                'issue_date' => $issueDate,
                'operation_type' => $calc->operationType,
                'subtotal' => $calc->subtotal,
                'igv' => $calc->igv,
                'total' => $calc->total,
                'detraction' => $calc->operationType === '1001' ? [
                    'code' => $calc->detractionCode,
                    'percent' => $calc->detractionPercent,
                    'amount' => $calc->detractionAmount,
                    'account' => $calc->detractionAccount,
                ] : null,
                'related_doc_type' => $relatedInvoice?->doc_type,
                'related_series_number' => $relatedInvoice ? "{$relatedInvoice->series}-{$relatedInvoice->number}" : null,
                'credit_note_reason_code' => $input->creditNoteReasonCode,
                'credit_note_reason_desc' => $input->creditNoteReasonDesc,
                'customer' => [
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'name' => $customer->name,
                ],
                'items' => $calc->computedLines,
            ]);

            $xmlPath = sprintf(
                'cpe/%d/%s/%s/%s-%s-%s-%d.xml',
                $company->id,
                $now->format('Y'),
                $now->format('m'),
                $company->ruc,
                $input->docType,
                $series->prefix,
                $nextNumber
            );
            Storage::disk('local')->put($xmlPath, $buildResult->xmlContent);

            $invoice = Invoice::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'customer_id' => $customer->id,
                'quotation_id' => $input->quotationId,
                'service_order_id' => $input->serviceOrderId,
                'doc_type' => $input->docType,
                'series' => $series->prefix,
                'number' => $nextNumber,
                'issue_date' => $issueDate,
                'issued_at' => $now,
                'sunat_deadline_at' => $deadlineAt,
                'currency' => 'PEN',
                'operation_type' => $calc->operationType,
                'detraction_code' => $calc->detractionCode,
                'detraction_percent' => $calc->detractionPercent,
                'detraction_amount' => $calc->detractionAmount,
                'detraction_account' => $calc->detractionAccount,
                'related_invoice_id' => $relatedInvoice?->id,
                'credit_note_reason_code' => $input->creditNoteReasonCode,
                'credit_note_reason_desc' => $input->creditNoteReasonDesc,
                'subtotal' => $calc->subtotal,
                'igv' => $calc->igv,
                'total' => $calc->total,
                'hash_cpe' => $buildResult->hashCpe,
                'qr_payload' => $buildResult->qrPayload,
                'xml_path' => $xmlPath,
                'sunat_status' => 'pending_send',
                'next_retry_at' => $now,
                'public_token' => Str::random(48),
            ]);

            $invoice->items()->createMany($calc->computedLines);

            if ($input->quotationId) {
                Quotation::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('id', $input->quotationId)
                    ->update(['status' => 'invoiced']);
            }

            return $invoice;
        });

        SendInvoiceToSunatJob::dispatch($invoice->id);

        return $invoice;
    }
}
```

Create `app/Http/Controllers/Billing/InvoiceController.php`, `app/Http/Controllers/Billing/CreditNoteController.php`, stub `app/Jobs/SendInvoiceToSunatJob.php`, and register routes in `routes/web.php`:
```php
// app/Http/Controllers/Billing/InvoiceController.php
<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Invoices/Index', [
            'invoices' => Invoice::with('customer')->latest('id')->get(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Invoices/Create', [
            'customers' => Customer::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'prefill' => $request->session()->get('prefill'),
        ]);
    }

    public function store(Request $request, IssueInvoiceAction $action): RedirectResponse
    {
        $company = $request->user()->company;
        $validated = $request->validate([
            'doc_type' => ['required', 'in:01,03'],
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'quotation_id' => ['nullable', Rule::exists('quotations', 'id')->where('company_id', $company->id)],
            'service_order_id' => ['nullable', Rule::exists('service_orders', 'id')->where('company_id', $company->id)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $company->id)],
            'items.*.unit_code' => ['required', 'in:NIU,ZZ'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.igv_type' => ['required', 'in:10,20,30'],
            'items.*.is_detraction_eligible' => ['boolean'],
            'items.*.detraction_code' => ['nullable', 'string', 'max:4'],
        ]);

        $lines = array_map(fn ($row) => new InvoiceLineDto(
            itemId: $row['item_id'] ?? null,
            unitCode: $row['unit_code'],
            description: $row['description'],
            quantity: (float) $row['quantity'],
            unitPrice: (float) $row['unit_price'],
            igvType: $row['igv_type'],
            isDetractionEligible: (bool) ($row['is_detraction_eligible'] ?? false),
            detractionCode: $row['detraction_code'] ?? null,
        ), $validated['items']);

        $invoice = $action->execute($company, new InvoiceInputDto(
            docType: $validated['doc_type'],
            customerId: (int) $validated['customer_id'],
            items: $lines,
            quotationId: $validated['quotation_id'] ?? null,
            serviceOrderId: $validated['service_order_id'] ?? null,
        ));

        return redirect("/invoices/{$invoice->id}")->with('success', 'Comprobante emitido.');
    }

    public function show(Invoice $invoice): Response
    {
        return Inertia::render('Invoices/Show', [
            'invoice' => $invoice->load(['customer', 'items', 'relatedInvoice']),
        ]);
    }

    public function retry(Invoice $invoice): RedirectResponse
    {
        if (in_array($invoice->sunat_status, ['pending_send', 'pending_cdr_recovery'], true)) {
            $invoice->update(['next_retry_at' => now()]);
            SendInvoiceToSunatJob::dispatch($invoice->id);
        }
        return back();
    }
}

// app/Http/Controllers/Billing/CreditNoteController.php
<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CreditNoteController extends Controller
{
    public function store(Request $request, Invoice $invoice, IssueInvoiceAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', 'in:01,02,03,06,07'],
            'reason_desc' => ['required', 'string', 'max:255'],
        ]);

        $invoice->load('items');
        $lines = $invoice->items->map(fn ($item) => new InvoiceLineDto(
            itemId: $item->item_id,
            unitCode: $item->unit_code,
            description: $item->description,
            quantity: (float) $item->quantity,
            unitPrice: (float) $item->unit_price,
            igvType: $item->igv_type,
            isDetractionEligible: (bool) $item->is_detraction_eligible,
            detractionCode: $item->detraction_code,
        ))->all();

        $creditNote = $action->execute($request->user()->company, new InvoiceInputDto(
            docType: '07',
            customerId: $invoice->customer_id,
            items: $lines,
            relatedInvoiceId: $invoice->id,
            creditNoteReasonCode: $validated['reason_code'],
            creditNoteReasonDesc: $validated['reason_desc'],
        ));

        return redirect("/invoices/{$creditNote->id}")->with('success', 'Nota de Crédito emitida.');
    }
}

// app/Jobs/SendInvoiceToSunatJob.php (stub inicial reemplazado en Task 8)
<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendInvoiceToSunatJob implements ShouldQueue
{
    use Queueable;
    public function __construct(public int $invoiceId) {}
    public function handle(): void {}
}

// routes/web.php (dentro de middleware ['auth', 'company.configured'])
Route::get('/invoices', [InvoiceController::class, 'index']);
Route::get('/invoices/create', [InvoiceController::class, 'create']);
Route::post('/invoices', [InvoiceController::class, 'store']);
Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
Route::post('/invoices/{invoice}/retry', [InvoiceController::class, 'retry']);
Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store']);
```

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Unit/BillingCore/TaxCalculatorTest.php tests/Feature/Billing/IssueInvoiceTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/BillingCore/ app/Jobs/SendInvoiceToSunatJob.php app/Http/Controllers/Billing/ routes/web.php tests/Unit/BillingCore/ tests/Feature/Billing/
git commit -m "feat(billing-core): add tax/detraction rules, transactional numbering, and synchronous XML signing"
```

---

### Task 8: Cola Anti-Caídas `SendInvoiceToSunatJob` y Scheduler de Rescate

**Files:**
- Modify: `app/Jobs/SendInvoiceToSunatJob.php`
- Create: `app/Console/Commands/RescuePendingInvoicesCommand.php`
- Modify: `routes/console.php`, `app/Http/Controllers/Billing/InvoiceController.php` (método `retry`)
- Test: `tests/Feature/Billing/SunatQueueAndRecoveryTest.php`

**Interfaces:**
- Consumes: `Invoice`, `SunatGatewayInterface`, `Storage`.
- Produces:
  - `SendInvoiceToSunatJob::handle(SunatGatewayInterface $gateway): void`
  - `RescuePendingInvoicesCommand` (`invoices:rescue-pending`) programado cada 10 minutos
  - Endpoint `POST /invoices/{invoice}/retry`

- [ ] **Step 1: Escribir tests de caída SUNAT, backoff, recuperación `1033`, rechazo definitivo y rescate scheduler**

Create `tests/Feature/Billing/SunatQueueAndRecoveryTest.php`:
```php
<?php

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makePendingInvoice(Company $company, array $overrides = []): Invoice
{
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);
    $xmlPath = "cpe/{$company->id}/2026/12/{$company->ruc}-01-F001-1.xml";
    Storage::disk('local')->put($xmlPath, '<Invoice>xml</Invoice>');

    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
        'hash_cpe' => 'HASH',
        'qr_payload' => 'QR',
        'xml_path' => $xmlPath,
        'sunat_status' => 'pending_send',
        'retry_count' => 0,
        'next_retry_at' => now(),
        'public_token' => \Illuminate\Support\Str::random(48),
    ], $overrides));
}

test('transient failure schedules backoff retry and marks failed_permanent after deadline', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface {
        public function buildAndSign(Company $c, array $p): SunatBuildResult { throw new \LogicException('unused'); }
        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', 'SUNAT timeout');
        }
        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult { throw new \LogicException('unused'); }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();
    expect($invoice->sunat_status)->toBe('pending_send')
        ->and($invoice->retry_count)->toBe(1)
        ->and($invoice->next_retry_at->gt(now()))->toBeTrue();

    $invoice->update(['sunat_deadline_at' => now()->subMinute()]);
    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    expect($invoice->fresh()->sunat_status)->toBe('failed_permanent');
});

test('error 1033 switches to pending_cdr_recovery and recovers CDR without altering number', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface {
        public int $sendCalls = 0;
        public int $consultCalls = 0;
        public function buildAndSign(Company $c, array $p): SunatBuildResult { throw new \LogicException('unused'); }
        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult {
            $this->sendCalls++;
            return new SunatSendResult(SunatSendOutcome::AlreadyExists1033, '1033', 'Ya registrado');
        }
        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult {
            $this->consultCalls++;
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'La Factura fue aceptada', 'ZIP_BYTES');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();

    expect($gateway->sendCalls)->toBe(1)
        ->and($gateway->consultCalls)->toBe(1)
        ->and($invoice->number)->toBe(1)
        ->and($invoice->sunat_status)->toBe('accepted')
        ->and($invoice->cdr_path)->not->toBeNull();
    Storage::disk('local')->assertExists($invoice->cdr_path);
});

test('definitive rejection stops retries immediately', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface {
        public function buildAndSign(Company $c, array $p): SunatBuildResult { throw new \LogicException('unused'); }
        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult {
            return new SunatSendResult(SunatSendOutcome::Rejected, '2017', 'RUC no habido');
        }
        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult { throw new \LogicException('unused'); }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();

    expect($invoice->sunat_status)->toBe('rejected')
        ->and($invoice->sunat_code)->toBe('2017')
        ->and($invoice->next_retry_at)->toBeNull();
});

test('rescue command requeues due pending_send and stuck sending invoices', function () {
    Storage::fake('local');
    Queue::fake();
    $company = Company::factory()->create();

    $due = makePendingInvoice($company, ['number' => 1, 'sunat_status' => 'pending_send', 'next_retry_at' => now()->subMinute()]);
    $stuck = makePendingInvoice($company, ['number' => 2, 'sunat_status' => 'sending', 'updated_at' => now()->subMinutes(20)]);
    \Illuminate\Support\Facades\DB::table('invoices')->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('invoices:rescue-pending')->assertSuccessful();

    Queue::assertPushed(SendInvoiceToSunatJob::class, 2);
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/Billing/SunatQueueAndRecoveryTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `SendInvoiceToSunatJob`, `RescuePendingInvoicesCommand` y Scheduler**

Create/Replace `app/Jobs/SendInvoiceToSunatJob.php`:
```php
<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

class SendInvoiceToSunatJob implements ShouldQueue
{
    use Queueable;

    private const BACKOFF_MINUTES = [1, 5, 15, 60, 180, 360];

    public function __construct(public int $invoiceId) {}

    public function handle(SunatGatewayInterface $gateway): void
    {
        $invoice = Invoice::withoutGlobalScopes()->with('company')->find($this->invoiceId);
        if (!$invoice || in_array($invoice->sunat_status, ['accepted', 'accepted_with_obs', 'rejected', 'failed_permanent'], true)) {
            return;
        }

        if ($invoice->sunat_status === 'pending_cdr_recovery') {
            $result = $gateway->consultCdr($invoice->company, $invoice->doc_type, $invoice->series, $invoice->number);
            $this->applyOutcome($invoice, $result, isCdrRecovery: true);
            return;
        }

        $claimed = Invoice::withoutGlobalScopes()
            ->where('id', $invoice->id)
            ->where('sunat_status', 'pending_send')
            ->update(['sunat_status' => 'sending', 'updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $xmlContent = Storage::disk('local')->get($invoice->xml_path);
        $baseName = pathinfo($invoice->xml_path, PATHINFO_FILENAME);
        $result = $gateway->sendSignedXml($invoice->company, $baseName, $xmlContent);

        if ($result->outcome === SunatSendOutcome::AlreadyExists1033) {
            $invoice->update([
                'sunat_status' => 'pending_cdr_recovery',
                'sunat_code' => '1033',
                'sunat_message' => $result->message,
            ]);
            $cdrResult = $gateway->consultCdr($invoice->company, $invoice->doc_type, $invoice->series, $invoice->number);
            $this->applyOutcome($invoice, $cdrResult, isCdrRecovery: true);
            return;
        }

        $this->applyOutcome($invoice, $result, isCdrRecovery: false);
    }

    private function applyOutcome(Invoice $invoice, SunatSendResult $result, bool $isCdrRecovery): void
    {
        if (in_array($result->outcome, [SunatSendOutcome::Accepted, SunatSendOutcome::AcceptedWithObs], true)) {
            $cdrPath = null;
            if ($result->cdrZip !== null) {
                $cdrPath = sprintf(
                    'cpe/%d/%s/%s/R-%s-%s-%s-%d.zip',
                    $invoice->company_id,
                    $invoice->issued_at->format('Y'),
                    $invoice->issued_at->format('m'),
                    $invoice->company->ruc,
                    $invoice->doc_type,
                    $invoice->series,
                    $invoice->number
                );
                Storage::disk('local')->put($cdrPath, $result->cdrZip);
            }

            $invoice->update([
                'sunat_status' => $result->outcome->value,
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'cdr_path' => $cdrPath,
                'next_retry_at' => null,
            ]);
            return;
        }

        if ($result->outcome === SunatSendOutcome::Rejected) {
            $invoice->update([
                'sunat_status' => 'rejected',
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'next_retry_at' => null,
            ]);
            return;
        }

        $nextRetryCount = $invoice->retry_count + 1;
        if (now()->gte($invoice->sunat_deadline_at)) {
            $invoice->update([
                'sunat_status' => 'failed_permanent',
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'retry_count' => $nextRetryCount,
                'next_retry_at' => null,
            ]);
            return;
        }

        $minutes = self::BACKOFF_MINUTES[min($nextRetryCount - 1, count(self::BACKOFF_MINUTES) - 1)];
        $invoice->update([
            'sunat_status' => $isCdrRecovery ? 'pending_cdr_recovery' : 'pending_send',
            'sunat_code' => $result->code,
            'sunat_message' => $result->message,
            'retry_count' => $nextRetryCount,
            'next_retry_at' => now()->addMinutes($minutes),
        ]);
    }
}
```

Create `app/Console/Commands/RescuePendingInvoicesCommand.php`:
```php
<?php

namespace App\Console\Commands;

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Invoice;
use Illuminate\Console\Command;

class RescuePendingInvoicesCommand extends Command
{
    protected $signature = 'invoices:rescue-pending';
    protected $description = 'Reencola comprobantes pendientes de envío o rescate CDR cuyo backoff venció.';

    public function handle(): int
    {
        Invoice::withoutGlobalScopes()
            ->where('sunat_status', 'sending')
            ->where('updated_at', '<=', now()->subMinutes(15))
            ->update(['sunat_status' => 'pending_send', 'next_retry_at' => now()]);

        $due = Invoice::withoutGlobalScopes()
            ->whereIn('sunat_status', ['pending_send', 'pending_cdr_recovery'])
            ->where('next_retry_at', '<=', now())
            ->pluck('id');

        foreach ($due as $id) {
            SendInvoiceToSunatJob::dispatch($id);
        }

        return self::SUCCESS;
    }
}
```
Register `Schedule::command('invoices:rescue-pending')->everyTenMinutes();` in `routes/console.php` and add `retry(Invoice $invoice)` on `InvoiceController` to reset `next_retry_at = now()` and dispatch `SendInvoiceToSunatJob`.

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Feature/Billing/SunatQueueAndRecoveryTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/SendInvoiceToSunatJob.php app/Console/Commands/ app/Http/Controllers/Billing/InvoiceController.php routes/console.php routes/web.php tests/Feature/Billing/
git commit -m "feat(sunat-queue): add resilient SUNAT retry worker, 1033 CDR recovery, and scheduler rescue"
```

---

### Task 9: Entrega de Documentos PDF A4 + Portal Público `/p/{public_token}` (`DocumentDelivery`)

**Files:**
- Create: `app/Modules/DocumentDelivery/Services/InvoicePdfGenerator.php`
- Create: `app/Modules/DocumentDelivery/Services/QuotationPdfGenerator.php`
- Create: `resources/views/pdf/invoice.blade.php`
- Create: `resources/views/pdf/quotation.blade.php`
- Create: `app/Http/Controllers/PublicDocumentController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/DocumentDelivery/PublicPortalAndPdfTest.php`

**Interfaces:**
- Consumes: `Invoice`, `Quotation`, `barryvdh/laravel-dompdf`, `chillerlan/php-qrcode`.
- Produces:
  - `InvoicePdfGenerator::render(Invoice $invoice): string` (bytes PDF A4)
  - `QuotationPdfGenerator::render(Quotation $quotation): string`
  - Rutas públicas `/p/{public_token}`, `/p/{public_token}/pdf`, `/p/{public_token}/xml`, `/p/{public_token}/cdr`, `/q/{public_token}/pdf`.

- [ ] **Step 1: Escribir tests de generación PDF A4, portal público y restricción XML/CDR hasta aceptación**

Create `tests/Feature/DocumentDelivery/PublicPortalAndPdfTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('public token downloads A4 PDF even while pending_send, but gates CDR until accepted', function () {
    Storage::fake('local');
    $company = Company::factory()->create(['ruc' => '20600123456', 'razon_social' => 'TECH STORE SAC']);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20100000001']);
    $xmlPath = "cpe/{$company->id}/2026/12/20600123456-01-F001-1.xml";
    Storage::disk('local')->put($xmlPath, '<Invoice>xml</Invoice>');

    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH123',
        'qr_payload' => '20600123456|01|F001|1|18.00|118.00|2026-12-01|6|20100000001|HASH123',
        'xml_path' => $xmlPath,
        'sunat_status' => 'pending_send',
        'public_token' => 'public-token-test-123',
    ]);
    $invoice->items()->create([
        'unit_code' => 'NIU', 'description' => 'SSD NVMe 1TB', 'quantity' => 1,
        'unit_value' => 100.00, 'unit_price' => 118.00, 'igv_type' => '10', 'igv_amount' => 18.00, 'line_total' => 118.00,
    ]);

    $this->get('/p/public-token-test-123/pdf')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->get('/p/public-token-test-123/cdr')->assertNotFound();

    $cdrPath = "cpe/{$company->id}/2026/12/R-20600123456-01-F001-1.zip";
    Storage::disk('local')->put($cdrPath, 'ZIP_CDR');
    $invoice->update(['sunat_status' => 'accepted', 'cdr_path' => $cdrPath]);

    $this->get('/p/public-token-test-123/cdr')->assertOk();
    $this->get('/p/public-token-test-123/xml')->assertOk();
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/DocumentDelivery/PublicPortalAndPdfTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `InvoicePdfGenerator`, `QuotationPdfGenerator`, vistas Blade A4 y `PublicDocumentController`**

Create `app/Modules/DocumentDelivery/Services/InvoicePdfGenerator.php`:
```php
<?php

namespace App\Modules\DocumentDelivery\Services;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class InvoicePdfGenerator
{
    public function render(Invoice $invoice): string
    {
        $invoice->loadMissing(['company', 'customer', 'items', 'relatedInvoice']);
        $qrSvgDataUri = (new QRCode(new QROptions([
            'outputType' => QRCode::OUTPUT_MARKUP_SVG,
            'eccLevel' => QRCode::ECC_M,
            'outputBase64' => true,
        ])))->render($invoice->qr_payload);

        return Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'qrDataUri' => $qrSvgDataUri,
        ])->setPaper('a4')->output();
    }
}
```
Create `resources/views/pdf/invoice.blade.php`, `app/Modules/DocumentDelivery/Services/QuotationPdfGenerator.php`, `resources/views/pdf/quotation.blade.php`, and `app/Http/Controllers/PublicDocumentController.php`:
```html
{{-- resources/views/pdf/invoice.blade.php --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; }
  .header { width: 100%; margin-bottom: 16px; }
  .box { border: 1px solid #1f2937; padding: 10px; text-align: center; }
  table.items { width: 100%; border-collapse: collapse; margin-top: 12px; }
  table.items th, table.items td { border: 1px solid #d1d5db; padding: 6px; }
  .detraction { margin-top: 10px; padding: 8px; border: 1px solid #b45309; background: #fffbeb; }
</style>
</head>
<body>
  <table class="header">
    <tr>
      <td width="62%">
        <strong>{{ $invoice->company->razon_social }}</strong><br>
        {{ $invoice->company->direccion }}
      </td>
      <td width="38%" class="box">
        <strong>RUC: {{ $invoice->company->ruc }}</strong><br>
        <strong>{{ match($invoice->doc_type) { '01' => 'FACTURA ELECTRÓNICA', '03' => 'BOLETA DE VENTA ELECTRÓNICA', '07' => 'NOTA DE CRÉDITO ELECTRÓNICA' } }}</strong><br>
        {{ $invoice->series }}-{{ str_pad((string)$invoice->number, 8, '0', STR_PAD_LEFT) }}
      </td>
    </tr>
  </table>

  <div>
    <strong>Cliente:</strong> {{ $invoice->customer->name }} ({{ $invoice->customer->doc_number }})<br>
    <strong>Fecha Emisión:</strong> {{ $invoice->issue_date->format('d/m/Y') }} | <strong>Moneda:</strong> SOLES (PEN)
  </div>

  <table class="items">
    <thead>
      <tr><th>Cant.</th><th>Und.</th><th>Descripción</th><th>P. Unit</th><th>Importe</th></tr>
    </thead>
    <tbody>
      @foreach($invoice->items as $item)
      <tr>
        <td>{{ number_format($item->quantity, 2) }}</td>
        <td>{{ $item->unit_code }}</td>
        <td>{{ $item->description }}</td>
        <td>{{ number_format($item->unit_price, 2) }}</td>
        <td>{{ number_format($item->line_total, 2) }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>

  <p style="text-align:right">
    <strong>Op. Gravada/Base:</strong> S/ {{ number_format($invoice->subtotal, 2) }}<br>
    <strong>IGV (18%):</strong> S/ {{ number_format($invoice->igv, 2) }}<br>
    <strong>TOTAL:</strong> S/ {{ number_format($invoice->total, 2) }}
  </p>

  @if($invoice->operation_type === '1001')
  <div class="detraction">
    <strong>OPERACIÓN SUJETA AL SPOT (DETRACCIÓN)</strong><br>
    Bien/Servicio Cód.: {{ $invoice->detraction_code }} ({{ $invoice->detraction_percent }}%) — Monto: S/ {{ number_format($invoice->detraction_amount, 2) }}<br>
    Cuenta Banco de la Nación: <strong>{{ $invoice->detraction_account }}</strong>
  </div>
  @endif

  <table style="margin-top:16px; width:100%;">
    <tr>
      <td width="110"><img src="{{ $qrDataUri }}" width="96" height="96" alt="QR SUNAT"></td>
      <td>
        Representación impresa del comprobante electrónico.<br>
        Hash CPE: <code>{{ $invoice->hash_cpe }}</code>
      </td>
    </tr>
  </table>
</body>
</html>
```

```php
// app/Modules/DocumentDelivery/Services/QuotationPdfGenerator.php
<?php

namespace App\Modules\DocumentDelivery\Services;

use App\Models\Quotation;
use Barryvdh\DomPDF\Facade\Pdf;

class QuotationPdfGenerator
{
    public function render(Quotation $quotation): string
    {
        $quotation->loadMissing(['company', 'customer', 'items']);
        return Pdf::loadView('pdf.quotation', ['quotation' => $quotation])->setPaper('a4')->output();
    }
}

// app/Http/Controllers/PublicDocumentController.php
<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Quotation;
use App\Modules\DocumentDelivery\Services\InvoicePdfGenerator;
use App\Modules\DocumentDelivery\Services\QuotationPdfGenerator;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicDocumentController extends Controller
{
    public function showInvoice(string $token): Response
    {
        $invoice = Invoice::withoutGlobalScopes()->with(['company', 'customer', 'items'])
            ->where('public_token', $token)->firstOrFail();

        return Inertia::render('Public/InvoiceView', [
            'invoice' => $invoice,
            'cdrReady' => !empty($invoice->cdr_path) && Storage::disk('local')->exists($invoice->cdr_path),
        ]);
    }

    public function downloadInvoicePdf(string $token, InvoicePdfGenerator $pdf): HttpResponse
    {
        $invoice = Invoice::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        $filename = "{$invoice->company->ruc}-{$invoice->series}-{$invoice->number}.pdf";
        return response($pdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }

    public function downloadInvoiceXml(string $token): StreamedResponse
    {
        $invoice = Invoice::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        abort_unless(Storage::disk('local')->exists($invoice->xml_path), 404);
        return Storage::disk('local')->download($invoice->xml_path);
    }

    public function downloadInvoiceCdr(string $token): StreamedResponse
    {
        $invoice = Invoice::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        abort_unless(!empty($invoice->cdr_path) && Storage::disk('local')->exists($invoice->cdr_path), 404);
        return Storage::disk('local')->download($invoice->cdr_path);
    }

    public function downloadQuotationPdf(string $token, QuotationPdfGenerator $pdf): HttpResponse
    {
        $quotation = Quotation::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        return response($pdf->render($quotation), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$quotation->code}.pdf\"",
        ]);
    }
}

// routes/web.php (rutas públicas sin auth)
Route::get('/p/{token}', [PublicDocumentController::class, 'showInvoice']);
Route::get('/p/{token}/pdf', [PublicDocumentController::class, 'downloadInvoicePdf']);
Route::get('/p/{token}/xml', [PublicDocumentController::class, 'downloadInvoiceXml']);
Route::get('/p/{token}/cdr', [PublicDocumentController::class, 'downloadInvoiceCdr']);
Route::get('/q/{token}/pdf', [PublicDocumentController::class, 'downloadQuotationPdf']);
```
Create `resources/views/pdf/quotation.blade.php` reutilizando la misma tabla limpia sin QR ni bloque de detracción SUNAT.

- [ ] **Step 4: Ejecutar tests**

Run: `php artisan test tests/Feature/DocumentDelivery/PublicPortalAndPdfTest.php`
Expected: `PASS`.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/DocumentDelivery/ app/Http/Controllers/PublicDocumentController.php resources/views/pdf/ routes/web.php tests/Feature/DocumentDelivery/
git commit -m "feat(delivery): add on-demand A4 PDF with SUNAT QR and tokenized public portal"
```

---

### Task 10: Interfaz Móvil/PC PWA (`React + Inertia + Tailwind`) y Smoke Test `SUNAT BETA`

**Files:**
- Create: `app/Http/Controllers/DashboardController.php`
- Create: `public/manifest.webmanifest`, `public/sw.js`
- Create: `resources/js/layouts/AppLayout.tsx`, `resources/js/components/SunatStatusBadge.tsx`, `resources/js/components/CustomerLookupField.tsx`
- Create: `resources/js/pages/Dashboard.tsx`, `resources/js/pages/Invoices/Index.tsx`, `resources/js/pages/Invoices/Create.tsx`, `resources/js/pages/Invoices/Show.tsx`, `resources/js/pages/Public/InvoiceView.tsx`, `resources/js/pages/Quotations/Index.tsx`, `resources/js/pages/Quotations/Create.tsx`, `resources/js/pages/ServiceOrders/Index.tsx`, `resources/js/pages/ServiceOrders/Form.tsx`, `resources/js/pages/Customers/Index.tsx`, `resources/js/pages/Items/Index.tsx`, `resources/js/pages/Settings/Company.tsx`
- Modify: `resources/views/app.blade.php`, `routes/web.php`
- Test: `tests/Feature/UI/InertiaPagesTest.php`
- Test: `tests/Feature/SunatBetaSmokeTest.php` (`@group sunat-beta`)

**Interfaces:**
- Consumes: Todos los endpoints Inertia/JSON definidos en Tasks 3–9.
- Produces: PWA instalable móvil/PC completa, wizard de emisión rápida con botón `wa.me` inmediato y test de humo opcional contra `SUNAT FE_BETA`.

- [ ] **Step 1: Escribir tests Inertia para dashboard y pantallas principales**

Create `tests/Feature/UI/InertiaPagesTest.php`:
```php
<?php

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('dashboard renders sunat traffic light counters for configured company', function () {
    $company = Company::factory()->create([
        'cdt_pem_path' => 'tenants/1/cert.pem',
        'sunat_sol_user' => 'MODDATOS',
    ]);
    $user = User::factory()->create(['company_id' => $company->id]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('counters.pending_send')
            ->has('counters.alert_over_48h')
            ->has('counters.rejected')
        );
});
```

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `php artisan test tests/Feature/UI/InertiaPagesTest.php`
Expected: FAIL.

- [ ] **Step 3: Implementar `DashboardController`, PWA manifest, layout móvil/PC, componentes clave y smoke test BETA**

Create `app/Http/Controllers/DashboardController.php` and register `Route::get('/dashboard', DashboardController::class)`:
```php
// app/Http/Controllers/DashboardController.php
<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $company = $request->user()->company;

        return Inertia::render('Dashboard', [
            'counters' => [
                'pending_send' => Invoice::whereIn('sunat_status', ['pending_send', 'sending', 'pending_cdr_recovery'])->count(),
                'alert_over_48h' => Invoice::whereIn('sunat_status', ['pending_send', 'pending_cdr_recovery'])
                    ->where('issued_at', '<=', now()->subHours(48))->count(),
                'rejected' => Invoice::whereIn('sunat_status', ['rejected', 'failed_permanent'])->count(),
            ],
            'cdtExpiringSoon' => $company->cdt_expires_at && $company->cdt_expires_at->lte(now()->addDays(30)),
            'cdtExpiresAt' => $company->cdt_expires_at?->toDateString(),
            'recentInvoices' => Invoice::with('customer')->latest('id')->limit(15)->get(),
        ]);
    }
}
```

Create `public/manifest.webmanifest` and `public/sw.js`:
```json
{
  "name": "Facturación Tech Perú",
  "short_name": "FacturaTech",
  "start_url": "/dashboard",
  "display": "standalone",
  "background_color": "#ffffff",
  "theme_color": "#0f172a"
}
```
```js
// public/sw.js
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
```
In `resources/views/app.blade.php`, add inside `<head>` and before `</body>`:
```html
<link rel="manifest" href="/manifest.webmanifest">
<script>if ('serviceWorker' in navigator) { navigator.serviceWorker.register('/sw.js'); }</script>
```

Create `resources/js/components/SunatStatusBadge.tsx` and `resources/js/layouts/AppLayout.tsx`:
```tsx
// resources/js/components/SunatStatusBadge.tsx
export function SunatStatusBadge({ status }: { status: string }) {
  const map: Record<string, { label: string; cls: string }> = {
    accepted: { label: 'Aceptado SUNAT', cls: 'bg-emerald-100 text-emerald-800' },
    accepted_with_obs: { label: 'Aceptado (Obs.)', cls: 'bg-emerald-100 text-emerald-800' },
    pending_send: { label: 'Emitido (en cola SUNAT)', cls: 'bg-amber-100 text-amber-800' },
    sending: { label: 'Enviando a SUNAT', cls: 'bg-amber-100 text-amber-800' },
    pending_cdr_recovery: { label: 'Recuperando CDR', cls: 'bg-amber-100 text-amber-800' },
    rejected: { label: 'Requiere corrección', cls: 'bg-red-100 text-red-800' },
    failed_permanent: { label: 'Plazo vencido', cls: 'bg-red-100 text-red-800' },
  };
  const cfg = map[status] ?? { label: status, cls: 'bg-slate-100 text-slate-800' };
  return <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${cfg.cls}`}>{cfg.label}</span>;
}
```
```tsx
// resources/js/layouts/AppLayout.tsx
import { Link } from '@inertiajs/react';
import { PropsWithChildren } from 'react';

export default function AppLayout({ children }: PropsWithChildren) {
  return (
    <div className="min-h-screen bg-slate-50 pb-20 md:flex md:pb-0">
      <aside className="hidden w-56 border-r bg-white p-4 md:flex md:flex-col md:gap-2">
        <Link href="/dashboard" className="font-semibold text-slate-900">Dashboard</Link>
        <Link href="/invoices/create" className="text-sm text-slate-700">+ Nueva Factura/Boleta</Link>
        <Link href="/invoices" className="text-sm text-slate-700">Comprobantes</Link>
        <Link href="/quotations" className="text-sm text-slate-700">Cotizaciones</Link>
        <Link href="/service-orders" className="text-sm text-slate-700">Órdenes Tech</Link>
        <Link href="/customers" className="text-sm text-slate-700">Clientes</Link>
        <Link href="/items" className="text-sm text-slate-700">Catálogo</Link>
        <Link href="/settings/company" className="text-sm text-slate-700">Empresa / CDT</Link>
      </aside>
      <main className="flex-1 p-4 md:p-6">{children}</main>
      <nav className="fixed inset-x-0 bottom-0 flex justify-around border-t bg-white py-2 md:hidden">
        <Link href="/invoices/create" className="text-xs font-semibold text-blue-700">+ Facturar</Link>
        <Link href="/quotations/create" className="text-xs font-semibold text-slate-700">+ Cotizar</Link>
        <Link href="/service-orders" className="text-xs font-semibold text-slate-700">Orden Tech</Link>
        <Link href="/dashboard" className="text-xs text-slate-500">Inicio</Link>
      </nav>
    </div>
  );
}
```

Implement `CustomerLookupField.tsx` (invoca `GET /customers/lookup?doc_type=...&doc_number=...`, autocompleta y si `manual_fallback` es `true` habilita inputs manuales de razón social/dirección y guarda vía `POST /customers`), `Invoices/Create.tsx` (wizard 3 pasos que calcula en vivo si `doc_type === '01'` + algún ítem `is_detraction_eligible` + `total > 700` para mostrar el aviso **Detracción 12% Cód. 020**), `Invoices/Show.tsx` (botón **"Enviar PDF por WhatsApp"** `https://wa.me/51{phone}?text=${encodeURIComponent(publicUrl)}` y descargas), `Public/InvoiceView.tsx`, `Dashboard.tsx`, `Invoices/Index.tsx`, `Quotations/Index.tsx`, `Quotations/Create.tsx`, `ServiceOrders/Index.tsx`, `ServiceOrders/Form.tsx`, `Customers/Index.tsx`, `Items/Index.tsx`, and `Settings/Company.tsx`.

Create `tests/Feature/SunatBetaSmokeTest.php`:
```php
<?php

use App\Models\Company;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use Illuminate\Support\Facades\Storage;

/** @group sunat-beta */
test('sends real invoice XML to SUNAT FE_BETA and receives CDR code 0', function () {
    Storage::fake('local');
    $priv = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => '20000000001'], $priv);
    $x509 = openssl_csr_sign($csr, null, $priv, 30);
    openssl_pkey_export($priv, $privPem);
    openssl_x509_export($x509, $certPem);
    Storage::disk('local')->put('tenants/beta/cert.pem', $privPem . "\n" . $certPem);

    $company = Company::factory()->make([
        'ruc' => '20000000001',
        'razon_social' => 'EMPRESA BETA SAC',
        'sunat_sol_user' => 'MODDATOS',
        'sunat_sol_pass_enc' => 'moddatos',
        'sunat_env' => 'beta',
        'cdt_pem_path' => 'tenants/beta/cert.pem',
    ]);

    $gateway = new GreenterSunatGateway();
    $built = $gateway->buildAndSign($company, [
        'doc_type' => '01', 'series' => 'F001', 'number' => 1, 'issue_date' => now()->toDateString(),
        'operation_type' => '0101', 'subtotal' => 100.00, 'igv' => 18.00, 'total' => 118.00,
        'customer' => ['doc_type' => '6', 'doc_number' => '20100000001', 'name' => 'CLIENTE BETA SAC'],
        'items' => [[
            'unit_code' => 'NIU', 'description' => 'Item Beta', 'quantity' => 1,
            'unit_value' => 100.00, 'unit_price' => 118.00, 'igv_type' => '10', 'igv_amount' => 18.00, 'line_total' => 118.00,
        ]],
    ]);

    $sent = $gateway->sendSignedXml($company, '20000000001-01-F001-1', $built->xmlContent);
    expect($sent->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($sent->code)->toBe('0');
});
```

- [ ] **Step 4: Compilar frontend y ejecutar toda la suite de pruebas (excluyendo `sunat-beta` en CI offline)**

Run:
```powershell
npm run build
php artisan test --exclude-group=sunat-beta
```
Expected: `npm run build` sin errores y toda la suite Pest/PHPUnit en verde (`PASS`).

- [ ] **Step 5: Commit**

```bash
git add public/ resources/js/ resources/views/app.blade.php routes/web.php tests/Feature/UI/ tests/Feature/SunatBetaSmokeTest.php
git commit -m "feat(ui-pwa): add mobile-first React Inertia PWA, WhatsApp share flow, and beta smoke test"
```
