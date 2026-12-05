# Análisis del producto: posicionamiento, competencia, arquitectura y hoja de ruta

Fecha: diciembre 2026. Los precios de la competencia vienen de comparativas publicadas (varias escritas por otros proveedores), no de sus páginas oficiales: confírmalos antes de usarlos en material de venta.

## 1. Qué es y para quién

Facturación electrónica SUNAT como servicio para comercios pequeños que venden por una app (delivery, tienda online, software), donde el comprobante debe salir **solo** al cerrar el pedido y llegar al cliente por WhatsApp o correo, sin que nadie entre a una web a digitarlo.

Hay dos clientes:

1. **Tu propia operación** (app de delivery y venta de software): emite por API.
2. **Comercios que rentan el sistema**: emiten desde la web o conectan su propia app por API, cada uno con su RUC, certificado y usuario SOL.

## 2. Competencia

| Opción | Precio de entrada aprox. | Fuerte en | Débil frente a nosotros |
|---|---|---|---|
| Facturador SUNAT (SEE-SOL / SFS) | S/ 0 | Gratis y oficial | Manual, sin API, sin integración con apps ni POS. |
| Nubefact | desde ~S/ 70/mes por 500 documentos (validación OSE aparte) | API madura, es PSE/OSE autorizado | Precio por volumen; pensado para integradores, no trae panel para revender a comercios. |
| Alegra (Contabilidad / POS) | ~S/ 81–105/mes por producto | Contabilidad e inventario | Productos separados, sin API orientada a delivery. |
| Bsale | ~S/ 189–233/mes por local | POS con inventario y sucursales | Caro para un comercio pequeño; cobra por local y usuario. |
| Facturadores de nicho | ~S/ 34–70/mes | Emisión simple | Sin multiempresa ni integración por API con webhooks. |

**Dónde ganamos:**

- **Emisión automática desde la app** con idempotencia por id de pedido (nunca se duplica un comprobante) y resultado de SUNAT por webhook firmado.
- **El cliente final lo recibe al instante**: enlace por WhatsApp, PDF, ticket de 80 mm y correo automático.
- **Costo por documento casi nulo**: cada comercio emite como SEE del contribuyente con su propio certificado, sin pagar OSE por documento. Eso permite precios por debajo de Nubefact con buen margen.
- **Pensado para revender**: panel de plataforma, planes con límite mensual, suspensión por falta de pago, invitación de comercios y guía de primeros pasos.
- **Integridad demostrable**: comprobantes inmutables a nivel de base de datos y bitácora inalterable. Es un argumento de venta ante contadores.

**Dónde perdemos hoy:**

- No hay inventario ni POS de mostrador completo; para eso, Bsale o Alegra.
- No es PSE/OSE autorizado. Cada comercio necesita su propio certificado digital: de pago, o el CDT gratuito de SUNAT para ingresos de hasta S/ 1,260,000.
- No hay resumen diario, comunicación de baja, notas de débito, guías de remisión ni moneda extranjera.

**Precio sugerido para probar el mercado:**

| Plan | Precio | Incluye |
|---|---|---|
| Emprendedor | S/ 29/mes | 300 comprobantes |
| Negocio | S/ 49/mes | 1,000 comprobantes, API y webhooks |
| Ilimitado | S/ 89/mes | Sin límite |

Los límites ya se configuran por comercio en `/platform`.

## 3. Arquitectura

- **Monolito modular Laravel 12** con módulos por dominio: `BillingCore` (cálculo, emisión, saldos de nota de crédito, reportes), `SunatGateway` (Greenter, envío y CDR), `DocumentDelivery` (PDF A4 y ticket), `Tenancy` (certificados), `Contacts` (consulta DNI/RUC) y `ServiceDesk`. Interfaz con React + Inertia.
- **Multiempresa por columna**: `company_id` con un scope global, más `TenantContext` para las peticiones con token de API. Las consultas sin scope (plataforma, jobs) filtran de forma explícita.
- **Emisión en 2 fases**:
  1. Firma y numeración síncronas, en una transacción con bloqueo de la fila de la serie: no hay números duplicados ni saltos por concurrencia.
  2. Envío asíncrono con reintentos escalonados, recuperación de CDR (código 1033), rescate de envíos trabados cada 10 minutos y aviso antes de que venza el plazo.
- **Secretos cifrados**: el certificado se guarda cifrado con `APP_KEY` y la clave SOL y el secreto del webhook se guardan en columnas cifradas.
- **Integraciones**: tokens con hash SHA-256, límite de 120 solicitudes por minuto por token y webhooks firmados con HMAC (marca de tiempo contra reenvíos).

## 4. Auditoría de seguridad e integridad (diciembre 2026)

| Hallazgo | Riesgo | Estado |
|---|---|---|
| El webhook validaba solo el texto del dominio: un dominio que resolvía a `127.0.0.1` o a la IP de metadatos de la nube permitía llamar a la red interna (SSRF). | Alto | **Corregido**: se resuelve el DNS al guardar y antes de cada envío, se bloquean IPs privadas, reservadas y CGNAT, y la conexión se fija a la IP verificada (contra *DNS rebinding*). |
| Una empresa borrada arrastraba en cascada sus comprobantes, que por ley se conservan al menos 5 años. | Alto | **Corregido**: la clave foránea ahora es restrictiva. |
| Los comprobantes emitidos se podían editar o borrar por código o SQL directo. | Alto | **Corregido**: protección en el modelo y triggers de PostgreSQL. Solo cambian las columnas de seguimiento SUNAT. |
| No había registro de quién emitió o cambió credenciales. | Medio | **Corregido**: bitácora inalterable (trigger), con actor, IP y canal (web o API), visible en **Actividad**. |
| "Olvidé mi contraseña" y "restablecer contraseña" no tenían límite de intentos por IP (permitía saturar correos). | Medio | **Corregido**: 5 por minuto, con contador separado por ruta. |
| Los enlaces públicos generan PDF (costoso) sin límite. | Medio | **Corregido**: 60 por minuto por IP. |
| Faltaban cabeceras de seguridad del navegador. | Medio | **Corregido**: `nosniff`, `X-Frame-Options`, `frame-ancestors`, `Referrer-Policy` (el token del enlace público no se filtra a otros sitios), `Permissions-Policy` y HSTS con HTTPS. |
| La cookie de sesión no estaba marcada como solo HTTPS en producción. | Medio | **Corregido** en `render.yaml` (`SESSION_SECURE_COOKIE=true`). |
| El XML firmado se guarda antes de confirmar la transacción: si esta falla, queda un archivo huérfano que se sobrescribe con el siguiente número. | Bajo | Aceptado: no afecta la numeración ni la validez. |
| Montos guardados como `float` en el modelo (redondeados a 2 decimales al calcular). | Bajo | Pendiente: migrar a `decimal` cuando se agregue la moneda USD. |
| El plazo de las boletas enviadas una por una estaba fijado en 7 días, pero los 7 días son solo para el resumen diario; SUNAT indica 5 días para el envío individual. | Alto | **Corregido**: 5 días calendario para boletas y sus notas, y 3 para facturas. Las alertas llegan 24 h antes. |
| Los comprobantes no guardaban el entorno en que se emitieron. Las pruebas de beta consumían la numeración de producción y contaban en cuota y ventas, y una prueba aún en cola al pasar a producción se habría enviado a SUNAT real. | Alto | **Corregido**: cada comprobante guarda su entorno (inmutable). Hay numeración, rutas de XML/CDR e `external_id` separados por entorno, las pruebas se envían siempre a beta, se marcan "Prueba / sin valor tributario" y no se cuentan ni se envían por correo. |
| Supabase Free no tiene copias de seguridad y el plan gratuito de Render duerme sin avisar, deteniendo la cola de SUNAT. | Alto | **Mitigado**: respaldo diario cifrado con restauración probada (`backup:run` / `backup:restore`), señal del programador cada minuto y **Estado del sistema** en `/platform` y `system:check`. |

## 5. Hoja de ruta sugerida

1. **Antes de vender (no es código):** servidor pagado con el worker separado, SMTP, copias de seguridad probadas, contrato y política de privacidad, y validación de plazos con un contador.
2. **Cobro automático de suscripciones**: Culqi o Mercado Pago, con suspensión automática por impago (hoy es manual).
3. **Resumen diario y comunicación de baja**, para anular boletas sin nota de crédito y para volúmenes altos.
4. **Notas de débito y moneda USD**, para comercios que venden software al exterior o cobran recargos.
5. **POS ligero**: catálogo con favoritos y cobro rápido en tablet para mostrador, sin inventario.
6. **Programa de partners**: contadores que revenden con su propio panel (multi-plataforma).
