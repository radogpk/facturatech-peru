<?php

use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\TaxCalculator;

test('activates 12 percent detraction 020 only for factura with eligible service above 700.00', function () {
    $calc = new TaxCalculator;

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

test('calculates gravada, exonerada, and inafecta lines with exact IGV rounding', function () {
    $calc = new TaxCalculator;

    $result = $calc->calculate('01', [
        new InvoiceLineDto(1, 'NIU', 'Disco SSD 1TB', 2, 250.00, '10', false),
        new InvoiceLineDto(2, 'ZZ', 'Asesoría exonerada', 1, 50.00, '20', false),
        new InvoiceLineDto(3, 'ZZ', 'Trámite inafecto', 1, 30.00, '30', false),
    ], null);

    expect($result->subtotal)->toBe(503.73)
        ->and($result->igv)->toBe(76.27)
        ->and($result->total)->toBe(580.00)
        ->and($result->operationType)->toBe('0101')
        ->and($result->computedLines)->toHaveCount(3)
        ->and($result->computedLines[0]['unit_value'])->toBe(211.8644)
        ->and($result->computedLines[0]['igv_amount'])->toBe(76.27)
        ->and($result->computedLines[1]['igv_amount'])->toBe(0.00)
        ->and($result->computedLines[2]['igv_amount'])->toBe(0.00);
});
