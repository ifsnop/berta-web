# berta-web — Arquitectura

Interfaz web sobre [BERTA](https://github.com/ifsnop/berta) para calcular coberturas multiradar y descargar
colecciones de KMZ.

Estado: **validada** (2026-12-15). Cambios necesarios en BERTA: hechos (§8). Plan de trabajo: [PLAN.md](PLAN.md).
Contrato con BERTA (opciones, marcas, JSON, ficheros): [BERTA-INTERFAZ.md](BERTA-INTERFAZ.md).

## 1. Decisiones de partida

| Tema | Decisión |
|---|---|
| Repositorio | Propio y público (`github.com/ifsnop/berta-web`). BERTA va **dentro** del proyecto como submódulo git en `berta/`, fijado a un commit, y se ejecuta como programa (`berta/main.php`). |
| Servidor web | nginx + PHP-FPM en producción. En desarrollo, `php -S` (servidor integrado de PHP). |
| Lenguajes | PHP 8.3 en el servidor, JavaScript (módulos ES) en el navegador. Sin compilación ni frameworks tipo Vue. |
| Librerías | Copiadas en el repo (`public/vendor/`): sin acceso a internet en ejecución. |
| Persistencia | Solo directorios y ficheros del disco. Sin base de datos. |
| Usuarios | Sin inicio de sesión. Todos los que acceden ven y pueden modificar todo. |
| Datos SASSC | Directorio de **solo lectura**: definiciones de radar (`.rdb`) y screenings (`.scr`). Nunca se escribe en él. |
| Proyecto | Conjunto de sensores con nombre propio guardado en disco. Sus sensores ocultan a los de SASSC con el mismo nombre. |
| Screenings subidos | Solo formato **versión 2**. Generan un sensor nuevo con el nombre que trae el screening. |
| Opciones de cálculo | `-s` (por defecto `0,400,10`), `-2`, `-1`, `-c`, todas elegibles por el usuario. `-j auto` siempre. |
| Despliegue | Todo en la misma máquina. Las rutas de la configuración son relativas a la raíz de `berta-web`. |
| Datos SASSC | Ruta en `config.php` (`sassc`). En desarrollo, `berta/spain.tsk` (los datos de ejemplo de BERTA). |

## 2. Visión general

```
 Navegador (HTML + JS con módulos ES)
   │  fetch JSON; consulta del progreso cada 2 s
   ▼
 API PHP (public/api/*.php)              ← solo lee y escribe ficheros, nunca calcula
   │  deja el trabajo en la cola
   ▼
 datos/trabajos/cola/<id>
   ▲  el worker lo reclama con un rename() atómico
   │
 Worker PHP CLI (bin/berta-worker.php, servicio systemd)
   │  proc_open([php, berta/main.php, -2, -s, 0,400,10, -d entrada/, -O salida/,
   │             --cache-dir datos/cache, -j, auto, --progress])
   ▼
 BERTA → KMZ en datos/trabajos/<id>/salida/{MONO,MULTI}
```

La generación del interfaz es independiente del cálculo. La API responde en milisegundos y los cálculos siguen
aunque se reinicie el servidor web. Se pueden encolar trabajos en cualquier momento.

## 3. Almacenamiento en disco

```
berta-web/
├── config.php                  rutas relativas: berta, sassc, datos; retención; nº de workers
└── datos/                      (fuera de git)
    ├── proyectos/<proyecto>/
    │   ├── proyecto.json       nombre visible, descripción, fechas, procedencia de cada sensor
    │   └── sensores/
    │       ├── <sensor>.rdb    definición del sensor del proyecto
    │       └── <sensor>.scr    su screening (subido, o copiado de SASSC al cambiar el alcance)
    ├── trabajos/
    │   ├── cola/<id>           marcador vacío; id = fecha UTC + aleatorio (orden = FIFO)
    │   ├── curso/<id>          marcador de un trabajo reclamado por un worker
    │   └── <id>/
    │       ├── trabajo.json    petición: proyecto, sensores, -s, -1/-2/-c, fecha
    │       ├── estado.json     estado, fase, nivel y sensor actuales, hechos/total, ETA, error, PID
    │       ├── entrada/radar_data.rbk/   instantánea de los sensores usados (ver §4.3)
    │       ├── log.txt         stderr de BERTA
    │       ├── cancelar        si existe, el worker para el trabajo
    │       └── salida/{MONO,MULTI}/…kmz
    └── cache/                  caché de BERTA, compartida por todos los trabajos
```

- **Escrituras atómicas.** Todo se escribe en un temporal y luego se hace `rename()` (JSON de estado, proyectos
  y sensores). Reclamar un trabajo es un `rename()` de `cola/<id>` a `curso/<id>`: no hacen falta bloqueos.
- **Nombres.** Los proyectos y sensores se validan con `^[a-z0-9][a-z0-9_.-]{0,63}$`. Así el nombre es a la vez
  directorio o fichero, y no permite saltar de ruta.

## 4. Sensores y proyectos

### 4.1 Resolución de sensores

Los sensores de un proyecto son los de SASSC más los del proyecto. **Si coinciden en nombre, gana el del
proyecto**, que oculta al de SASSC. El pseudoproyecto `SASSC` (solo lectura) muestra únicamente los de SASSC.

| Acción | Efecto en disco |
|---|---|
| Cambiar el alcance de un sensor de SASSC | Copia su `.rdb` a `sensores/<nombre>.rdb` y su screening a `sensores/<nombre>.scr`, cambia el alcance en la copia y su línea `screening:` a `"<nombre>.scr"`. Oculta al original. |
| Cambiar el alcance de un sensor del proyecto | Reescribe su `.rdb`. |
| Subir un screening v2 | BERTA lo valida y genera el `.rdb`. El nombre sale del campo `site` del screening. Si coincide con uno de SASSC, lo oculta. Si coincide con uno del proyecto, la interfaz pide confirmación para sustituirlo. |
| Renombrar un sensor del proyecto | Renombra `.rdb` y `.scr` y actualiza la línea `screening:`. Si ocultaba a uno de SASSC, el original vuelve a verse. |
| Borrar / restablecer un sensor del proyecto | Borra sus ficheros. Si ocultaba a uno de SASSC, vuelve el original. |
| Restablecer el proyecto | Borra todo `sensores/`: el proyecto vuelve a ser igual que SASSC. |

El alcance es `secondaryMaximumRange` y, en los radares con primario, también `primaryMaximumRange` (en NM).
`proyecto.json` guarda por cada sensor su procedencia (`sassc` con el alcance original, o `subido`) para
mostrarlo en la tabla.

### 4.2 Proyectos (crear, renombrar, borrar)

Crear, renombrar o borrar un proyecto es crear, renombrar o borrar su directorio. Los trabajos guardan el nombre
que tenía el proyecto al lanzarse, y su instantánea (§4.3) no depende del proyecto, así que borrar o renombrar
uno no afecta a sus trabajos.

### 4.3 Instantánea de entrada de cada trabajo

Al encolar, la API crea `trabajos/<id>/entrada/radar_data.rbk/` solo con los sensores elegidos:

- Sensor de SASSC: enlace simbólico a su `.rdb` (el `.scr` se resuelve junto al `.rdb` real, ver cambio D).
- Sensor del proyecto: copia del `.rdb` y enlace duro del `.scr`. Los sensores nunca se modifican en el sitio
  (se escribe uno nuevo y se renombra encima), así que el enlace duro conserva el contenido aunque el proyecto
  cambie mientras el trabajo espera o se calcula.

La firma de la caché monoradar de BERTA es el sha1 del **contenido** del `.rdb` y del `.scr`, no de su ruta: un
sensor no modificado da la misma firma en SASSC, en cualquier proyecto y en cualquier trabajo, y se reutiliza
la caché.

## 5. Trabajos

### 5.1 Ciclo de vida

```
 encolado ──► en curso ──► terminado
    │            ├──────► fallido     (código de salida ≠ 0; se muestra la última línea E> del log)
    └────────────┴──────► cancelado
```

1. `POST api/trabajos.php` valida la petición, crea `trabajos/<id>/` con `trabajo.json`, `estado.json` y la
   instantánea, y por último el marcador `cola/<id>`.
2. El worker toma el marcador más antiguo, lo pasa a `curso/` y lanza BERTA con `proc_open` y un **array** de
   argumentos (sin shell), con el directorio del trabajo como directorio actual y `BERTA_JIT` por defecto.
3. Lee de stdout los marcadores `BERTA-TRABAJANDO <fl> [<sensor>]` y `BERTA-NIVEL-TERMINADO <fl>` y reescribe
   `estado.json` como mucho una vez por segundo. **No se interpreta el texto del log**, que puede cambiar.
4. Al terminar, guarda el estado final y la lista de KMZ generados, y borra `curso/<id>`.
5. **Cancelar**: la API crea `cancelar` (o borra el trabajo si aún estaba en cola). El worker lo comprueba cada
   segundo y envía SIGTERM al grupo de procesos de BERTA, que con `-j` ya para a sus procesos.
6. **Recuperación**: al arrancar, el worker revisa `curso/`. Un trabajo cuyo PID ya no vive se marca como
   `fallido` ("interrumpido"), y la interfaz ofrece relanzarlo.

### 5.2 Concurrencia

Un worker, que procesa los trabajos de uno en uno con `-j auto` (BERTA ya reparte los niveles entre los
núcleos según CPU y memoria). Varios cálculos a la vez se repartirían los mismos 4 núcleos sin terminar antes.
El número de workers queda en `config.php` (`berta-worker@N` de systemd) por si cambia la máquina.

### 5.3 Progreso en el navegador

`GET api/trabajos.php` devuelve el resumen de todos los trabajos (el `estado.json` de cada uno). La interfaz lo
consulta cada 2 s mientras haya trabajos en cola o en curso, y cada 30 s si no. Se usa consulta periódica en vez
de SSE o WebSockets porque no ocupa un proceso PHP por navegador abierto, funciona detrás de cualquier proxy, y
2 s bastan para cálculos que duran minutos.

### 5.4 Descargas y retención

- `GET api/descargar.php?id=<id>` genera al vuelo un ZIP con todos los KMZ del trabajo (en modo *store*: los
  KMZ ya van comprimidos). `&f=<ruta>` descarga un KMZ suelto.
- `bin/berta-web-limpieza.php` (temporizador de systemd, diario) borra los trabajos terminados con más de
  `retencion_dias` (por defecto 30) y avisa si la caché supera un tamaño máximo.

## 6. API

Todas las respuestas son JSON (salvo las descargas). Los errores llevan `{"error": "..."}` y un código HTTP 4xx/5xx.

| Método y ruta | Uso |
|---|---|
| `GET  api/proyectos.php` | Lista de proyectos (más `SASSC`). |
| `POST api/proyectos.php` | Crear `{nombre, descripcion}`. |
| `PATCH api/proyectos.php?p=` | Renombrar / cambiar la descripción. |
| `DELETE api/proyectos.php?p=` | Borrar. |
| `POST api/proyectos.php?p=&accion=restablecer` | Volver a SASSC. |
| `GET  api/sensores.php?p=` | Sensores efectivos del proyecto: nombre, lat/lon, tipo, alcance, procedencia, si oculta a uno de SASSC. |
| `PATCH api/sensores.php?p=&s=` | Cambiar el alcance o renombrar. |
| `DELETE api/sensores.php?p=&s=` | Borrar o restablecer. |
| `POST api/sensores.php?p=` (multipart) | Subir un screening v2. |
| `GET  api/trabajos.php` | Lista y estado de los trabajos. |
| `POST api/trabajos.php` | Encolar `{proyecto, sensores[], pasos, mono, multi, cono}`. |
| `DELETE api/trabajos.php?id=` | Cancelar (en curso o en cola) o borrar (terminado). |
| `GET  api/descargar.php?id=[&f=]` | ZIP del trabajo o un KMZ suelto. |

La lista de sensores sale de dos llamadas a `berta/main.php -l --json`: una sobre SASSC y otra sobre
`proyectos/<p>/sensores/` (solo si tiene algún `.rdb`: con ninguno, BERTA da error). La API las combina (gana el
del proyecto) y marca la procedencia y si oculta a uno de SASSC. Así usa el mismo código que el cálculo para leer
los `.rdb`. La lista de SASSC se guarda en caché (`datos/sassc.json`) y se renueva si cambia la fecha de
modificación de su directorio. La del proyecto se calcula en cada cambio de sus sensores.

## 7. Interfaz

Una sola página (`public/index.html`) con cuatro zonas:

1. **Proyecto**: selector con crear, renombrar, borrar y restablecer.
2. **Sensores**: tabla (filtro, orden, selección múltiple) y mapa con la posición y el círculo de alcance de cada
   sensor. También se pueden seleccionar desde el mapa. Desde aquí se cambia el alcance, se renombra, se
   restablece y se sube un screening. Los sensores del proyecto se distinguen de los de SASSC.
3. **Nuevo cálculo**: pasos (mín, máx, paso; por defecto 0, 400, 10), casillas multiradar (`-2`), monoradar
   (`-1`) y cono de silencio (`-c`). El botón Calcular encola el trabajo.
4. **Trabajos**: lista con estado, barra de progreso, nivel y sensor en curso, tiempo restante, y botones de
   cancelar, relanzar, descargar ZIP y ver los KMZ.

Librerías (copiadas en `public/vendor/`, con su versión y licencia en `public/vendor/README.md`):

| Librería | Para qué |
|---|---|
| Bootstrap 5 | Maquetación, modales, avisos, barras de progreso. |
| Tabulator | Tabla de sensores con filtro, orden y selección. |
| Leaflet | Mapa de sensores (con un mapa base sin conexión: contorno de costas y fronteras en GeoJSON, ya que no hay acceso a teselas en internet). |
| JSZip + @tmcw/togeojson | (Fase 5) vista previa de un KMZ en el mapa. |

El JavaScript propio va en módulos ES (`public/js/*.js`): `api.js` (fetch), `proyectos.js`, `sensores.js`,
`calculo.js`, `trabajos.js`.

## 8. Cambios en BERTA (hechos)

Hechos en la rama `web-support` de BERTA, con una comprobación cada uno en `tests/verify_fixes.php` (W1–W5).
Detalle de uso en [BERTA-INTERFAZ.md](BERTA-INTERFAZ.md).

| # | Cambio | Motivo |
|---|---|---|
| A | `--progress`: el proceso principal escribe en stdout `BERTA-NIVELES <niveles> <procesos>` y después `BERTA-TRABAJANDO <fl> [<sensor>]` y `BERTA-NIVEL-TERMINADO <fl>`, con o sin `-j`. | Antes solo los escribían los procesos de `-j` y el coordinador se los quedaba. |
| B | `-l --json`: sensores con nombre, tipo, posición, alcance y cono del cálculo, rutas del `.rdb` y del screening, si existe y su versión. | La API no duplica el análisis del `.rdb` (los PSR salen como `<nombre>-psr`). |
| C | `--cache-dir DIR` (monoradar y multiradar, también en los procesos de `-j`), y los 8 primeros caracteres de la firma en el nombre del fichero de caché monoradar. | La caché era `./cache`, relativa al directorio actual, y la multiradar no se podía mover. Dos definiciones de un sensor con el mismo nombre se pisaban la caché. |
| D | La ruta relativa del screening se busca junto al `.rdb` (también el real, si es un enlace), luego desde el directorio actual y luego por su nombre junto al `.rdb`. | Un `.rdb` vale enlazado o copiado en otro directorio, y BERTA se puede ejecutar desde cualquier sitio. |
| E | `-k F --rdb-dir DIR [--json]`: valida el screening v2 entero y deja en `DIR` `<nombre>.rdb` y `<nombre>.scr`. | Rechazar un fichero malformado al subirlo, no al calcular. Antes `-k` no validaba los acimuts y escribía el `.rdb` en el directorio actual. |

**Monoradar siempre activa.** En BERTA la monoradar está activada por defecto y `-2` no la desactiva: con
`-2` siempre se generan también los KMZ de `salida/MONO/`, y el KMZ multiradar lleva una carpeta `monoradar`.
La casilla `-1` de la interfaz decide, por ahora, si los KMZ de `MONO/` entran en el ZIP de descarga (pendiente
de decidir, ver §11).

## 9. Estructura del repositorio

```
berta-web/
├── berta/                submódulo git de BERTA (composer install dentro)
├── config.php            (config.example.php en git)
├── public/               ← DocumentRoot
│   ├── index.html
│   ├── css/  js/  vendor/
│   └── api/  proyectos.php  sensores.php  trabajos.php  descargar.php
├── lib/                  Config.php  Rutas.php  Ficheros.php (escrituras atómicas)
│                         Proyectos.php  Sensores.php  Cola.php  Berta.php (llamadas a main.php)
├── bin/                  berta-worker.php  berta-web-limpieza.php  encolar.php (pruebas por línea de comandos)
├── systemd/              berta-worker@.service  berta-web-limpieza.{service,timer}
├── tests/                pruebas de lib/ y de la API sobre un datos/ temporal
├── docs/ARQUITECTURA.md
└── datos/                (en .gitignore)
```

## 10. Fases

0. **Cambios en BERTA** (§8): hechos.
1. **Cola y worker**: `lib/`, `bin/berta-worker.php` y `bin/encolar.php` para probar desde la línea de comandos sin
   interfaz.
2. **Interfaz mínima con SASSC**: listar y seleccionar sensores, lanzar, progreso, cancelar y descargar el ZIP.
3. **Proyectos**: crear, renombrar, borrar y restablecer; cambio de alcance; renombrar y borrar sensores.
4. **Screenings v2**: subida, validación y sensor nuevo en el proyecto.
5. **Mejoras**: mapa con vista previa de KMZ, limpieza por antigüedad, instalación con systemd y nginx.

Tareas y criterios de aceptación de cada fase: [PLAN.md](PLAN.md).

## 11. Pendiente de decidir

- Ruta real del directorio de SASSC en producción (en desarrollo, `berta/spain.tsk`).
- Monoradar con `-2` (§8): ¿basta con no incluir `MONO/` en el ZIP cuando no se marca `-1`, o hay que cambiar BERTA
  para que `-2` sin `-1` no calcule ni escriba la monoradar?
