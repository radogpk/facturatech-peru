<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\RucDniCache;
use App\Models\User;
use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use App\Modules\Contacts\Services\HttpDocumentLookupAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('lookup queries external adapter once and caches across tenants', function () {
    $calls = 0;
    $fake = new class($calls) implements DocumentLookupInterface
    {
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
    $failing = new class implements DocumentLookupInterface
    {
        public function lookup(string $docType, string $docNumber): ?LookupResultDto
        {
            throw new RuntimeException('API timeout');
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

test('lookup refreshes expired cache after 30 days and falls back to stale cache on failure', function () {
    RucDniCache::create([
        'doc_type' => '6',
        'doc_number' => '20777777777',
        'name' => 'EMPRESA ANTIGUA SAC',
        'address' => 'JR. VIEJO 10',
        'ubigeo' => '150101',
        'condition' => 'HABIDO',
        'status' => 'ACTIVO',
        'fetched_at' => now()->subDays(31),
    ]);

    $failing = new class implements DocumentLookupInterface
    {
        public function lookup(string $docType, string $docNumber): ?LookupResultDto
        {
            throw new RuntimeException('Down');
        }
    };
    app()->instance(DocumentLookupInterface::class, $failing);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20777777777')
        ->assertOk()
        ->assertJson([
            'found' => true,
            'manual_fallback' => false,
        ])
        ->assertJsonPath('data.name', 'EMPRESA ANTIGUA SAC');

    $freshAdapter = new class implements DocumentLookupInterface
    {
        public function lookup(string $docType, string $docNumber): ?LookupResultDto
        {
            return new LookupResultDto($docType, $docNumber, 'EMPRESA ACTUALIZADA SAC', 'AV. NUEVA 200', '150101', 'HABIDO', 'ACTIVO');
        }
    };
    app()->instance(DocumentLookupInterface::class, $freshAdapter);

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20777777777')
        ->assertOk()
        ->assertJsonPath('data.name', 'EMPRESA ACTUALIZADA SAC');
});

test('http document lookup adapter queries ruc and dni endpoints and handles failures', function () {
    config()->set('services.peru_api.base_url', 'https://api.peru.test/v1');
    config()->set('services.peru_api.token', 'secret-token');

    Http::fake([
        'https://api.peru.test/v1/ruc/20123456789' => Http::response([
            'nombre_o_razon_social' => 'TECH PERU SAC',
            'direccion' => 'AV. LIMA 500',
            'ubigeo' => '150101',
            'condicion' => 'HABIDO',
            'estado' => 'ACTIVO',
        ], 200),
        'https://api.peru.test/v1/dni/12345678' => Http::response([
            'nombreCompleto' => 'JUAN PEREZ',
        ], 200),
        'https://api.peru.test/v1/dni/99999999' => Http::response([], 500),
    ]);

    $adapter = app(HttpDocumentLookupAdapter::class);

    $ruc = $adapter->lookup('6', '20123456789');
    expect($ruc)->not->toBeNull()
        ->and($ruc->name)->toBe('TECH PERU SAC')
        ->and($ruc->address)->toBe('AV. LIMA 500');

    $dni = $adapter->lookup('1', '12345678');
    expect($dni)->not->toBeNull()
        ->and($dni->name)->toBe('JUAN PEREZ');

    expect($adapter->lookup('1', '99999999'))->toBeNull();
});

test('lookup rejects invalid doc_number formats with 422 and adapter guards malformed input', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number='.urlencode('../other'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['doc_number']);

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number=12345678')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['doc_number']);

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=1&doc_number=20555555555')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['doc_number']);

    Http::fake();
    config()->set('services.peru_api.base_url', 'https://api.peru.test/v1');
    config()->set('services.peru_api.token', 'secret-token');

    $adapter = app(HttpDocumentLookupAdapter::class);
    expect($adapter->lookup('6', '../secret'))->toBeNull()
        ->and($adapter->lookup('9', '20555555555'))->toBeNull()
        ->and($adapter->lookup('1', '123'))->toBeNull();

    Http::assertNothingSent();
});

test('lookup falls back to manual_fallback when external API returns 200 non-array or non-json body', function () {
    config()->set('services.peru_api.base_url', 'https://api.peru.test/v1');
    config()->set('services.peru_api.token', 'secret-token');

    Http::fake([
        'https://api.peru.test/v1/ruc/20888888888' => Http::response('<html>Gateway Maintenance</html>', 200, ['Content-Type' => 'text/html']),
        'https://api.peru.test/v1/dni/87654321' => Http::response(json_encode('scalar-string'), 200, ['Content-Type' => 'application/json']),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=6&doc_number=20888888888')
        ->assertOk()
        ->assertJson([
            'found' => false,
            'manual_fallback' => true,
            'data' => null,
        ]);

    $this->actingAs($user)
        ->getJson('/customers/lookup?doc_type=1&doc_number=87654321')
        ->assertOk()
        ->assertJson([
            'found' => false,
            'manual_fallback' => true,
            'data' => null,
        ]);
});

test('company can store and update tenant-scoped customers', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA)
        ->post('/customers', [
            'doc_type' => '6',
            'doc_number' => '20555555555',
            'name' => 'CLIENTE UNO SAC',
            'address' => 'AV. UNO 100',
            'phone' => '999888777',
            'email' => 'cliente@uno.pe',
        ])
        ->assertRedirect();

    $this->actingAs($userA)
        ->post('/customers', [
            'doc_type' => '6',
            'doc_number' => '20555555555',
            'name' => 'CLIENTE UNO ACTUALIZADO SAC',
        ])
        ->assertRedirect();

    $this->actingAs($userB)
        ->post('/customers', [
            'doc_type' => '6',
            'doc_number' => '20555555555',
            'name' => 'CLIENTE EN EMPRESA B SAC',
        ])
        ->assertRedirect();

    $this->actingAs($userA);
    expect(Customer::count())->toBe(1)
        ->and(Customer::first()->name)->toBe('CLIENTE UNO ACTUALIZADO SAC');

    $this->actingAs($userB);
    expect(Customer::count())->toBe(1)
        ->and(Customer::first()->name)->toBe('CLIENTE EN EMPRESA B SAC');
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

    $service = Item::where('code', 'SRV-MANT')->first();
    expect($service->unit_code)->toBe('ZZ')
        ->and($service->is_detraction_eligible)->toBeTrue()
        ->and($service->detraction_code)->toBe('020');

    $this->actingAs($user)
        ->post('/items', [
            'type' => 'product',
            'code' => 'PRD-SSD1TB',
            'name' => 'SSD NVMe 1TB',
            'unit_code' => 'NIU',
            'price_pen' => 299.90,
            'igv_type' => '10',
        ])
        ->assertRedirect();

    $product = Item::where('code', 'PRD-SSD1TB')->first();
    expect($product->unit_code)->toBe('NIU')
        ->and($product->is_detraction_eligible)->toBeFalse()
        ->and($product->price_pen)->toBe(299.9);
});

test('company can update and toggle items while enforcing tenant isolation and unique code per company', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $itemA = Item::factory()->create([
        'company_id' => $companyA->id,
        'code' => 'PRD-RAM16',
        'name' => 'RAM DDR4 16GB',
        'price_pen' => 180.00,
        'is_active' => true,
    ]);
    $otherA = Item::factory()->create([
        'company_id' => $companyA->id,
        'code' => 'SRV-CLEAN',
        'name' => 'Limpieza Física',
        'price_pen' => 90.00,
    ]);

    $this->actingAs($userA)
        ->patch("/items/{$itemA->id}", [
            'type' => 'product',
            'code' => 'PRD-RAM16',
            'name' => 'RAM DDR4 16GB Kingston',
            'unit_code' => 'NIU',
            'price_pen' => 195.00,
            'igv_type' => '10',
            'is_detraction_eligible' => false,
        ])
        ->assertRedirect();

    expect($itemA->fresh()->name)->toBe('RAM DDR4 16GB Kingston')
        ->and($itemA->fresh()->price_pen)->toBe(195.0);

    $this->actingAs($userA)
        ->patchJson("/items/{$itemA->id}", [
            'type' => 'product',
            'code' => $otherA->code,
            'name' => 'Duplicado',
            'unit_code' => 'NIU',
            'price_pen' => 100.00,
            'igv_type' => '10',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['code']);

    $this->actingAs($userA)
        ->patch("/items/{$itemA->id}/toggle")
        ->assertRedirect();

    expect($itemA->fresh()->is_active)->toBeFalse();

    $this->actingAs($userB)
        ->patch("/items/{$itemA->id}/toggle")
        ->assertNotFound();

    $this->actingAs($userB)
        ->patch("/items/{$itemA->id}", [
            'type' => 'product',
            'code' => 'PRD-HACK',
            'name' => 'Cross tenant',
            'unit_code' => 'NIU',
            'price_pen' => 10.00,
            'igv_type' => '10',
        ])
        ->assertNotFound();
});
