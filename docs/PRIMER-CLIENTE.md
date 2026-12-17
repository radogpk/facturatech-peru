# Salida a producción con el primer cliente

Guía práctica para poner a facturar a un comercio que paga **S/ 200 al año**. Se hace en unas horas de trabajo tuyo. Lo que más demora es el trámite del comercio en SUNAT, así que pídeselo el primer día.

Orden recomendado:

1. Pedirle sus datos al cliente (día 1).
2. Desplegar el servidor (día 1).
3. Darlo de alta y probar en beta (día 1–2).
4. Pasar a producción.

---

## 1. Lo que debe tener el comercio (pídelo el primer día)

| Requisito | Dónde se consigue | Notas |
|---|---|---|
| RUC **activo y habido** | Consulta RUC en sunat.gob.pe | Si está "no habido", SUNAT rechaza todo. |
| Clave SOL del titular | El comercio ya la tiene | Solo la usa él para los trámites de abajo. No la guardes tú. |
| **Afiliación como emisor electrónico desde sus propios sistemas** (SEE – Del Contribuyente) | SOL → Empresas → Comprobantes de pago → SEE – Del Contribuyente | Es la modalidad que usa este sistema. Si hoy emite con el facturador gratuito de SUNAT, igual puede afiliarse. |
| **Certificado digital** (.pfx/.p12 y su contraseña) | Una entidad acreditada (pago anual), o el CDT gratuito de SUNAT si el comercio cumple las condiciones | Revisa en SOL si califica para el CDT antes de pagar uno. |
| Certificado **registrado en SOL** | SOL → SEE – Del Contribuyente → Registro de certificado digital | Sin este registro SUNAT rechaza la firma, aunque el certificado sea válido. |
| **Cuenta de detracciones** del Banco de la Nación | El comercio la abre en el Banco de la Nación con su RUC | Obligatoria si vende servicios (mantenimiento, reparación, soporte) por más de S/ 700: el sistema no emite esas facturas sin ella. |
| **Usuario SOL secundario** solo para facturación | SOL → Administración de usuarios secundarios | Con el perfil de emisión de comprobantes electrónicos. Es el usuario y la clave que se cargan en el sistema, nunca la clave del titular. |

> Valida estos pasos con el contador del comercio: SUNAT cambia menús y requisitos con frecuencia.

> **Certificados `.pfx` antiguos:** algunos `.pfx` emitidos en Perú usan algoritmos legacy (RC2-40/3DES). El contenedor Docker ya habilita el proveedor `legacy` de OpenSSL 3; si aun así falla al subirlo, conviértelo a `.pem` con `openssl pkcs12 -legacy -in cert.pfx -nodes -out cert.pem` y sube ese archivo `.pem`.

Mientras llega el certificado, el comercio ya puede probar todo en **beta**: el sistema acepta un certificado de prueba y los datos MODDATOS de SUNAT.

---

## 2. Desplegar (una sola vez)

Sigue [`DEPLOY.md`](../DEPLOY.md): Supabase (base de datos y archivos) y Render (aplicación). Antes de dar acceso al cliente, revisa:

- [ ] `APP_KEY` copiado en tu gestor de contraseñas. **Sin él no se pueden descifrar los certificados, las claves SOL ni los respaldos.**
- [ ] SMTP configurado (`MAIL_*`). Sin él no llegan la invitación, las alertas de rechazo ni los comprobantes a los clientes del comercio.
- [ ] Monitor externo cada 10 minutos a `https://tu-app/up/db` (cron-job.org o UptimeRobot, gratis). En el plan gratuito de Render es **obligatorio**: si el servidor se duerme, se detienen la cola de envío a SUNAT, los reintentos y los respaldos.
- [ ] Tu usuario de plataforma: `php artisan users:platform-admin tu@correo.pe` (en la Shell de Render).
- [ ] Entra y activa la **verificación en dos pasos** en **Mi cuenta** (Google Authenticator o Microsoft Authenticator). Es obligatoria para abrir `/platform`. Guarda los 8 códigos de respaldo fuera del celular. Si pierdes el celular y los códigos: `php artisan users:reset-2fa tu@correo.pe` en la Shell de Render.
- [ ] Entra a `/platform` → **Estado del sistema**. Todo debe estar en verde, salvo "Respaldo diario", que se pone en verde después de las 03:15 del día siguiente (o al correr `php artisan backup:run`).
- [ ] Desde la Shell también puedes correr `php artisan system:check`. Muestra lo mismo y termina con error si algo falla.

---

## 3. Alta del comercio y prueba en beta

1. En `/platform` → **Invitar un comercio nuevo**: nombre y correo del dueño. Mándale también el enlace por WhatsApp.
2. Registra su pago en `/platform` → **Pagos** (monto, periodo de 1 año, Yape/transferencia y la fecha en que pagó). Desde ahí ves hasta cuándo está al día; el sistema le avisa por correo 15 días, 3 días y el día del vencimiento, y a ti te manda la lista de comercios por cobrar.
3. Fija su **cuota mensual** en `/platform`. Para un cliente de S/ 200 al año, 300–500 comprobantes al mes es razonable. Si se pasa, el sistema le avisa y deja de emitir hasta el mes siguiente o hasta que la subas.
4. El dueño entra y sigue los **primeros pasos** del dashboard:
   1. Registrar la empresa: RUC, razón social, dirección y ubigeo. Deja el entorno en **beta**.
   2. Subir el certificado y el usuario SOL secundario.
   3. Emitir una boleta de prueba. En beta, SUNAT la acepta o la rechaza en segundos; revisa que el PDF, el ticket de 80 mm y el enlace público se vean bien.
   4. Si hay rechazo, el detalle de SUNAT aparece en el comprobante. Los rechazos más comunes en beta son el certificado sin registrar en SOL o el usuario secundario sin perfil.
5. Si el comercio usará la app de delivery: en **Integraciones / API** crea un token y, si aplica, el webhook. Referencia: [`docs/API.md`](API.md).

## 4. Pasar a producción

1. En la configuración de la empresa cambia el entorno a **producción**. Los correlativos de producción empiezan en 1 (B001-1, F001-1), sin importar cuántas pruebas se hicieron. Si el comercio ya emitía con otro sistema en esas mismas series, primero guarda el cambio a producción y luego, en la misma pantalla, escribe el último número usado en cada serie y guarda de nuevo: el sistema continúa desde ahí.
   - Los comprobantes de beta quedan marcados como **Prueba**, con la leyenda "sin valor tributario" en el PDF y el ticket. No cuentan en la cuota, el reporte de ventas ni el panel, y no se envían por correo al cliente.
   - Si alguna prueba quedó en cola al cambiar de entorno, se envía a SUNAT beta, nunca a producción.
2. Emite el primer comprobante real con un monto pequeño y confirma que queda **Aceptado** y aparece en la consulta de comprobantes de SUNAT.
3. Explícale al dueño:
   - Las **facturas** se envían a SUNAT dentro de los **3 días calendario** y las **boletas** dentro de **5**. El sistema reintenta solo y avisa por correo 24 h antes del vencimiento.
   - Un comprobante emitido **no se edita ni se borra** (la base de datos lo impide). Se corrige con una **nota de crédito**, total o parcial.
   - En **Actividad** queda registrado quién emitió, anuló o cambió algo.
   - Sus cajeros se agregan desde **Equipo**.

---

## 5. Lo que el sistema ya resuelve para un negocio de venta y soporte técnico

- **Cotización → factura**: la cotización (en soles o dólares) se envía por enlace y se convierte en factura con un clic.
- **Órdenes técnicas**: equipo, falla, estado de la reparación; se factura al terminar.
- **Detracción automática del 12% (código 020)** en servicios de mantenimiento y reparación mayores a S/ 700, con la cuenta del Banco de la Nación impresa en la factura.
- **Ventas al crédito**: en la factura se elige "Crédito", el número de cuotas y cada cuántos días; el sistema reparte el monto (total menos detracción) y SUNAT recibe cada cuota con su vencimiento.
- **Facturas en dólares**: el tipo de cambio de SUNAT del día se carga solo (se puede corregir). La detracción se calcula en soles y los reportes suman todo en soles.
- **Notas de crédito** totales o por ítem (devoluciones), en la misma moneda del comprobante original.
- **Por cobrar**: todas las facturas al crédito con su saldo, las cuotas vencidas en rojo y lo que vence en 7 días. Se registra cada cobro (efectivo, transferencia, Yape...) y con un clic se manda el recordatorio por WhatsApp con el enlace a la factura. Las notas de crédito descuentan el saldo solas.
- **Ficha de cada cliente** (toca su nombre en **Clientes**): lo que compró, lo que debe, sus comprobantes y los equipos que dejó en servicio técnico, con botón para emitirle un comprobante. Sus datos de contacto se corrigen ahí; el RUC/DNI queda fijo una vez que tiene comprobantes.
- **Verificación en dos pasos** opcional para el dueño y sus cajeros, en **Mi cuenta**. Ahí también ve en qué dispositivos tiene la sesión abierta y puede cerrar las demás (por ejemplo, si pierde el celular). Cambiar la contraseña cierra las demás sesiones solo.

Aún no emite guías de remisión: si traslada equipos, las emite desde SOL (Guía de Remisión Electrónica) mientras tanto.

## 6. Operación diaria (tú)

| Qué | Cuándo | Cómo |
|---|---|---|
| Revisar **Estado del sistema** | Una vez al día | `/platform`. Si algo está en rojo, el detalle dice qué hacer. |
| Comprobantes con problemas | Cuando llegue un correo de alerta | `/platform` muestra los rechazados y los pendientes por comercio. |
| Respaldo de la base de datos | Automático, todos los días a las 03:15 (hora de Lima) | Se guarda cifrado en el almacenamiento S3, con 30 días de historial. Manual: `php artisan backup:run`. |
| **Copia fuera de Supabase** | Una vez a la semana | Descarga el último archivo de `backups/` del bucket a tu PC o a otro almacenamiento. Si pierdes el proyecto de Supabase, pierdes también los respaldos que están dentro. |
| Restaurar | Solo en una emergencia | Sobre una base vacía y migrada, con el mismo `APP_KEY`: `php artisan backup:restore --list` y luego `php artisan backup:restore backups/facturatech-AAAAMMDD-HHMMSS.json.gz.enc`. Los XML y CDR no van en el respaldo porque ya están en S3. |
| Dar soporte | Cuando el comercio te pregunte "¿por qué me sale esto?" | `/platform` → **Ver cuenta**: ves su cuenta tal como la ve su administrador, sin pedirle la contraseña. Es solo lectura, dura máximo 1 hora y queda anotado en su **Actividad**. Sal con **Salir del modo soporte**. |
| Cobro anual | Te llega un correo con los comercios por vencer | Registra el pago en `/platform` → **Pagos**; si pagó antes de vencer, el nuevo año empieza al terminar el actual. Si no paga: **Suspender**. No puede emitir comprobantes nuevos, pero conserva y puede consultar los ya emitidos. |

---

## 7. Números: ¿cubre S/ 200 al año?

- **Costo actual: S/ 0.** Render Free, Supabase Free y el monitor gratuito cubren a 1–3 comercios pequeños. Con el monitor activo el servidor no se duerme: un servicio encendido todo el mes usa unas 744 h de las 750 h gratuitas de Render.
- **Riesgos del plan gratuito:** Supabase Free no hace respaldos propios (por eso existe `backup:run`) y Render puede reiniciar el contenedor. Si se reinicia, los comprobantes en cola no se pierden: quedan en la base de datos y `invoices:rescue-pending` los reenvía cada 10 minutos.
- **Cuándo pagar:** con 3–5 comercios, o si uno emite cientos de boletas al día. Un servidor pagado básico cuesta unos US$ 7 al mes (≈ S/ 26). Con la base pagada (unos US$ 25 al mes) tienes respaldos gestionados.
- **Referencia de precios** para vender (ver [`ANALISIS.md`](ANALISIS.md)): las soluciones comerciales cobran entre S/ 70 y S/ 230 al mes. S/ 200 al año (≈ S/ 17 al mes) está muy por debajo. Sirve para el primer cliente; para los siguientes conviene un plan mensual o un anual más alto.

---

## Si algo sale mal

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| Comprobantes en "Pendiente" por más de 10 min | El servidor se durmió o la cola se cayó | `/platform` → Estado del sistema. Revisa el monitor de `/up/db`; reinicia el servicio en Render. |
| Rechazo "certificado no autorizado" o "usuario no autorizado" | Certificado no registrado en SOL, o usuario secundario sin perfil | Corregir en SOL y usar **Reintentar** en el comprobante. |
| No llegan correos | SMTP sin configurar o remitente no verificado | Estado del sistema → Correo. |
| "Alcanzaste el límite de comprobantes" | Cuota mensual agotada | Sube la cuota en `/platform`. |
