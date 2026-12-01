# Especificación de Diseño — Sistema de Facturación Electrónica (MVP Tienda Tecnológica)

**Fecha:** 2026-12-01  
**Estado:** Aprobado en diseño (pendiente revisión de spec y planificación)  
**Ámbito:** Perú (SUNAT — SEE del Contribuyente)  
**Modelo objetivo:** Piloto para tienda tecnológica (venta de equipos PC + servicio de mantenimiento) con arquitectura multi-tenant preparada para operar de forma sostenible desde S/ 300 anuales por RUC base en escala.

---

## 1. Problema y Propuesta de Valor

Los pequeños negocios en Perú que emiten desde el Portal SOL (`SEE-SOL`) quedan completamente bloqueados cuando el portal web de SUNAT cae o se satura: no pueden generar ni el PDF ni el correlativo para enviarlo al cliente y cobrar.

Este sistema resuelve el problema mediante:
1. **Emisión en 2 fases (firma local instantánea + cola anti-caídas):** El usuario emite desde celular o PC en menos de 1 segundo, obtiene el PDF A4 con código QR y enlace compartible por WhatsApp para cobrar de inmediato, y un worker envía el XML a SUNAT en segundo plano con reintentos automáticos dentro del plazo legal.
2. **Flujo adaptado a tienda tecnológica:** Órdenes de mantenimiento (equipos, N° de serie, diagnóstico) y cotizaciones convertibles en 1 clic a comprobantes electrónicos, con cálculo automático de **detracciones (12% código 020 > S/ 700)** para servicios técnicos.
3. **Economía unitaria sostenible:** Sin costos por transacción ni APIs de facturación pagas por RUC (`Greenter` + CDT gratuito SUNAT para MYPEs ≤ 300 UIT), caché compartida de consultas RUC/DNI y generación de PDFs bajo demanda.

---

## 2. Alcance del MVP (Día 1) vs. Fuera de Alcance

### Incluido en MVP (Día 1)
* **Comprobantes electrónicos:** Facturas (`01`), Boletas (`03`, envío individual directo según R.S. N.° 114-2019/SUNAT) y Notas de Crédito (`07`, anulación total o parcial).
* **Flujos de tienda tecnológica:** Órdenes de Mantenimiento, Cotizaciones (productos `NIU` + servicios `ZZ`) y conversión en 1 clic a Factura o Boleta.
* **Reglas SUNAT clave:** Detracción asistida (código `020`, `12%` cuando total > S/ 700.00 en Facturas con servicios afectos), exigencia de documento de identidad en Boletas > S/ 700.00, consulta RUC/DNI con caché y entrada manual de respaldo si falla la API externa.
* **Entrega al cliente:** PDF A4 descargable, enlace público seguro (`/p/{public_token}`) y botón directo de WhatsApp (`wa.me`).
* **Multi-tenant lógico base:** Aislamiento por `company_id` en una sola BD y gestión de credenciales SUNAT/CDT por empresa.
* **Experiencia PC + Celular:** Aplicación web responsiva e instalable como PWA.

### Explícitamente fuera de alcance (Fases futuras)
* Impresión térmica 80mm/58mm.
* Guías de Remisión Electrónica (`greenter/gre-api` — GRE REST).
* Control de inventario/Kardex completo y trazabilidad de series en almacén.
* Resúmenes diarios por lote (`SummaryDocuments`) y Comunicaciones de Baja (`Voided`) — en MVP las anulaciones se gestionan mediante Nota de Crédito (`07`).
* Moneda USD (en MVP se emite en `PEN`, dejando columna `currency` lista para `USD` futuro).
* Panel comercial de suscripciones, facturación automática SaaS y pasarelas de pago.
* Envío automatizado por WhatsApp Cloud API de pago.

---

## 3. Stack Tecnológico y Arquitectura

### Stack seleccionado
* **Backend:** PHP 8.3+ / Laravel 12 (Monolito Modular).
* **Motor SUNAT:** `greenter/greenter` (UBL 2.1, SOAP `billService` y consulta CDR `billConsultService`).
* **Frontend:** React + TypeScript vía Inertia.js + Tailwind CSS (PWA instalable en móvil y PC).
* **Base de datos:** PostgreSQL 16 (bloqueo pesimista transaccional de correlativos).
* **Cola y tareas programadas:** Laravel Queues (driver `database` en PostgreSQL para el MVP sin infraestructura extra) + Laravel Scheduler (`cron` cada minuto).
* **PDF y QR:** `barryvdh/laravel-dompdf` + `chillerlan/php-qrcode` sin dependencias de Chromium/Puppeteer.
* **Almacenamiento:** Storage privado de Laravel (`local` en VPS con backups diarios, intercambiable por S3 / Cloudflare R2).

### Módulos y límites (`app/Modules/` o `src/Domain/`)
1. **`Tenancy`:** Gestión de empresas (`companies`), series (`series`), usuarios (`users` con roles `admin` y `tech`), carga/conversión de certificado `.pfx`/`.pem` y validación de fecha de vencimiento del CDT.
2. **`Contacts`:** Gestión de clientes (`customers`) y tabla global `ruc_dni_cache` con adaptador `DocumentLookupInterface` (consulta BD primero; si no existe o expiró > 30 días, consulta API externa; si falla la API, permite captura manual sin bloquear ventas).
3. **`Catalog`:** Productos (`NIU`) y servicios (`ZZ`), precios, tipo de afectación IGV (`10` Gravado, `20` Exonerado, `30` Inafecto) y marca de servicio afecto a detracción (`is_detraction_eligible`, `detraction_code`).
4. **`ServiceDesk`:** Órdenes de mantenimiento (`service_orders`) y Cotizaciones (`quotations`). Emite un DTO limpio hacia `BillingCore` al convertir a comprobante.
5. **`BillingCore`:** Reglas de validación tributaria, cálculo exacto de IGV 18% (redondeo a 2 decimales *half-up*) y detracción, bloqueo transaccional de serie/correlativo y máquina de estados del comprobante. No importa clases de Greenter.
6. **`SunatGateway`:** Implementa `SunatGatewayInterface`. Único módulo que interactúa con `greenter/greenter`. Construye/firma el XML, envía vía SOAP (`sendXmlFile`), consulta CDR (`getStatusCdr` en `billConsultService`) y mapea códigos SUNAT a resultados de dominio (`Accepted`, `AcceptedWithObs`, `TransientFailure`, `AlreadyExists1033`, `Rejected`).
7. **`DocumentDelivery`:** Renderizado A4 bajo demanda en PDF, construcción del payload QR SUNAT y controlador público `/p/{public_token}`.

---

## 4. Modelo de Datos Núcleo (PostgreSQL 16)

Todas las tablas operativas incluyen `company_id` (índice y *global scope* obligatorio en Laravel, salvo `ruc_dni_cache` que es compartida).

### Tablas principales
* **`companies`**: `id`, `ruc` (unique, 11), `razon_social`, `nombre_comercial`, `direccion`, `ubigeo` (6), `logo_path`, `cta_detraccion` (nullable), `sunat_sol_user`, `sunat_sol_pass_enc` (encrypted), `cdt_pem_path`, `cdt_expires_at`, `sunat_env` (`beta|prod`), `is_active`, timestamps.
* **`users`**: `id`, `company_id`, `name`, `email` (unique), `password`, `role` (`admin|tech`), timestamps.
* **`series`**: `id`, `company_id`, `doc_type` (`01|03|07`), `prefix` (`F001|B001|FC01|BC01`), `current_number` (unsigned int), `is_active`, unique(`company_id`, `prefix`).
* **`ruc_dni_cache`**: `id`, `doc_type` (`1|6`), `doc_number` (unique con `doc_type`), `name`, `address`, `ubigeo`, `condition`, `status`, `fetched_at`.
* **`customers`**: `id`, `company_id`, `doc_type` (`0|1|4|6|7`), `doc_number`, `name`, `address`, `phone`, `email`, unique(`company_id`, `doc_type`, `doc_number`).
* **`items`**: `id`, `company_id`, `type` (`product|service`), `code`, `name`, `unit_code` (`NIU|ZZ`), `price_pen` (decimal 12,2 — precio unitario con IGV incluido por defecto en POS), `igv_type` (`10|20|30`), `is_detraction_eligible` (bool), `detraction_code` (`020` default si aplica), `is_active`.
* **`service_orders`**: `id`, `company_id`, `customer_id`, `code` (`OS-0001`), `device_type`, `brand_model`, `serial_number`, `problem_description`, `diagnosis`, `status` (`received|diagnosing|waiting_parts|ready|delivered|cancelled`), `estimated_total` (decimal 12,2), `received_at`, `delivered_at`.
* **`quotations`**: `id`, `company_id`, `customer_id`, `service_order_id` (nullable), `code` (`COT-0001`), `valid_until`, `currency` (`PEN`), `subtotal`, `igv`, `total`, `notes`, `status` (`draft|sent|approved|invoiced|rejected`), `public_token` (string 64 unique).
* **`quotation_items`**: `id`, `quotation_id`, `item_id` (nullable), `unit_code`, `description`, `quantity` (decimal 12,3), `unit_price`, `igv_type`, `line_total`.
* **`invoices`**: `id`, `company_id`, `customer_id`, `quotation_id` (nullable), `service_order_id` (nullable), `doc_type` (`01|03|07`), `series`, `number`, `issue_date` (date), `issued_at` (timestamp), `sunat_deadline_at` (timestamp), `currency` (`PEN`), `operation_type` (`0101|1001`), `detraction_code` (nullable), `detraction_percent` (decimal 5,2 nullable), `detraction_amount` (decimal 12,2 nullable), `detraction_account` (nullable), `related_invoice_id` (nullable), `credit_note_reason_code` (nullable), `credit_note_reason_desc` (nullable), `subtotal`, `igv`, `total`, `hash_cpe`, `qr_payload`, `xml_path`, `cdr_path` (nullable), `sunat_status` (`pending_send|sending|pending_cdr_recovery|accepted|accepted_with_obs|rejected|failed_permanent`), `sunat_code` (nullable), `sunat_message` (nullable), `retry_count` (smallint default 0), `next_retry_at` (timestamp nullable), `public_token` (string 64 unique), timestamps. Unique(`company_id`, `series`, `number`).
* **`invoice_items`**: `id`, `invoice_id`, `item_id` (nullable), `unit_code`, `description`, `quantity`, `unit_value` (sin IGV), `unit_price` (con IGV), `igv_type`, `igv_amount`, `line_total`, `is_detraction_eligible`, `detraction_code`.

---

## 5. Seguridad de Credenciales y Custodia Legal (5 Años)

1. **Onboarding CDT:** El administrador sube el archivo `.pfx`/`.p12` (o `.pem`) junto con su contraseña. El backend extrae la clave privada y certificado X.509 con `openssl_pkcs12_read()`, guarda el `.pem` resultante en almacenamiento privado (`storage/app/private/tenants/{company_id}/cert.pem`) fuera de la web pública y registra `cdt_expires_at` para alertar con 30 días de anticipación antes del vencimiento.
2. **Clave SOL:** Se solicita preferentemente un **Usuario Secundario SOL** con permisos de emisión CPE; `sunat_sol_pass_enc` se cifra en BD con el cast `encrypted` de Laravel.
3. **Conservación 5 años:** Cada XML firmado y CDR (`.zip`) se guarda en `storage/app/private/cpe/{company_id}/{YYYY}/{MM}/{ruc}-{doc_type}-{series}-{number}.xml` y `R-...zip`. El directorio privado se respalda automáticamente junto con la BD. El PDF A4 se regenera al vuelo desde `invoices` + `invoice_items`.

---

## 6. Flujo Crítico de Emisión y Cola Anti-Caídas de SUNAT

### Validaciones previas (`BillingCore`)
* **Factura (`01`):** `customer.doc_type` debe ser `6` (RUC de 11 dígitos).
* **Boleta (`03`):** Si `total > 700.00`, `customer.doc_type` no puede ser `0` (exige DNI `1`, RUC `6` u otro documento válido).
* **Detracción:** Si `doc_type === '01'`, existe al menos un ítem con `is_detraction_eligible = true` y `total > 700.00`, el comprobante se marca con `operation_type = '1001'`, `detraction_code = '020'`, `detraction_percent = 12.00`, `detraction_amount = round(total * 0.12, 2)`, y exige `company.cta_detraccion` configurada.
* **Nota de Crédito (`07`):** Solo puede emitirse si el comprobante padre (`related_invoice_id`) tiene `sunat_status` en `['accepted', 'accepted_with_obs']`. Usa serie `FC01` si modifica una Factura (`01`) o `BC01` si modifica una Boleta (`03`).

### Fase 1 — Emisión síncrona (< 1 segundo)
1. Inicia transacción PostgreSQL.
2. Bloquea la fila correspondiente en `series` con `lockForUpdate()`, incrementa `current_number` y asigna `number`.
3. Calcula `sunat_deadline_at`: fin del día a `+3 días calendario` desde `issue_date` para Facturas (`01`) y sus Notas (`07`), o `+7 días calendario` para Boletas (`03`) y sus Notas (`07`).
4. Invoca `SunatGateway::buildAndSign($invoiceData, $company)`: genera el XML UBL 2.1 y lo firma localmente con el CDT de la empresa, devolviendo el XML firmado, `hash_cpe` y la cadena `qr_payload`.
5. Persiste el XML en storage privado, guarda `invoices` + `invoice_items` con `sunat_status = 'pending_send'`, `next_retry_at = now()`, y actualiza `quotations.status = 'invoiced'` / referencia en `service_orders` si proviene de una.
6. Confirma transacción y despacha `SendInvoiceToSunatJob` en la cola.
7. El usuario ve inmediatamente la confirmación de emisión con botón **"Enviar por WhatsApp"** (enlace `https://wa.me/...` apuntando a `/p/{public_token}` donde el cliente ve/descarga el PDF A4 con su QR y hash).

### Fase 2 — Envío asíncrono y recuperación de fallos
1. `SendInvoiceToSunatJob` verifica el estado previo:
   * Si estaba en `pending_send`, cambia atómicamente `sunat_status` a `sending` (evita envíos duplicados concurrentes) y llama a `SunatGateway::sendSignedXml($xmlPath, $company)`.
   * Si estaba en `pending_cdr_recovery`, omite `sendSignedXml` y ejecuta directamente `SunatGateway::consultCdr($invoice, $company)`.
2. **Éxito (`Accepted` / `AcceptedWithObs`):** Guarda CDR `.zip` en `cdr_path`, registra `sunat_code` (`0` o código de observación), `sunat_message` y limpia `next_retry_at`.
3. **Fallo transitorio (SUNAT caído, timeout, HTTP 5xx, error SOAP red, códigos plataforma `0100–1999` distintos de `1033`):**
   * Incrementa `retry_count`.
   * Si `now() < sunat_deadline_at`, regresa a `pending_send` (o conserva `pending_cdr_recovery` si falló la consulta CDR) y fija `next_retry_at` con backoff progresivo: `1m → 5m → 15m → 1h → 3h → 6h` (repetido cada 6h hasta límite).
   * Si `now() >= sunat_deadline_at`, marca `failed_permanent` con alerta crítica en el dashboard para gestión manual/contingencia.
4. **Error `1033` ("Comprobante registrado previamente"):**
   * Indica que un envío previo con timeout sí fue aceptado por SUNAT.
   * **Nunca modifica el correlativo.** Cambia `sunat_status` a `pending_cdr_recovery` e invoca inmediatamente `SunatGateway::consultCdr($invoice, $company)` (`getStatusCdr` contra `billConsultService`), guarda el CDR recuperado y marca `accepted` (o `accepted_with_obs`). Si `billConsultService` está temporalmente caído, programa reintento con el backoff estándar sin volver a llamar `sendSignedXml`.
5. **Rechazo tributario definitivo (`2000–3999`):**
   * Detiene reintentos (`sunat_status = 'rejected'`), guarda `sunat_code` y mensaje traducido claro para el usuario.
6. **Rescate por Scheduler:** Un comando programado cada 10 minutos busca registros en `pending_send` o `pending_cdr_recovery` cuyo `next_retry_at <= now()` (o atascados en `sending` por más de 15 minutos tras caída de worker) y los vuelve a encolar.

---

## 7. Interfaz Móvil/PC (PWA) y Estrategia de Pruebas

### UX Móvil + PC
* **Mobile-first + PWA:** Manifiesto PWA e íconos instalables en Android/iOS/Desktop. Barra inferior fija en móvil con 3 accesos: **Facturar**, **Cotizar**, **Orden Tech**.
* **Dashboard con Semáforo SUNAT:** Contadores claros arriba (`Pendientes envío`, `Con alerta > 48h`, `Rechazados`) y listado filtrable de comprobantes con insignia de color (Amarillo / Verde / Rojo) y botón de "Reintentar envío ahora" para envíos pendientes.
* **Portal público `/p/{public_token}`:** Permite al cliente final ver el resumen del comprobante y descargar el PDF A4 al instante; los botones de descarga XML y CDR aparecen habilitados apenas el CDR haya sido obtenido de SUNAT.

### Estrategia de Pruebas
1. **Unitarias (`BillingCore`):**
   * Cálculo de subtotal, IGV 18% y redondeos con distintos volúmenes/cantidades.
   * Activación automática de detracción `12%` código `020` únicamente cuando es Factura, tiene servicio afecto y `total > 700.00` (caso borde exacto `700.00` vs `700.01`).
   * Validación obligatoria de identidad en Boleta cuando `total > 700.00` (caso borde `700.00` vs `700.01`).
   * Bloqueo de emisión de Nota de Crédito cuando el comprobante padre sigue en `pending_send`.
2. **Integración y Concurrencia (`SunatGatewayInterface` mockeada):**
   * Simulación de **SUNAT caído**: emisión síncrona exitosa con XML firmado + PDF descargable y `pending_send` → primer job falla con timeout → segundo intento recupera éxito y guarda CDR.
   * Simulación de **Error `1033`**: `sendSignedXml` responde `1033` → el sistema invoca `consultCdr`, guarda CDR y marca `accepted` manteniendo el mismo correlativo.
   * **Aislamiento multi-tenant:** Usuario del Tenant A recibe `403`/`404` al intentar consultar, descargar PDF/XML o emitir usando `customer_id`, `quotation_id`, `service_order_id` o `series` del Tenant B.
   * **Cache RUC/DNI:** Primera búsqueda llama a `DocumentLookupInterface` y persiste en `ruc_dni_cache`; segunda búsqueda (incluso desde otro tenant) lee BD sin consumir cuota API; fallo de API no impide crear cliente manual.
3. **Smoke test contra `SUNAT BETA`:**
   * Test manual/opcional bajo grupo `@group sunat-beta` que firma con certificado de pruebas y envía Factura, Factura con Detracción, Boleta y Nota de Crédito reales a `SunatEndpoints::FE_BETA` verificando CDR código `0`.
