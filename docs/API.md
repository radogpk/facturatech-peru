# API de integración (v1)

Permite que un sistema externo (por ejemplo, la app de delivery) emita comprobantes electrónicos a nombre de un comercio, sin que nadie entre a la web.

- **URL base:** `https://<tu-dominio>/api/v1`
- **Autenticación:** `Authorization: Bearer ft_...` (un token por app; se crea en **Integraciones / API**, solo usuarios admin).
- **Formato:** JSON (`Content-Type: application/json`, `Accept: application/json`).
- **Límite:** 120 solicitudes por minuto por token (HTTP 429 si se excede).
- **Montos:** `unit_price` es el **precio final con IGV** por unidad, en soles (PEN).

## Flujo recomendado para delivery

1. Cuando el pedido se paga o se entrega, la app llama a `POST /invoices` con `external_id` = id del pedido.
2. La respuesta (201) trae el comprobante con número, total y enlaces públicos: `links.pdf` (A4) para enviarlo por WhatsApp y `links.ticket` (80 mm) para la impresora térmica del local o del repartidor.
3. El envío a SUNAT ocurre en segundo plano. El resultado llega por **webhook**; también puede consultarse con `GET /invoices/{id}`.
4. Si la app reintenta la misma llamada (timeout, doble clic), se usa el mismo `external_id` y la API devuelve el **mismo** comprobante (200, cabecera `Idempotent-Replayed: true`). Nunca se emite dos veces.

## Endpoints

### `GET /me`
Comprueba el token y si la empresa ya puede emitir.

```json
{ "data": { "ruc": "20600123456", "razon_social": "POLLERIA EL SABOR SAC", "sunat_env": "prod", "ready_to_issue": true, "webhook_configured": true } }
```

### `POST /invoices`
Emite una boleta (`03`) o factura (`01`).

```bash
curl -X POST https://<tu-dominio>/api/v1/invoices \
  -H "Authorization: Bearer ft_xxx" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{
    "external_id": "PED-000123",
    "doc_type": "03",
    "customer": { "doc_type": "1", "doc_number": "45678912", "name": "Ana Torres", "phone": "999888777" },
    "items": [
      { "description": "Pollo a la brasa 1/4", "quantity": 2, "unit_price": 18.50 },
      { "description": "Costo de envío", "quantity": 1, "unit_price": 5.00, "unit_code": "ZZ" }
    ]
  }'
```

| Campo | Obligatorio | Notas |
|---|---|---|
| `external_id` | sí | Id único del pedido en tu app (máx. 100). Garantiza que no se duplique. |
| `doc_type` | sí | `03` boleta, `01` factura. |
| `customer` | no para boleta | Sin `customer` (o `doc_type` `0`) se usa "CLIENTES VARIOS". Boletas mayores a S/ 700 exigen documento. |
| `customer.doc_type` | con `customer` | `1` DNI, `6` RUC, `4` carné de extranjería, `7` pasaporte, `0` sin documento. Factura exige `6`. |
| `customer.doc_number` | con `customer` | DNI 8 dígitos, RUC 11 dígitos. |
| `customer.name` | con `customer` | Nombre o razón social. |
| `customer.email` | no | Si viene, el cliente recibe el comprobante por correo cuando SUNAT lo acepta. |
| `items[].description` | sí | |
| `items[].quantity` | sí | Mínimo 0.001. |
| `items[].unit_price` | sí | Precio unitario **con IGV**. |
| `items[].unit_code` | no | `NIU` producto (por defecto) o `ZZ` servicio. |
| `items[].igv_type` | no | `10` gravado (por defecto), `20` exonerado, `30` inafecto. |
| `currency` | no | `PEN` (por defecto) o `USD`. Los precios van en esa moneda. |
| `exchange_rate` | con `USD` | Tipo de cambio venta del día (soles por dólar). Convierte a soles los límites de S/ 700 y la detracción. |
| `payment_method` | no | `contado` (por defecto) o `credito` (solo facturas). |
| `installments[]` | con `credito` | Cuotas `{ "amount": 500.00, "due_date": "2027-01-15" }`, de 1 a 36, con vencimiento posterior a hoy. Deben sumar el total menos la detracción, si la hay. La respuesta devuelve `currency`, `exchange_rate`, `payment_method` e `installments`. |

Respuesta `201`:

```json
{
  "data": {
    "id": 42, "external_id": "PED-000123", "channel": "api",
    "doc_type": "03", "series": "B001", "number": 57, "document_number": "B001-57",
    "issue_date": "2026-12-04", "currency": "PEN", "subtotal": 35.59, "igv": 6.41, "total": 42.0,
    "customer": { "doc_type": "1", "doc_number": "45678912", "name": "Ana Torres" },
    "items": [
      { "line_id": 311, "description": "Pollo a la brasa 1/4", "unit_code": "NIU", "quantity": 2, "unit_price": 18.5, "igv_type": "10", "line_total": 37.0, "source_line_id": null },
      { "line_id": 312, "description": "Costo de envío", "unit_code": "ZZ", "quantity": 1, "unit_price": 5.0, "igv_type": "10", "line_total": 5.0, "source_line_id": null }
    ],
    "sunat": { "status": "pending_send", "code": null, "message": null, "is_final": false },
    "links": { "public": "https://.../p/<token>", "pdf": "https://.../p/<token>/pdf", "ticket": "https://.../p/<token>/pdf?format=ticket", "xml": "https://.../p/<token>/xml", "cdr": null }
  }
}
```

### `GET /invoices/{id}` y `GET /invoices?external_id=PED-000123`
Consulta un comprobante o lista (paginada, `per_page` máx. 100; filtros `external_id`, `status`).

### `POST /invoices/{id}/credit-notes`
Emite una Nota de Crédito sobre una factura o boleta que SUNAT ya aceptó.

**Anulación total** (motivos `01` anulación, `02` error en RUC, `03` error en descripción, `06` devolución total). Solo si el comprobante no tiene otra nota activa:

```json
{ "external_id": "PED-000123-NC", "reason_code": "01", "reason_desc": "ANULACION DE LA OPERACION" }
```

**Devolución parcial** (motivo `07` devolución por ítem). Indica cuánto se devuelve de cada línea usando `items[].line_id` de la respuesta del comprobante. Puedes emitir varias devoluciones mientras quede cantidad pendiente en cada línea; la API rechaza (422) lo que exceda lo vendido:

```json
{
  "external_id": "PED-000123-DEV1",
  "reason_code": "07",
  "reason_desc": "DEVOLUCION POR ITEM",
  "items": [{ "line_id": 311, "quantity": 1 }]
}
```

Después de una devolución parcial ya no se puede anular el total: devuelve lo pendiente con más notas `07`.

## Estados SUNAT (`sunat.status`)

| Estado | Significado | ¿Final? |
|---|---|---|
| `pending_send`, `sending` | En cola o enviándose. Se reintenta solo si SUNAT no responde. | no |
| `pending_cdr_recovery`, `recovering_cdr` | SUNAT ya lo tenía; se está recuperando la constancia (CDR). | no |
| `accepted`, `accepted_with_obs` | Válido ante SUNAT. | sí |
| `rejected` | SUNAT lo rechazó (ver `code` y `message`). Corrige y emite otro con nuevo `external_id`. | sí |
| `failed_permanent` | No se pudo enviar dentro del plazo legal. Requiere revisión manual. | sí |

## Webhook

Configura una URL **HTTPS** en **Integraciones / API**. Se envía un `POST` cuando el comprobante llega a un estado final:

- Eventos (`X-FacturaTech-Event`): `invoice.accepted`, `invoice.rejected`, `invoice.failed`.
- Cuerpo: `{ "event": "...", "sent_at": "...", "data": { ...mismo formato que la API... } }`.
- Responde con cualquier `2xx`. Si falla, se reintenta hasta 6 veces (10 s, 1 min, 5 min, 15 min, 1 h).
- Puede llegar más de una vez: usa `data.id` para ignorar duplicados.

### Verificar la firma

Cabecera: `X-FacturaTech-Signature: t=<unix>,v1=<firma>` donde `firma = HMAC-SHA256(secreto, "<unix>.<cuerpo crudo>")` en hexadecimal.

```js
// Node.js / Express (usa el cuerpo crudo, no el JSON ya parseado)
import crypto from 'node:crypto';

function isValidSignature(rawBody, header, secret) {
  const parts = Object.fromEntries(header.split(',').map((p) => p.split('=')));
  const expected = crypto.createHmac('sha256', secret).update(`${parts.t}.${rawBody}`).digest('hex');
  const fresh = Math.abs(Date.now() / 1000 - Number(parts.t)) < 300;
  return fresh && crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(parts.v1 ?? ''));
}
```

## Errores

| HTTP | Cuándo |
|---|---|
| 401 | Token ausente, inválido o revocado. |
| 403 | Empresa suspendida: no puede emitir (las consultas `GET` siguen funcionando). |
| 404 | El comprobante no existe o es de otra empresa. |
| 409 | La empresa aún no configuró certificado digital o usuario SOL. |
| 422 | Datos inválidos: `{ "message": "...", "errors": { "campo": ["..."] } }`. Si `errors.plan` aparece, el comercio llegó al límite mensual de su plan (las notas de crédito siempre se permiten). |
| 429 | Demasiadas solicitudes. |
