# Cómo crece FacturaTech: de 1 a cientos de comercios

La aplicación está hecha para crecer **sin reescribir código**: se cambia la infraestructura (más servicios, planes pagados), no la app. Esta guía dice qué hacer y cuándo.

## Lo que ya está preparado en el código

| Pieza | Qué hace | Por qué importa al crecer |
|---|---|---|
| Multiempresa en una sola base | Cada dato lleva `company_id` y un filtro global; índices por empresa en todas las tablas grandes | Un comercio nuevo es una fila, no un servidor nuevo |
| Listado de comprobantes paginado | 25 por página; la búsqueda (serie-número, cliente, RUC/DNI, sin importar tildes) y el filtro de estado se resuelven en la base | Un comercio con 50 000 comprobantes abre la lista igual de rápido que uno con 10 |
| Reporte de ventas | Totales calculados con una sola consulta SQL; el CSV se genera por bloques de 500 | No se carga el mes entero en memoria |
| Panel de plataforma | Estadísticas por empresa con consultas por índice (solo el mes actual y los pendientes) | El costo crece con los documentos del mes, no con la historia |
| Cola `sunat` dedicada | Los envíos a SUNAT tienen su propia cola, atendida primero (`--queue=sunat,default`) | Correos y otras tareas nunca retrasan un envío |
| Rescate acotado | Cada 10 min reencola hasta 2000 pendientes, los más antiguos primero, y no los vuelve a tocar por 15 min | Si SUNAT se cae un día, la cola no se llena de duplicados |
| Tareas programadas seguras | `onOneServer` + `withoutOverlapping` | Durante un deploy pueden convivir dos programadores sin enviar ni alertar dos veces |
| Respaldo por streaming | Bloques cifrados de 500 filas, foto consistente de la base, archivo temporal y subida por stream | La memoria no crece con la base (antes cargaba todo en RAM) |
| Una imagen, varios roles | `CONTAINER_ROLE=all \| web \| worker \| scheduler \| worker+scheduler` y `QUEUE_WORKERS=N` | Escalar es duplicar servicios con otra variable, no cambiar el Dockerfile |

## Etapas

### Etapa 1: piloto y primeros clientes (1–5 comercios) — S/ 0 al mes

Lo que está en `render.yaml`: **un** servicio Render Free con `CONTAINER_ROLE=all` (web + 1 worker + programador) y Supabase Free.

- Obligatorio: el monitor externo a `/up/db` cada 10–14 min (ver [DEPLOY.md](../DEPLOY.md), Paso 3). Sin él, el servidor se duerme y con él la cola, los reintentos y el respaldo.
- Mira **/platform → Estado del sistema** una vez al día.
- Capacidad aproximada: un worker envía unos 1 000–3 000 comprobantes por hora a SUNAT. El límite real de esta etapa es la RAM (512 MB) y los 500 MB de Supabase Free, no la cola.

**Pasa a la etapa 2 cuando** ocurra cualquiera de estas cosas: tengas más de 5 comercios pagando, la base supere unos 350 MB (Supabase → Database → Usage), o "Estado del sistema" muestre la cola o el programador en rojo más de una vez por semana.

### Etapa 2: negocio en marcha (5–50 comercios) — unos US$ 40–50 al mes

1. **Base de datos: Supabase Pro** (aprox. US$ 25/mes): 8 GB, respaldos diarios del propio Supabase y sin pausas por inactividad. El respaldo propio de la app se mantiene como segunda copia.
2. **Separa la web del trabajo de fondo** en Render (planes Starter, aprox. US$ 7/mes cada uno):
   - Servicio **web**: el actual, con `CONTAINER_ROLE=web`. Ya no necesita el monitor para mantenerse despierto.
   - Servicio **Background Worker** nuevo, misma imagen y mismas variables, con `CONTAINER_ROLE=worker+scheduler` y `QUEUE_WORKERS=2`.
   - Para no copiar variables a mano, muévelas a un **Environment Group** de Render y enlázalo a ambos servicios.
3. Quita el monitor externo (ya no hace falta) o déjalo solo como alerta de caída.

Fragmento de `render.yaml` para esta etapa (el resto de variables, en el Environment Group):

```yaml
services:
  - type: web
    name: facturatech-peru
    runtime: docker
    plan: starter
    healthCheckPath: /up
    envVars:
      - key: CONTAINER_ROLE
        value: web
      - fromGroup: facturatech-env
  - type: worker
    name: facturatech-worker
    runtime: docker
    plan: starter
    envVars:
      - key: CONTAINER_ROLE
        value: worker+scheduler
      - key: QUEUE_WORKERS
        value: "2"
      - fromGroup: facturatech-env
```

Solo el servicio web ejecuta las migraciones; el worker espera a que terminen antes de arrancar.

### Etapa 3: muchos comercios (50+) — según uso

Aplica solo lo que el panel muestre como cuello de botella:

- **Más envíos a SUNAT:** sube `QUEUE_WORKERS` o agrega otro servicio con `CONTAINER_ROLE=worker`. Nunca más de un programador en total: los demás workers van con `worker`, no con `worker+scheduler`.
- **Más tráfico web:** sube el plan del servicio web o aumenta sus instancias. Las sesiones y la caché están en la base, así que cualquier instancia atiende a cualquier usuario.
- **Base con mucha carga:** pasa caché, sesiones y cola a Redis (`CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, más las variables `REDIS_*`). La app no cambia.
- **Muchas conexiones a la base:** con varias instancias web, usa el *Transaction pooler* de Supabase (puerto 6543) con `DB_EMULATE_PREPARES=true`.
- **Respaldos:** activa *Point-in-time recovery* en Supabase. El respaldo diario de la app sigue sirviendo para mudarte de proveedor.

## Qué no hay que tocar al crecer

- La numeración, la firma y el envío funcionan igual con 1 o con 20 workers: cada comprobante se numera dentro de una transacción con bloqueo por serie, y un mismo comprobante nunca se envía dos veces a la vez.
- Los comprobantes ya emitidos están protegidos por un trigger en la base: ni un worker, ni una migración, ni un error humano puede alterarlos.
- Las pruebas en beta se guardan aparte (`sunat_env`) y no cuentan en reportes, cuotas ni estadísticas.

> Los precios son aproximados; revisa los vigentes en render.com/pricing y supabase.com/pricing antes de cambiar de plan.
