<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
  @page { margin: 8pt 8pt; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #000; margin: 0; }
  .center { text-align: center; }
  .num { text-align: right; white-space: nowrap; }
  .rule { border-top: 1px dashed #000; margin: 5pt 0; }
  .title { font-size: 9pt; font-weight: bold; }
  table { width: 100%; border-collapse: collapse; }
  td { vertical-align: top; padding: 1pt 0; }
  .small { font-size: 7pt; }
  .total td { font-size: 10pt; font-weight: bold; padding-top: 3pt; }
</style>
</head>
<body>
  <div class="center">
    <div class="title">{{ $invoice->company->nombre_comercial ?: $invoice->company->razon_social }}</div>
    @if($invoice->company->nombre_comercial)
      <div>{{ $invoice->company->razon_social }}</div>
    @endif
    <div>RUC {{ $invoice->company->ruc }}</div>
    <div class="small">{{ $invoice->company->direccion }}</div>
  </div>

  <div class="rule"></div>
  <div class="center">
    <div class="title">{{ match($invoice->doc_type) {
        '01' => 'FACTURA ELECTRÓNICA',
        '03' => 'BOLETA DE VENTA ELECTRÓNICA',
        '07' => 'NOTA DE CRÉDITO ELECTRÓNICA',
        default => 'COMPROBANTE ELECTRÓNICO',
    } }}</div>
    <div class="title">{{ $invoice->series }}-{{ str_pad((string) $invoice->number, 8, '0', STR_PAD_LEFT) }}</div>
  </div>
  <div class="rule"></div>

  <div>Fecha: {{ $invoice->issued_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? $invoice->issue_date->format('d/m/Y') }}</div>
  <div>Cliente: {{ $invoice->customer->name }}</div>
  @if($invoice->customer->doc_type !== '0')
    <div>{{ ['1' => 'DNI', '6' => 'RUC', '4' => 'C.E.', '7' => 'Pasaporte'][$invoice->customer->doc_type] ?? 'Doc.' }}: {{ $invoice->customer->doc_number }}</div>
  @endif
  @if($invoice->customer->address)
    <div class="small">{{ $invoice->customer->address }}</div>
  @endif

  @if($invoice->doc_type === '07' && $invoice->relatedInvoice)
    <div class="rule"></div>
    <div>Modifica: {{ $invoice->relatedInvoice->series }}-{{ str_pad((string) $invoice->relatedInvoice->number, 8, '0', STR_PAD_LEFT) }}</div>
    <div class="small">Motivo {{ $invoice->credit_note_reason_code }}: {{ $invoice->credit_note_reason_desc }}</div>
  @endif

  <div class="rule"></div>
  <table>
    @foreach($invoice->items as $item)
    <tr>
      <td colspan="2">{{ $item->description }}</td>
    </tr>
    <tr>
      <td class="small">{{ rtrim(rtrim(number_format($item->quantity, 3, '.', ''), '0'), '.') }} x S/ {{ number_format($item->unit_price, 2) }}</td>
      <td class="num">{{ number_format($item->line_total, 2) }}</td>
    </tr>
    @endforeach
  </table>
  <div class="rule"></div>

  <table>
    <tr><td>Op. gravada</td><td class="num">S/ {{ number_format($invoice->subtotal, 2) }}</td></tr>
    <tr><td>IGV 18%</td><td class="num">S/ {{ number_format($invoice->igv, 2) }}</td></tr>
    <tr class="total"><td>TOTAL</td><td class="num">S/ {{ number_format($invoice->total, 2) }}</td></tr>
  </table>

  @if($invoice->operation_type === '1001')
    <div class="rule"></div>
    <div class="small">Operación sujeta a detracción ({{ $invoice->detraction_percent }}%): S/ {{ number_format((float) $invoice->detraction_amount, 2) }}. Cta. Banco de la Nación {{ $invoice->detraction_account }}</div>
  @endif

  <div class="rule"></div>
  <div class="center">
    <img src="{{ $qrDataUri }}" width="90" height="90" alt="QR SUNAT"><br>
    <div class="small">Representación impresa del comprobante electrónico.</div>
    <div class="small">Hash: {{ $invoice->hash_cpe }}</div>
    <div class="small">Consúltalo en:</div>
    {{-- Long links do not wrap by themselves in the PDF renderer: split them to fit 80 mm. --}}
    <div class="small">{!! nl2br(e(wordwrap(route('public.invoices.show', $invoice->public_token), 46, "\n", true))) !!}</div>
  </div>
</body>
</html>
