# Reporte de correcciones — Producción Cliente 1 (Ayacucho)

**Rama:** `fix/produccion-cliente-1` (creada desde `main` en `1e24bef`)

---

## 1. Resumen por tarea

- **Tarea 1 (CI en rojo — Inertia case-sensitive):** **Hecho.** Se creó `config/inertia.php` apuntando `page_paths` y `testing.page_paths` a `resource_path('js/pages')` con `ensure_pages_exist => true`, y todos los tests de Inertia pasan.
- **Tarea 2 (Dirección del emisor según ubigeo INEI):** **Hecho.** Se agregaron `departamento`, `provincia` y `distrito` en `companies` con backfill, catálogo INEI de 1,892 ubigeos, buscador por distrito en configuración de empresa, emisión en XML (`Address`) y visualización completa en PDF A4 y ticket 80 mm.
- **Tarea 3 (Certificados `.pfx` antiguos en OpenSSL 3):** **Parcial.** Se habilitó el proveedor `legacy` en `Dockerfile` (`docker/openssl.cnf` + `OPENSSL_CONF`) y se distinguió algoritmo no soportado vs contraseña incorrecta en `CertificateService::installFromPkcs12()` con guía `.pem` + nota en `docs/PRIMER-CLIENTE.md`. Queda pendiente verificar `docker build` en Linux/Render porque Docker no está instalado en este equipo Windows.
- **Tarea 4 (Revisión general sin modificaciones):** **Hecho.** Revisión completada sobre porcentajes de detracción y riesgos de producción en emisión `01`/`03`/`07` y envío a SUNAT (detallado abajo).

---

## 2. Archivos creados y modificados

### Por tarea
- **Tarea 1:**
  - Creado: `config/inertia.php`
  - Modificado: `tests/Feature/UI/InertiaPagesTest.php`
- **Tarea 2:**
  - Creados: `database/data/ubigeos.json`, `database/migrations/2026_12_14_000001_add_ubigeo_location_to_companies.php`, `app/Modules/Tenancy/Services/UbigeoCatalog.php`
  - Modificados: `app/Models/Company.php`, `app/Modules/SunatGateway/Services/GreenterSunatGateway.php`, `app/Http/Controllers/Tenancy/CompanySettingsController.php`, `resources/views/pdf/invoice.blade.php`, `resources/views/pdf/ticket.blade.php`, `resources/views/pdf/quotation.blade.php`, `resources/js/types/index.ts`, `resources/js/pages/settings/Company.tsx`, `tests/Feature/Tenancy/CertificateAndOnboardingTest.php`, `tests/Unit/SunatGateway/GreenterSunatGatewayTest.php`
- **Tarea 3:**
  - Creado: `docker/openssl.cnf`
  - Modificados: `Dockerfile`, `app/Modules/Tenancy/Services/CertificateService.php`, `docs/PRIMER-CLIENTE.md`, `tests/Feature/Tenancy/CertificateAndOnboardingTest.php`

### Salida exacta de `git diff --stat main...HEAD` (antes del commit de este reporte)

```text
 Dockerfile                                         |    6 +-
 .../Tenancy/CompanySettingsController.php          |   23 +-
 app/Models/Company.php                             |   22 +
 .../SunatGateway/Services/GreenterSunatGateway.php |   15 +-
 .../Tenancy/Services/CertificateService.php        |   24 +-
 app/Modules/Tenancy/Services/UbigeoCatalog.php     |   76 +
 config/inertia.php                                 |   49 +
 database/data/ubigeos.json                         | 9462 ++++++++++++++++++++
 ..._14_000001_add_ubigeo_location_to_companies.php |   46 +
 docker/openssl.cnf                                 |   14 +
 docs/PRIMER-CLIENTE.md                             |    2 +
 resources/js/pages/settings/Company.tsx            |   89 +-
 resources/js/types/index.ts                        |   10 +
 resources/views/pdf/invoice.blade.php              |    3 +
 resources/views/pdf/quotation.blade.php            |    3 +
 resources/views/pdf/ticket.blade.php               |    3 +
 .../Tenancy/CertificateAndOnboardingTest.php       |   78 +
 tests/Feature/UI/InertiaPagesTest.php              |    6 +
 .../Unit/SunatGateway/GreenterSunatGatewayTest.php |   49 +
 19 files changed, 9968 insertions(+), 12 deletions(-)
```

*(Además se agrega este reporte en `docs/reportes/REPORTE-correcciones-cliente-1.md` en el commit final de la rama.)*

---

## 3. Decisiones tomadas y fuente del catálogo de ubigeos

- **Fuente del catálogo INEI:** repositorio abierto `jmcastagnetto/ubigeo-peru-aumentado` (`ubigeo_distrito.csv`, codificación oficial INEI de 6 dígitos), transformado a `database/data/ubigeos.json` con **1,892 distritos** en mayúsculas UTF-8 (incluyendo `050101` = `AYACUCHO` / `HUAMANGA` / `AYACUCHO`). Se eligió JSON estático en `database/data/` frente a una tabla adicional para evitar joins extra en runtime y mantener consultas instantáneas en memoria vía `UbigeoCatalog::find()`.
- **Columnas de ubicación en `companies`:** `departamento`, `provincia` y `distrito` se crearon como `nullable` en una migración nueva (`2026_12_14_000001_add_ubigeo_location_to_companies.php`) con backfill automático para registros existentes cuyo `ubigeo` exista en el catálogo, sin romper fábricas ni tests previos.
- **Buscador de ubigeo en `Company.tsx`:** se pasa la lista compacta `ubigeos` desde `CompanySettingsController::edit()` para permitir filtrado instantáneo por distrito, provincia, departamento o código de 6 dígitos y mostrar en tiempo real la ubicación resuelta antes de guardar.
- **OpenSSL legacy:** se colocó `docker/openssl.cnf` en `/etc/ssl/openssl-legacy.cnf` con `OPENSSL_CONF` y verificación en build (`openssl list -providers | grep -qi legacy`) en `Dockerfile`, manteniendo `CertificateService::pkcs12ErrorMessage()` desacoplado para poder testear el mapeo de errores en Pest independientemente del OpenSSL del SO host.

---

## 4. Resultado de los tests, Pint y ESLint

- **`php artisan test --exclude-group=sunat-beta`:**
  ```text
  Tests:    235 passed (2525 assertions)
  Duration: 52.37s
  ```
- **`./vendor/bin/pint --test` (sobre todo el proyecto):**
  ```text
  {"tool":"pint","result":"fail","files":[{"path":"bootstrap\\providers.php","fixers":["fully_qualified_strict_types","single_line_after_imports"]}]}
  ```
  *(Nota: el único archivo reportado es `bootstrap/providers.php`, preexistente en `main` y no modificado en esta rama; todos los archivos PHP creados/editados en esta rama pasaron Pint sin errores).*
- **`npm run lint` (`eslint . --fix`):**
  Salida `0` (0 errores en el proyecto).

---

## 5. Hallazgos de la Tarea 4 (solo análisis, sin modificar código)

1. **Porcentaje de detracción fijo del 12 % (`TaxCalculator`):**
   - En la interfaz actual (`Items/Index.tsx`, `Invoices/Create.tsx`, `Quotations/Create.tsx`), el único código de detracción expuesto es **`020`** (*Demás servicios gravados con el IGV*), cuya tasa oficial SPOT es **12 %** sobre operaciones mayores a S/ 700.00. Para el alcance actual de la interfaz, **el 12 % es correcto**.
   - **Riesgo si se amplían códigos:** `TaxCalculator::calculate()` fija `12.00` de forma constante sin tabla por código de bien/servicio (`019` 10 %, `027`/`030` 4 %, etc.) y conserva el `detractionCode` del último ítem afecto recorrido si una factura mezclara distintos códigos. Si el comercio o integraciones API enviaran otros códigos del Anexo 3, habría que mapear tasas por código.
2. **Otros riesgos de producción observados en emisión `01`/`03`/`07` y envío a SUNAT:**
   - **Imagen Docker y módulo `legacy` sin probar localmente:** al no contar con Docker CLI en Windows, el build de `Dockerfile` (`OPENSSL_CONF=/etc/ssl/openssl-legacy.cnf` y `openssl list -providers`) solo se validará al construir en Render/Linux.
   - **Consulta CDR (`1033`) en producción:** `GreenterSunatGateway::consultCdr()` requiere que el usuario SOL secundario del comercio tenga habilitado el servicio de consulta CDR en SUNAT; si falla con permisos insuficientes ante un `1033`, la recuperación automática no obtendrá el ZIP.
   - **Tipo de cambio en facturas USD con detracción:** en `/invoices/create` el tipo de cambio se difiere desde SUNAT (`ExchangeRate::today()`). Si SUNAT demora o falla, el usuario debe verificar manualmente el valor antes de emitir para que el umbral de S/ 700 y el monto en soles de detracción sean exactos.
   - **Pruebas en vivo `FE_BETA` (`--group=sunat-beta`):** el servidor público `e-beta.sunat.gob.pe` ha devuelto `0102 (HTTP 401)` intermitente con `20000000001MODDATOS` en ráfagas consecutivas; conviene validar manualmente con el RUC y CDT real del cliente en Beta antes de cambiar a `FE_PRODUCCION`.

---

## 6. Pendiente / pruebas manuales recomendadas

1. Verificar el build de `Dockerfile` al desplegar en Render (confirmar que `openssl list -providers` activa `legacy`).
2. Subir un certificado `.pfx` real del comercio de Ayacucho en entorno **Beta** (`/settings/company`), verificar `050101` (`AYACUCHO - HUAMANGA - AYACUCHO`) en XML, PDF A4 y ticket 80 mm, y emitir una boleta/factura de prueba antes de pasar a **Producción**.
3. Ejecutar `./vendor/bin/pint bootstrap/providers.php` en una tarea aparte si se requiere que CI de Pint en `main` pase al 100 % sin tocar este archivo fuera de alcance.

---

## 7. Commits y rama

- **Rama:** `fix/produccion-cliente-1`
- `5052991` — `fix: configure inertia page paths to resources/js/pages for CI`
- `18c4802` — `fix: resolve emitter departamento/provincia/distrito from INEI ubigeo`
- `ab8550c` — `fix: enable OpenSSL legacy provider in Docker and detect legacy PFX errors`
- *(Commit final de este reporte agregado a continuación en `fix/produccion-cliente-1`.)*
