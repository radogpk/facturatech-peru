# Despliegue gratuito en la nube ($0/mes, sin tarjeta)

Arquitectura recomendada para 1 cliente en producción inicial:

1. **Base de datos y archivos:** **Supabase (Free Tier)**
   - **PostgreSQL 17** gestionado (hasta 500 MB).
   - **Supabase Storage (S3 privado)** (hasta 1 GB) para guardar certificados `.pem`, XML firmados y CDR `.zip` sin perder datos cuando el contenedor se reinicie.
2. **Aplicación web + Cola SUNAT + Scheduler + PDF:** **Render (Web Service Free con Docker)**
   - Ejecuta `nginx + php-fpm + queue:work + schedule:work` en un solo contenedor Docker.
   - Incluye HTTPS automático (`https://tu-app.onrender.com`) compatible con PWA móvil/tablet/PC.

---

## Paso 1: Configurar Supabase (Postgres + Storage S3)

1. Crea (o activa) un proyecto en **Supabase** en la región **`sa-east-1` (São Paulo)** (la más cercana a Perú).
2. En **Project Settings → Database → Connect**, copia los datos del **Session pooler** (puerto `5432`, compatible con IPv4):
   - `DB_HOST`: `aws-0-sa-east-1.pooler.supabase.com` (o el host de tu Session Pooler)
   - `DB_PORT`: `5432`
   - `DB_DATABASE`: `postgres`
   - `DB_USERNAME`: `postgres.<project-ref>`
   - `DB_PASSWORD`: tu contraseña de base de datos
   - `DB_SSLMODE`: `require`
3. En **Storage → Buckets**, crea un bucket **privado** llamado `cpe-storage` (desmarca *Public bucket*).
4. En **Storage → Settings → S3 Access Keys**, genera una clave S3 y anota:
   - `AWS_ACCESS_KEY_ID`
   - `AWS_SECRET_ACCESS_KEY`
   - `AWS_ENDPOINT`: `https://<project-ref>.storage.supabase.co/storage/v1/s3`
   - `AWS_DEFAULT_REGION`: `sa-east-1`
   - `AWS_BUCKET`: `cpe-storage`
   - `AWS_USE_PATH_STYLE_ENDPOINT`: `true`

---

## Paso 2: Desplegar en Render Free (Docker)

1. Sube este repositorio a GitHub.
2. En [Render](https://render.com), elige **New + → Blueprint** (lee `render.yaml`) o **Web Service → Docker**.
3. En **Environment Variables**, completa:
   - `APP_KEY`: genera uno local con `php artisan key:generate --show` (ej. `base64:...`).
   - `APP_URL`: `https://tu-servicio.onrender.com` (sin `/` al final).
   - Las variables `DB_*` y `AWS_*` del Paso 1.
   - `FILESYSTEM_DISK=s3` y `CPE_STORAGE_DISK=s3`.
   - Opcional consulta RUC/DNI externa: `PERU_API_BASE_URL` y `PERU_API_TOKEN`.
4. Al desplegar, el contenedor ejecuta automáticamente `migrate --force`, compila cachés de Laravel y arranca la web PWA, `queue:work` y `schedule:work`.

---

## Paso 2b: Dar de alta comercios y conectar la app de delivery

El registro público está cerrado (`REGISTRATION_ENABLED=false`). Para cada comercio:

1. En **/platform → Invitar un comercio nuevo** escribe el nombre y el correo del dueño. Le llega un correo para crear su contraseña y además ves el enlace en pantalla para mandarlo por WhatsApp. Si vence, genera otro con **Nuevo enlace**. (Sin panel también sirve `php artisan users:create dueño@comercio.pe --name="Nombre"` en la Shell de Render.)
2. El dueño entra y el dashboard le muestra los **primeros pasos**: registrar la empresa, subir certificado y usuario SOL, emitir una boleta de prueba en beta y pasar a producción.
3. En **Integraciones / API** crea un token para la app de delivery y, si la app lo soporta, registra la URL del webhook.
4. El dueño suma a sus cajeros desde **Equipo**, sin pasar por ti.

La referencia de la API está en [`docs/API.md`](docs/API.md).

### Tu panel de plataforma

1. Crea tu usuario (o usa uno existente) y dale acceso: `php artisan users:platform-admin tu@correo.pe`.
2. Entra a `/platform`: verás todos los comercios, su uso del mes, los comprobantes con problemas y los botones **Suspender / Reactivar**.
3. Un comercio suspendido no puede emitir comprobantes nuevos (web ni API), pero sus comprobantes ya emitidos se siguen enviando a SUNAT y puede consultarlos.

### Correo de alertas

Los administradores de cada comercio reciben un correo cuando SUNAT rechaza un comprobante, cuando uno vence su plazo sin enviarse, y un resumen cuando hay comprobantes que vencen en menos de 24 horas. Para que lleguen, configura un SMTP en Render (por ejemplo, el plan gratuito de un proveedor de correo transaccional):

- `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION=tls`
- `MAIL_FROM_ADDRESS` (un correo de tu dominio verificado en el proveedor) y `MAIL_FROM_NAME`

Sin estas variables los correos solo se escriben en el log.

---

## Paso 3: Evitar pausas del plan gratuito (Opcional, $0)

- **Render Free** suspende el servicio tras **15 minutos sin tráfico** (~15–30 s en despertar en la primera visita del día).
- **Supabase Free** pausa la base de datos tras **7 días seguidos sin ninguna consulta SQL**.
- Si deseas mantener ambos activos en horario laboral sin costo:
  - Configura un monitor gratuito (por ejemplo, **cron-job.org** o **UptimeRobot**) haciendo `GET` cada 10–14 minutos a `https://tu-servicio.onrender.com/up/db`.
  - Esto responde `{"ok":true}` ejecutando `SELECT 1` en Postgres, sin exponer datos de la empresa.

---

## Alternativas gratuitas / bajo costo

- **Railway (Free Plan):** $5 de prueba por 30 días (sin tarjeta) y luego $1/mes de crédito gratuito (duerme por inactividad). También compatible directo con este `Dockerfile`.
- **Oracle Cloud Always Free VPS:** $0/mes permanente y sin apagado por inactividad (requiere tarjeta para verificación de identidad y configurar Docker en Ubuntu).
