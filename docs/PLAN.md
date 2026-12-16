# berta-web — Plan de trabajo

Plan para implementar la [arquitectura](ARQUITECTURA.md) por fases. Cada fase termina con sus pruebas pasando y un
commit. El contrato con BERTA (opciones, marcas de progreso, JSON, ficheros de salida) está en
[BERTA-INTERFAZ.md](BERTA-INTERFAZ.md): léelo antes de escribir `lib/Berta.php` o el worker.

## Fase 0 — Cambios en BERTA (hecha)

BERTA `ef2694a` (PR #3): `--progress`, `-l --json`, `--cache-dir`, `-k … --rdb-dir … --json`, la resolución del
screening junto al `.rdb`, y `-2` sin `-1` no escribe la monoradar. Comprobaciones W1–W6 en
`berta/tests/verify_fixes.php`. El submódulo `berta/` ya apunta a ese commit
(`php berta/main.php -h | grep -- --progress` da una línea, tras `composer install` dentro de `berta/`).

Antes de empezar cada fase, actualizar BERTA a la última versión (BERTA-INTERFAZ §1) y adaptar este plan y el
contrato a lo que haya cambiado.

## Fase 1 — Cola y worker (sin interfaz)

### Tareas

1. `config.example.php` (en git) y `config.php` (fuera de git), que devuelve un array:

   ```php
   return [
       'berta'          => 'berta/main.php',     // relativo a la raíz de berta-web
       'sassc'          => 'berta/spain.tsk',    // solo lectura; contiene radar_data.rbk/
       'datos'          => 'datos',              // proyectos/, trabajos/, cache/
       'php'            => PHP_BINARY,
       'pasos_defecto'  => '0,400,10',
       'retencion_dias' => 30,
       'cache_max_gb'   => 5,
       'consulta_ms'    => 2000,                 // intervalo de consulta del progreso en el navegador
   ];
   ```

   `lib/Config.php` lo carga y resuelve todas las rutas a absolutas desde la raíz del proyecto (`dirname(__DIR__)`).
2. `lib/Ficheros.php`: `escribirAtomico()` (temporal en el mismo directorio y `rename()`), `leerJson()`,
   `escribirJson()`, `borrarArbol()`, `idTrabajo()` (`AAAAMMDD-HHMMSS-<6 hex aleatorios>`, UTC: ordenable = FIFO).
3. `lib/Nombres.php`: validación `^[a-z0-9][a-z0-9_.-]{0,63}$` de proyectos y sensores (`-psr` es un sufijo
   válido), y la normalización de nombres que hace BERTA con `Site` (ver BERTA-INTERFAZ §3).
4. `lib/Berta.php`: ejecuta BERTA con `proc_open` y un array de argumentos.
   - `listar(string $dir): array` → `-l --json -d $dir` con `BERTA_JIT=0`.
   - `importarScreening(string $scr, string $dirDestino): array` → `-k --rdb-dir --json`.
   - `argumentosCalculo(array $trabajo, string $dirTrabajo): array` → el array completo para el cálculo.
   - Error de BERTA → excepción con la última línea `E>` del stderr como mensaje. También es error una salida
     de `--json` que no se pueda decodificar aunque el código de salida sea 0 (con un directorio sin `.rdb`, `-l`
     escribe `ERROR …` por stdout y sale con 0: BERTA-INTERFAZ §2).
   - Rutas siempre absolutas en los argumentos (`-d`, `-O`, `--cache-dir`, `--rdb-dir`): las rutas de `-l --json`
     salen tal como se pasa `-d`.
5. `lib/Sensores.php` (fase 1, solo SASSC): sensores de SASSC con `-l --json`, en caché en `datos/sassc.json`, que se
   renueva si cambia la fecha del directorio `radar_data.rbk` de SASSC. Los sensores con `screening_existe: false`
   se listan, pero no se pueden calcular (en SASSC real los hay: `screening: ""` o una ruta que es un directorio).
6. `lib/Cola.php`:
   - `encolar(array $peticion): string` valida (proyecto, sensores existentes, pasos `min,max,paso` enteros con
     `0 ≤ min ≤ max ≤ 600` y `paso ≥ 1`, al menos uno de `-1`/`-2`, todos con screening existente), crea `trabajos/<id>/` con `trabajo.json`,
     `estado.json` (`encolado`) y la instantánea `entrada/radar_data.rbk/` (ARQUITECTURA §4.3), y por último
     `cola/<id>`.
   - `reclamar(): ?string` → el `cola/<id>` más antiguo, con `rename()` a `curso/<id>`. Si el `rename()` falla, otro
     worker se lo llevó: probar el siguiente.
   - `listar()`, `estado(id)`, `cancelar(id)` (en cola: borrar marcador y marcar `cancelado`; en curso: crear
     `cancelar`), `borrar(id)` (solo terminados, fallidos o cancelados).
7. `bin/berta-worker.php`: bucle infinito.
   - Al arrancar: recuperación de `curso/` (PID muerto → `fallido`, motivo «interrumpido»).
   - Cada segundo: `reclamar()`. Con un trabajo: lanzar BERTA en un grupo de procesos propio (`setsid` como primer
     elemento del array de `proc_open`: así el PID de `proc_get_status()` es también el del grupo), directorio actual =
     directorio del trabajo, stdout → marcas, stderr → `log.txt`.
   - Estado (como mucho una escritura por segundo): `niveles`, `procesos`, `terminados`, `en_curso` (niveles con
     su sensor), `inicio`, `eta_s` (lineal con los terminados), `pid`.
   - `cancelar` presente → SIGTERM al grupo y, si a los 10 s sigue vivo, SIGKILL.
   - Al salir BERTA: código 0 → `terminado` con la lista de KMZ (rutas relativas a `salida/`, con su tamaño);
     cancelado → `cancelado`; otro código → `fallido` con la última línea `E>` del log. Borrar `curso/<id>`.
     Cancelado o fallido se decide por la existencia de `cancelar`, no por el código: BERTA parado con SIGTERM sale
     con 255, igual que un error. Un trabajo terminado puede no tener ningún KMZ (niveles sin cobertura, p. ej.
     `-s 0`): la interfaz lo dice en vez de ofrecer un ZIP vacío.
   - SIGTERM al worker: para el trabajo en curso (como si se cancelara) y sale.
8. `bin/encolar.php`: encola desde la línea de comandos (`php bin/encolar.php -r "barajas paracuellos1" -s 100,140,20
   -2`) y muestra el progreso leyendo `estado.json` hasta que termina.

### Formato de los ficheros

`trabajo.json`:

```json
{"id": "20261215-221500-a1b2c3", "creado": "2026-12-15T22:15:00Z", "proyecto": "SASSC",
 "sensores": ["barajas", "paracuellos1"], "pasos": {"min": 0, "max": 400, "paso": 10},
 "mono": true, "multi": true, "cono": false}
```

`estado.json`:

```json
{"estado": "en_curso", "niveles": 41, "procesos": 4, "terminados": [0, 10, 20],
 "en_curso": {"30": "paracuellos1", "40": null}, "inicio": "2026-12-15T22:15:03Z", "eta_s": 312,
 "fin": null, "pid": 12345, "error": null, "kmz": []}
```

`estado` ∈ `encolado`, `en_curso`, `terminado`, `fallido`, `cancelado`.

### Criterios de aceptación

- `php bin/encolar.php -r "barajas paracuellos1" -s 100,140,20 -2` con el worker en marcha termina en `terminado`,
  con los KMZ de MULTI, sin `MONO/` (no lleva `-1`) y el progreso 3/3. Con `-1 -2`, MONO y MULTI.
- Dos trabajos encolados seguidos se ejecutan en orden, uno detrás de otro.
- Cancelar un trabajo largo (`-s 0,400,10`, 10 sensores) lo deja en `cancelado` en menos de 15 s, sin procesos
  `main.php` vivos (`pgrep -f berta/main.php`).
- Matar el worker (`kill -9`) a mitad de trabajo y arrancarlo de nuevo deja ese trabajo `fallido` («interrumpido») y
  sigue con la cola.
- Pruebas en `tests/` (PHP puro, sin framework: un `tests/run.php` que ejecuta cada `tests/test_*.php` sobre un
  `datos/` temporal) para `Nombres`, `Ficheros`, `Cola` (encolar, reclamar concurrente con dos procesos, cancelar)
  y un cálculo real corto de extremo a extremo.
- `tests/test_contrato_berta.php`: comprueba contra el BERTA del submódulo todo lo que berta-web da por hecho
  (BERTA-INTERFAZ): campos de `-l --json`, `-k` que valida y no escribe nada si falla, las marcas de `--progress`,
  `-2` sin `MONO/`, la caché con la firma en el nombre, y SIGTERM al grupo que no deja procesos. Es lo que avisa de
  que una versión nueva de BERTA ha cambiado algo.

## Fase 2 — Interfaz mínima con SASSC

### Tareas

1. `public/api/` (JSON, `Content-Type: application/json`, errores `{"error": "..."}` con 4xx/5xx):
   `sensores.php` (GET, solo SASSC), `trabajos.php` (GET, POST, DELETE), `descargar.php`.
2. `descargar.php?id=` → ZIP al vuelo con `ZipArchive` en un temporal y `readfile()` (o el módulo
   `X-Accel-Redirect` de nginx en producción). KMZ en modo *store* (`ZipArchive::CM_STORE`). Nombre:
   `berta-<id>.zip`. Mete todo lo que hay en `salida/` (sin `-1`, BERTA no escribe `MONO/`). `&f=<ruta>` → un KMZ suelto: validar que la ruta,
   ya resuelta, está dentro de `salida/` del trabajo.
3. Librerías en `public/vendor/<librería>-<versión>/`, copiadas a mano desde sus distribuciones oficiales
   (sin npm en el repo). `public/vendor/README.md` con versión, URL de origen y licencia de cada una:
   - Bootstrap 5.3 (css + js bundle)
   - Tabulator 6 (css + js)
   - Leaflet 1.9 (css + js + imágenes)
4. `public/index.html` + `public/js/*.js` (módulos ES, sin compilar):
   - `api.js`: `fetch` con manejo de errores común.
   - `sensores.js`: tabla Tabulator (nombre, tipo, alcance NM, cono, procedencia) con filtro y selección múltiple;
     mapa Leaflet con un marcador por sensor y su círculo de alcance; seleccionar en uno marca en el otro.
   - `calculo.js`: pasos (mín, máx, paso; por defecto los de `config.php`), casillas `-1`, `-2` (marcada) y `-c`,
     botón Calcular (deshabilitado sin sensores, o con `-2` y menos de 2 sensores).
   - `trabajos.js`: lista de trabajos con estado, barra de progreso (terminados/niveles), niveles en curso, tiempo
     restante, y botones cancelar, borrar, descargar ZIP y ver la lista de KMZ. Consulta cada `consulta_ms` mientras
     haya trabajos en cola o en curso, y cada 30 s si no.
5. Mapa base sin conexión: `berta/tests/measurements/data/iberia-basemap.json` (Natural Earth, dominio público:
   tierra y fronteras, recortado a −14..10° E, 32..48° N) convertido a GeoJSON en `public/data/`. **No cubre
   Canarias**: si SASSC tiene radares allí, generar uno más amplio a partir de Natural Earth 1:50m y anotarlo en
   `public/vendor/README.md`.
6. Textos de la interfaz en español. Números con formato español (coma decimal).

### Criterios de aceptación

- `php -S 127.0.0.1:8080 -t public` sirve la aplicación. Sin conexión a internet funciona igual (ninguna URL
  externa en el HTML ni en el JS: `grep -rn "https\?://" public/ --include=*.html --include=*.js` solo encuentra
  comentarios o `vendor/`).
- Seleccionar 2 sensores, calcular `-s 100,140,20 -2`, ver la barra avanzar y descargar un ZIP con los KMZ.
- Cancelar desde la interfaz funciona.

## Fase 3 — Proyectos

### Tareas

1. `lib/Proyectos.php`: listar, crear, renombrar (`rename()` del directorio; error si el destino existe), borrar
   (borrado recursivo), restablecer (vaciar `sensores/`), `proyecto.json` (nombre visible, descripción, fechas,
   procedencia por sensor).
2. `lib/Sensores.php`: sensores efectivos de un proyecto = SASSC + `proyectos/<p>/sensores/` (gana el del proyecto).
   Cada sensor con `procedencia` (`sassc`, `sassc-modificado`, `subido`) y `oculta` (nombre del de SASSC que tapa).
3. Cambiar el alcance (en NM, `0 < alcance ≤ 500`):
   - Sensor de SASSC: copiar su `.rdb` a `sensores/<base>.rdb` y su screening a `sensores/<base>.scr`, poner
     `screening: "<base>.scr"` y el alcance nuevo. `<base>` es el nombre del `.rdb` (sin `-psr`).
   - Para `<base>-psr` se cambia `primaryMaximumRange` del `.rdb` `<base>`; para el resto,
     `secondaryMaximumRange`.
   - Sensor del proyecto: reescribir su `.rdb` (temporal y `rename()`).
   - Solo se toca la línea del alcance (y `screening:` al copiar): el resto del `.rdb` queda igual.
4. Renombrar un sensor del proyecto: renombrar `.rdb` y `.scr`, actualizar `screening:`. Error si el nombre nuevo ya
   existe en el proyecto. Un `.rdb` con primario renombra sus dos sensores (`x` y `x-psr`).
5. Borrar o restablecer un sensor del proyecto: borrar `.rdb` y `.scr`; si ocultaba a uno de SASSC, vuelve a verse.
6. API `proyectos.php` y `sensores.php` completas (ARQUITECTURA §6) e interfaz: selector de proyecto, modales de
   crear, renombrar y borrar con confirmación, y edición del alcance en la tabla.
7. `SASSC` es un pseudoproyecto de solo lectura: la API rechaza cambios en él con 409, y `SASSC` no se puede usar
   como nombre de proyecto.

### Criterios de aceptación

- Cambiar el alcance de `barajas` en un proyecto no modifica nada bajo el directorio de SASSC (comprobar con
  `find <sassc> -newer <marca>`), y el cálculo de ese proyecto usa el alcance nuevo (otra área en el KMZ).
- Restablecer el proyecto vuelve a los sensores de SASSC.
- Un trabajo encolado antes de modificar o borrar el proyecto calcula con los sensores que había al encolarlo.

## Fase 4 — Subida de screenings v2

### Tareas

1. `POST api/sensores.php?p=<proyecto>` (multipart, campo `screening`): tamaño máximo en `config.php`
   (`subida_max_mb`, por defecto 50; ajustar también `upload_max_filesize`, `post_max_size` y, en nginx,
   `client_max_body_size`).
2. Validar con BERTA en un directorio temporal dentro de `datos/` (`datos/tmp/`, en el mismo sistema de ficheros que
   `proyectos/`, para que el paso 4 sea un `rename()`) (`-k <subido> --rdb-dir <tmp> --json`). Error → 422 con el mensaje
   de BERTA. Bien → nombre del sensor.
3. Si el nombre ya existe en el proyecto → 409 con el nombre; la interfaz pregunta y repite con `&sustituir=1`.
   Si coincide con uno de SASSC, se sube y lo oculta (la interfaz lo avisa).
4. Mover `<nombre>.rdb` y `<nombre>.scr` del temporal a `sensores/` (primero el `.scr`).

### Criterios de aceptación

- Subir `berta/spain.tsk/radar_data.rbk/sesolles_EGM96_k.scr` crea el sensor `exp_le_sesolles` en el proyecto y se
  puede calcular.
- Un screening versión 1 (p. ej. `barajas.scr`) o con un obstáculo mal formado se rechaza con el mensaje de BERTA y
  no deja ficheros.

## Fase 5 — Mejoras e instalación

1. Vista previa de un KMZ en el mapa: JSZip + `@tmcw/togeojson` (copiadas en `vendor/`).
2. `bin/berta-web-limpieza.php`: borra los trabajos terminados, fallidos o cancelados con más de `retencion_dias`, y
   los ficheros más antiguos de `datos/cache/` si pasa de `cache_max_gb`.
3. `systemd/berta-worker@.service` (usuario del servidor web, `Restart=always`, `KillMode=mixed`,
   `TimeoutStopSec=30`) y `systemd/berta-web-limpieza.{service,timer}` (diario).
4. `docs/INSTALACION.md`: nginx + PHP-FPM (`root …/public`, `location /api/` a PHP-FPM, bloquear el acceso a
   todo lo que no esté en `public/`, `client_max_body_size`, `fastcgi_read_timeout` para las descargas grandes),
   permisos de `datos/` (escritura para el usuario de PHP-FPM y del worker, que deben ser el mismo), y
   actualización de BERTA (BERTA-INTERFAZ §1).

## Convenciones

- PHP 8.3, `declare(strict_types=1);`, sin frameworks ni dependencias de Composer en berta-web (BERTA tiene las
  suyas dentro de `berta/`).
- JavaScript en módulos ES, sin compilación ni npm. Librerías de terceros solo en `public/vendor/`.
- Ninguna ruta del usuario va a un shell: `proc_open` con array. Todo nombre que llega de la web pasa por
  `Nombres::validar()` antes de formar una ruta.
- Toda escritura en `datos/` es atómica (temporal y `rename()`).
- El log de BERTA no se interpreta (solo se muestra). El progreso sale de las marcas de stdout.
- Textos de la interfaz en español; código y comentarios en español, como BERTA.
