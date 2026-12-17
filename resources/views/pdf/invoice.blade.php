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
  table.items th { background: #f3f4f6; text-align: left; }
  .num { text-align: right; }
  .detraction { margin-top: 10px; padding: 8px; border: 1px solid #b45309; background: #fffbeb; }
  .test-doc { margin-bottom: 10px; padding: 8px; border: 2px solid #b91c1c; color: #b91c1c; text-align: center; font-weight: bold; }
  .credit-note-ref { margin-top: 8px; padding: 8px; border: 1px solid #d1d5db; background: #f9fafb; }
</style>
</head>
<body>
  @if($invoice->sunat_env !== 'prod')
    <div class="test-doc">DOCUMENTO DE PRUEBA (SUNAT BETA) — SIN VALOR TRIBUTARIO</div>
  @endif
  <table class="header">
    <tr>
      <td width="62%">
        <strong>{{ $invoice->company->razon_social }}</strong><br>
        @if($invoice->company->nombre_comercial)
          {{ $invoice->company->nombre_comercial }}<br>
        @endif
        {{ $invoice->company->direccion }}
        @if($invoice->company->locationLabel())
          <br>{{ $invoice->company->locationLabel() }}
        @endif
      </td>
      <td width="38%" class="box">
        <strong>RUC: {{ $invoice->company->ruc }}</strong><br>
        <strong>{{ match($invoice->doc_type) {
            '01' => 'FACTURA ELECTRÓNICA',
            '03' => 'BOLETA DE VENTA ELECTRÓNICA',
            '07' => 'NOTA DE CRÉDITO ELECTRÓNICA',
            default => 'COMPROBANTE ELECTRÓNICO',
        } }}</strong><br>
        {{ $invoice->series }}-{{ str_pad((string) $invoice->number, 8, '0', STR_PAD_LEFT) }}
      </td>
    </tr>
  </table>

  <div>
    <strong>Cliente:</strong> {{ $invoice->customer->name }} ({{ $invoice->customer->doc_number }})<br>
    @if($invoice->customer->address)
      <strong>Dirección:</strong> {{ $invoice->customer->address }}<br>
    @endif
    <strong>Fecha Emisión:</strong> {{ $invoice->issue_date->format('d/m/Y') }} | <strong>Moneda:</strong> {{ $invoice->currency === 'USD' ? 'DÓLARES AMERICANOS (USD)' : 'SOLES (PEN)' }}
    @if($invoice->currency !== 'PEN' && $invoice->exchange_rate)
      | <strong>Tipo de cambio:</strong> {{ number_format($invoice->exchange_rate, 3) }}
    @endif
    @if($invoice->doc_type !== '07')
      <br><strong>Forma de pago:</strong> {{ $invoice->payment_method === 'credito' ? 'CRÉDITO' : 'CONTADO' }}
    @endif
  </div>

  @if($invoice->doc_type === '07' && $invoice->relatedInvoice)
  <div class="credit-note-ref">
    <strong>Documento que modifica:</strong> {{ $invoice->relatedInvoice->series }}-{{ str_pad((string) $invoice->relatedInvoice->number, 8, '0', STR_PAD_LEFT) }}<br>
    <strong>Motivo ({{ $invoice->credit_note_reason_code }}):</strong> {{ $invoice->credit_note_reason_desc }}
  </div>
  @endif

  <table class="items">
    <thead>
      <tr>
        <th>Cant.</th>
        <th>Und.</th>
        <th>Descripción</th>
        <th class="num">P. Unit</th>
        <th class="num">Importe</th>
      </tr>
    </thead>
    <tbody>
      @foreach($invoice->items as $item)
      <tr>
        <td>{{ number_format($item->quantity, 2) }}</td>
        <td>{{ $item->unit_code }}</td>
        <td>{{ $item->description }}</td>
        <td class="num">{{ number_format($item->unit_price, 2) }}</td>
        <td class="num">{{ number_format($item->line_total, 2) }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>

  <p style="text-align:right">
    <strong>Op. Gravada/Base:</strong> {{ $invoice->money($invoice->subtotal) }}<br>
    <strong>IGV (18%):</strong> {{ $invoice->money($invoice->igv) }}<br>
    <strong>TOTAL:</strong> {{ $invoice->money($invoice->total) }}
  </p>

  @if($invoice->payment_method === 'credito' && $invoice->installments)
  <table class="items" style="width: 60%;">
    <thead>
      <tr><th>Cuota</th><th>Vencimiento</th><th class="num">Monto</th></tr>
    </thead>
    <tbody>
      @foreach($invoice->installments as $installment)
      <tr>
        <td>{{ $installment['number'] }}</td>
        <td>{{ \Illuminate\Support\Carbon::parse($installment['due_date'])->format('d/m/Y') }}</td>
        <td class="num">{{ $invoice->money($installment['amount']) }}</td>
      </tr>
      @endforeach
      <tr>
        <td colspan="2"><strong>Monto neto pendiente de pago</strong></td>
        <td class="num"><strong>{{ $invoice->money(collect($invoice->installments)->sum('amount')) }}</strong></td>
      </tr>
    </tbody>
  </table>
  @endif

  @if($invoice->operation_type === '1001')
  <div class="detraction">
    <strong>OPERACIÓN SUJETA AL SPOT (DETRACCIÓN)</strong><br>
    Bien/Servicio Cód.: {{ $invoice->detraction_code }} ({{ $invoice->detraction_percent }}%) — Monto: S/ {{ number_format((float) $invoice->detraction_amount, 2) }}{{ $invoice->currency !== 'PEN' ? ' (en soles)' : '' }}<br>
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
