# FacturaTech Perú

Facturación electrónica SUNAT como servicio (SaaS) para comercios pequeños, pensada para integrarse con una app de delivery o de ventas: el comprobante se emite solo al cerrar el pedido y le llega al cliente por WhatsApp.

- **Comprobantes:** facturas (`01`), boletas (`03`) y notas de crédito (`07`): anulación total o devolución parcial por ítem.
- **Emisión en 2 fases:** se firma y numera al instante (PDF y enlace listos en menos de un segundo) y una cola envía a SUNAT con reintentos, recuperación de CDR (código 1033) y aviso antes de que venza el plazo.
- **Multiempresa:** cada comercio con su RUC, certificado digital (cifrado), usuario SOL, series, equipo y plan.
- **API e integraciones:** API REST con tokens por comercio, idempotencia por id de pedido y webhooks firmados con el resultado de SUNAT. Ver [`docs/API.md`](docs/API.md).
- **Operación del SaaS:** panel de plataforma para invitar comercios, ver su uso, suspender por falta de pago y fijar el límite mensual de cada plan. Cada dueño nuevo ve una guía de primeros pasos hasta emitir en producción.
- **Para el comercio:** dashboard, equipo (administradores y cajeros), reporte de ventas mensual para el contador (CSV para Excel), alertas por correo de rechazos y plazos, PWA para celular.
- **Para el cliente final:** enlace por WhatsApp, PDF A4 o ticket de 80 mm para impresora térmica, y correo automático con el comprobante cuando SUNAT lo acepta (si dejó su correo).
- **Integridad y auditoría:** los comprobantes emitidos no se pueden editar ni borrar (lo impide también la base de datos) y una bitácora inalterable registra quién emitió, quién cambió el certificado o el usuario SOL, quién entró y desde qué IP.
- **Flujos de servicio técnico:** órdenes de servicio y cotizaciones convertibles en comprobante.

## Stack

Laravel 12 (PHP 8.4) · React 19 + Inertia + Tailwind 4 · PostgreSQL 17 · Greenter (UBL 2.1, firma y SOAP SUNAT) · DomPDF · cola y scheduler de Laravel · almacenamiento S3 (Supabase Storage) para XML, CDR y certificados.

## Desarrollo local

Requisitos: PHP 8.4 con `pdo_pgsql`, `soap`, `gd`, `zip` y `openssl`; Composer; Node 22; PostgreSQL 17.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
composer run dev          # web + cola + logs + vite
```

El registro público está cerrado (`REGISTRATION_ENABLED=false`). Para crear tu primer usuario:

```bash
php artisan users:create tu@correo.pe --name="Tu nombre"   # imprime el enlace para definir la contraseña
php artisan users:platform-admin tu@correo.pe              # acceso a /platform
```

Datos de demostración (para probar o para enseñar el sistema a un cliente): un comercio en beta de SUNAT con certificado autofirmado y las credenciales públicas MODDATOS, un cajero, una invitación pendiente y comprobantes reales.

```bash
php artisan db:seed --class=DemoSeeder        # cuentas *@demo.test con contraseña "password" (se niega a correr en producción)
php artisan queue:work --queue=sunat,default --stop-when-empty   # los envía a SUNAT beta
```

Entra como `plataforma@demo.test` (operador), `dueno@demo.test` (dueño) o `caja@demo.test` (cajero).

## Tests

```bash
php artisan test --exclude-group=sunat-beta   # suite completa (usa la BD facturacion_test)
php artisan test --group=sunat-beta           # envía XML reales al entorno beta de SUNAT (requiere internet)
```

## Comandos útiles

| Comando | Para qué |
|---|---|
| `users:create correo [--ruc=] [--role=admin\|cashier]` | Alta de un dueño de comercio o de un cajero en una empresa existente. |
| `users:platform-admin correo [--revoke]` | Dar o quitar acceso al panel de plataforma (exige verificación en dos pasos; `PLATFORM_REQUIRE_2FA`). |
| `users:reset-2fa correo` | Quita la verificación en dos pasos a quien perdió su celular y sus códigos de respaldo. |
| `subscriptions:remind` | Avisa a los comercios cuyo plan vence (15, 3 y 0 días antes, y al día siguiente) y te manda la lista de cobros (programado a las 09:00). |
| `invoices:rescue-pending` | Reencola envíos a SUNAT trabados o con reintento vencido (programado cada 10 min). |
| `invoices:alert-deadlines` | Avisa por correo de comprobantes que vencen su plazo en menos de 24 h (programado cada hora). |
| `backup:run [--keep-days=30]` | Respaldo cifrado de la base de datos en el almacenamiento S3 (programado a las 03:15). |
| `backup:restore [archivo] [--list]` | Restaura un respaldo sobre una base vacía y migrada. |
| `system:check` | Estado de base de datos, almacenamiento, tareas programadas, cola, respaldo, correo y configuración. Sale con error si algo falla. |

## Análisis de producto y competencia

Posicionamiento, comparación con Nubefact, Alegra, Bsale y el facturador gratuito de SUNAT, arquitectura y hoja de ruta: [`docs/ANALISIS.md`](docs/ANALISIS.md).

## Despliegue

Guía paso a paso (Render + Supabase, alta de comercios, panel y correo): [`DEPLOY.md`](DEPLOY.md).

Primer cliente (trámites SUNAT del comercio, prueba en beta, paso a producción, operación diaria y costos): [`docs/PRIMER-CLIENTE.md`](docs/PRIMER-CLIENTE.md).

## Antes de vender: checklist de salida a producción

**Infraestructura**
- [ ] Plan pagado del servidor (el gratuito se duerme y detiene la cola de envíos a SUNAT). Web y worker como servicios separados con la misma imagen (`CONTAINER_ROLE`): paso a paso en [`docs/ESCALAR.md`](docs/ESCALAR.md).
- [ ] Respaldo diario activo (`backup:run`, en verde en **Estado del sistema**) y una prueba de restauración hecha al menos una vez. Copia semanal fuera de Supabase.
- [ ] `APP_KEY` guardado fuera del servidor: sin él no se pueden descifrar certificados ni claves SOL. Si se rota, usar `APP_PREVIOUS_KEYS`.
- [ ] SMTP configurado (`MAIL_*`) y probado: sin él no llegan invitaciones ni alertas.
- [ ] Monitor externo a `/up/db` con aviso si cae.
- [ ] Dominio propio con HTTPS en `APP_URL`.

**SUNAT y legal (validar con un contador)**
- [ ] Cada comercio afiliado como emisor electrónico (SEE del contribuyente) con su certificado digital y un usuario SOL secundario solo para facturación.
- [ ] Confirmar plazos vigentes de envío de boletas y facturas (el sistema usa 3 días calendario para facturas y 5 para boletas enviadas una por una, según SUNAT; avisa 24 h antes).
- [ ] Contrato o términos de servicio: responsabilidades, disponibilidad, qué pasa al suspender por falta de pago.
- [ ] Política de privacidad y cumplimiento de la Ley 29733 de protección de datos personales.
- [ ] Si algún día firmas en nombre de comercios sin certificado propio: registrarse como PSE o integrarse con uno autorizado.

**Por cada comercio nuevo**
- [ ] Invitación desde `/platform`; el dueño sigue los primeros pasos: empresa en **beta**, emisión de prueba, luego cambio a **producción**.
- [ ] Plan mensual fijado en `/platform` y token de API creado para la app de delivery.

## Limitaciones conocidas

- Soles y dólares (con tipo de cambio de SUNAT); ventas al contado o al crédito en cuotas (solo facturas).
- Las anulaciones se hacen con nota de crédito; no hay comunicación de baja ni resumen diario (las boletas se envían una por una).
- Sin notas de débito, guías de remisión ni retenciones/percepciones (la guía se emite desde SOL).
- El cobro de suscripciones es manual (suspender y reactivar desde `/platform`).
