# Licitaciones SaaS

Radar diario de licitaciones públicas. **Hito 1:** un comando, una fuente (perfiles alojados en la PLACSP),
un correo y siete ejecuciones diarias comprobadas.

Stack: Laravel 13 + PostgreSQL. Angular, lectura de pliegos con IA y conectores autonómicos vienen después.

## Qué hace `php artisan licitaciones:sincronizar`

1. Lee el feed Atom/CODICE de la PLACSP de **perfiles de contratante alojados**
   (`licitacionesPerfilesContratanteCompleto3.atom`) desde la página más reciente hacia atrás (`rel="next"`).
2. Relee desde el **último avance correcto menos un solape** (3 días por defecto). La primera vez, los últimos 3 días.
3. Guarda cada expediente **una sola vez para todos los clientes**, identificado por **órgano + número + lote**,
   conservando el identificador original (`<entry><id>`) y el enlace al anuncio.
   Campos: órgano, número, lote, CPV (principal y lista), fecha de primera publicación, cierre de ofertas y
   **tres importes por separado**: base sin IVA, base con IVA y valor estimado.
4. Si el anuncio cambia, sube la versión y guarda la anterior en `expediente_versiones`. Si no cambia, no toca nada.
   Las entradas borradas del feed (`at:deleted-entry`) marcan el expediente como anulado, igual que los lotes
   que desaparecen en una versión más reciente del anuncio. Solo se siguen enlaces `next` y redirecciones https a hosts de la PLACSP, y el correo solo enlaza anuncios de la PLACSP.
5. Si la fuente falla (HTTP ≠ 200, timeout, respuesta que no es un feed), la ejecución queda en `sincronizaciones`
   con `estado = error` y el motivo, el comando sale con código ≠ 0 y **el avance no se mueve**.
   «No se pudo consultar» nunca se registra como «no hay licitaciones».
6. Genera avisos por **cliente + expediente + evento** (`nueva`, `modificada:vN`) con una restricción única,
   y envía un solo correo por cliente con los pendientes. Repetir la ejecución no duplica avisos, y un bloqueo
   impide que dos ejecuciones (programada o manual) envíen a la vez. Límite conocido: si el correo sale pero
   falla justo después la escritura de `enviado_at` en la base de datos, la siguiente ejecución lo reenviará.
   Antes de enviar se revalida que el expediente siga publicado, abierto y sin anular, y que el cliente esté activo.

El filtro «menos de 70.000 € sin IVA» lo decide el código (`Filtro::cumple`), comparando céntimos enteros
contra la base **sin IVA**.

Opciones útiles:

```bash
php artisan licitaciones:sincronizar --desde=2026-11-25     # recarga desde una fecha
php artisan licitaciones:sincronizar --sin-avisos           # solo importa
php artisan licitaciones:sincronizar --url=volcado.atom     # empieza por un fichero local
php artisan licitaciones:estado                             # últimas ejecuciones y último avance
```

Las recargas con `--url`, o con un `--desde` posterior al que usaría la ejecución diaria, importan datos pero no
mueven el último avance. El avance nunca retrocede ni pasa de la hora actual, y se guarda en la misma transacción que
el estado de la ejecución.

## Puesta en marcha

```bash
composer install
cp .env.example .env        # rellena DB_* y ALERTAS_EMAIL; configura MAIL_* para enviar de verdad
php artisan key:generate
php artisan migrate
php artisan db:seed         # crea el cliente piloto (ALERTAS_EMAIL) con el filtro < 70.000 € sin IVA
```

### Primera prueba a mano

```bash
php artisan licitaciones:sincronizar
php artisan licitaciones:sincronizar   # la segunda debe dar 0 nuevos, 0 modificados y 0 avisos
php artisan licitaciones:estado
```

### Programarlo

En el servidor, un único cron que llama al scheduler cada minuto desde la carpeta del proyecto:

```cron
* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1
```

Laravel decide cuándo toca (`routes/console.php`): cada día a las `LICITACIONES_HORA` (07:00, hora de Madrid),
sin solaparse, y con la salida en `storage/logs/sincronizacion.log`.
Para comprobar las siete ejecuciones diarias: `php artisan licitaciones:estado --n=7`.

## Tests

Necesitan PostgreSQL (base `licitaciones_test`, ver `phpunit.xml`).

```bash
php artisan test
```

Cubren: doble importación sin avisos duplicados, Reus (28.181,76 € sin IVA), Barcelona en el límite
(57.953,80 € sin IVA entra; 70.124,10 € con IVA no se usa para el filtro), lotes, versiones, entradas antiguas
repetidas, fallo de la fuente sin mover el avance, solape y anulaciones. `tests/Fixtures/placsp_muestra_real.atom`
es un extracto real del feed. Los casos de Reus y Barcelona usan los importes de sus pliegos, pero el resto del
anuncio (número, fechas, identificadores) es de prueba.
