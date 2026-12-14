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
  .notes { margin-top: 12px; padding: 8px; border: 1px solid #d1d5db; background: #f9fafb; }
</style>
</head>
<body>
  <table class="header">
    <tr>
      <td width="62%">
        <strong>{{ $quotation->company->razon_social }}</strong><br>
        @if($quotation->company->nombre_comercial)
          {{ $quotation->company->nombre_comercial }}<br>
        @endif
        {{ $quotation->company->direccion }}
        @if($quotation->company->locationLabel())
          <br>{{ $quotation->company->locationLabel() }}
        @endif
      </td>
      <td width="38%" class="box">
        <strong>RUC: {{ $quotation->company->ruc }}</strong><br>
        <strong>COTIZACIÓN</strong><br>
        {{ $quotation->code }}
      </td>
    </tr>
  </table>

  <div>
    <strong>Cliente:</strong> {{ $quotation->customer->name }} ({{ $quotation->customer->doc_number }})<br>
    @if($quotation->customer->address)
      <strong>Dirección:</strong> {{ $quotation->customer->address }}<br>
    @endif
    <strong>Válida hasta:</strong> {{ $quotation->valid_until->format('d/m/Y') }} | <strong>Moneda:</strong> SOLES ({{ $quotation->currency }})
  </div>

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
      @foreach($quotation->items as $item)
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
    @php($symbol = \App\Models\Invoice::CURRENCY_SYMBOLS[$quotation->currency] ?? 'S/')
    <strong>Op. Gravada/Base:</strong> {{ $symbol }} {{ number_format($quotation->subtotal, 2) }}<br>
    <strong>IGV (18%):</strong> {{ $symbol }} {{ number_format($quotation->igv, 2) }}<br>
    <strong>TOTAL:</strong> {{ $symbol }} {{ number_format($quotation->total, 2) }}
  </p>

  @if($quotation->notes)
  <div class="notes">
    <strong>Notas:</strong><br>
    {{ $quotation->notes }}
  </div>
  @endif
</body>
</html>
