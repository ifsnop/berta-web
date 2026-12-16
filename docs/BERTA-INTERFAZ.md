# Cómo usa berta-web a BERTA

berta-web no importa código de BERTA: lo ejecuta como programa (`php berta/main.php …`) con `proc_open` y un
**array** de argumentos (nunca una cadena para el shell). Este documento es el contrato entre los dos. Las opciones
de este documento existen en BERTA desde el commit `ef2694a` (PR #3, ver §7).

## 1. Instalación de BERTA dentro del proyecto

BERTA es un submódulo git en `berta/`, fijado a un commit concreto:

```
git clone --recurse-submodules https://github.com/ifsnop/berta-web.git
cd berta-web/berta && composer install --no-dev && cd ..
```

BERTA se mantiene en **la última versión** de su rama `master` (`.gitmodules` lleva `branch = master`). Se actualiza
antes de empezar cada fase o tarea, y siempre que BERTA tenga cambios:

```
git -C berta log --oneline -1                     # commit fijado ahora
git submodule update --remote berta               # trae el último de origin/master
git -C berta log --oneline <anterior>..HEAD       # qué ha cambiado: leerlo entero
(cd berta && composer install --no-dev)
(cd berta && php tests/verify_fixes.php --quick; git checkout -- tests/fix-status.md)
php tests/run.php                                 # incluye tests/test_contrato_berta.php (fase 1)
```

- Si cambia algo de lo que describe este documento (opciones, marcas, JSON, ficheros de salida, códigos de salida),
  se actualiza este documento, el plan y el código de berta-web en el mismo commit que el nuevo puntero.
- `verify_fixes.php` reescribe `tests/fix-status.md` dentro del submódulo: hay que restaurarlo para no dejar el
  submódulo modificado.
- En esta máquina X8 y R1 salen `OPEN` porque usan el sensor `aspontes` y referencias de PREDICT que no están en el
  repositorio de BERTA (`spain.tsk/*` está en su `.gitignore` y solo se versionan 10 `.rdb`). No es un fallo de la
  versión. Se comprueban en el clon de BERTA del propietario, que sí tiene esos datos.
- Commit del nuevo puntero en berta-web (`git add berta`), diciendo en el mensaje de qué commit a qué commit pasa.

Requisitos de PHP (los mismos para BERTA y berta-web): PHP ≥ 8.3 CLI con `zip` (KMZ), `pcntl` y `posix` (señales
y JIT), OPcache recomendado. BERTA se reinicia sola con el JIT activado; `BERTA_JIT=0` lo evita (útil en llamadas
cortas como `-l`).

## 2. Listar sensores: `-l --json`

```
php berta/main.php -l --json -d <directorio>
```

`<directorio>` contiene `.rdb` a profundidad 1 o 2 (p. ej. `<dir>/radar_data.rbk/*.rdb` o `<dir>/*.rdb`). Salida por
stdout, ordenada por nombre:

```json
[
  {
    "nombre": "paracuellos1-psr",
    "identificador": "LEPA",
    "tipo": "primary/ModeS",
    "psr": true,
    "lat": 40.51, "lon": -3.46,
    "altitud_terreno_m": 706.0,
    "alcance_nm": 100,
    "cono_grados": 45,
    "rdb": "/…/radar_data.rbk/paracuellos1.rdb",
    "screening": "/…/radar_data.rbk/paracuellos1_EGM96_k.scr",
    "screening_existe": true,
    "screening_version": 2
  }
]
```

- Un `.rdb` cuyo `radarType` contiene `primary` da **dos** sensores: `<nombre>` (secundario) y `<nombre>-psr`
  (primario), ambos del mismo `.rdb`. `alcance_nm` y `cono_grados` son los que usa el cálculo: los del primario
  (`primaryMaximumRange`, `primaryConeOfSilence`) para `-psr` y los del secundario para el resto.
- El nombre del sensor es el nombre del fichero `.rdb` sin extensión. Los `.rdb` que empiezan por `%` se ignoran.
- **Si el directorio no tiene ningún `.rdb`, BERTA no da la lista**: no llamar con el directorio de sensores de un
  proyecto vacío. Ojo: en ese caso escribe `ERROR couldn't find any rdb inside …` por **stdout** y sale con
  código **0** (comprobado en `ef2694a`). Por eso berta-web trata como error cualquier stdout que no sea un array
  JSON. Un directorio que no existe sí sale con código ≠ 0.
- Las rutas `rdb` y `screening` son absolutas si `-d` lo es (berta-web siempre pasa rutas absolutas). `screening`
  ya está resuelta (§5). `screening` vacío o que apunta a un directorio da `screening_existe: false` y
  `screening_version: null`.
- BERTA busca los `.rdb` con `find` sin escapar la ruta: las rutas de datos **no deben tener espacios**.
- Código de salida 0 si va bien; distinto de 0 con el error en stderr (`E>`).

## 3. Subir un screening: `-k F --rdb-dir DIR --json`

```
php berta/main.php -k /tmp/subida.scr --rdb-dir datos/proyectos/<p>/sensores/ --json
```

- Comprueba el screening **entero** (cabecera versión 2 con `CentralAngle k_factor` y `HeightReference EGM96`,
  todos los acimuts y obstáculos). Un fichero mal formado o de versión 1 termina con código ≠ 0, un mensaje `E>` en
  stderr que dice el registro y el motivo, y **no escribe nada**.
- El nombre del sensor sale del campo `Site`: minúsculas, espacios → `_`, cualquier carácter fuera de
  `[a-z0-9_.-]` → `_` (p. ej. `EXP_LE_SESOLLES` → `exp_le_sesolles`).
- Escribe en `DIR` (que debe existir) `<nombre>.scr` (copia) y `<nombre>.rdb`, que cita el screening sin ruta
  (`screening: "<nombre>.scr"`). Sustituye de forma atómica los que hubiera con ese nombre: **berta-web debe pedir
  confirmación antes** si el sensor ya existe en el proyecto. Para saber el nombre antes de escribir, se puede
  ejecutar primero con `--rdb-dir` apuntando a un directorio temporal.
- El `.rdb` generado tiene `radarType: "ModeS"`, cono de 45°, alcance secundario = `Range` del screening.
- stdout (con `--json`):

```json
{"nombre": "exp_le_sesolles", "site": "EXP_LE_SESOLLES", "rdb": "…/exp_le_sesolles.rdb",
 "screening": "…/exp_le_sesolles.scr", "lat": 41.77, "lon": 2.43, "altitud_terreno_m": 1661.2,
 "altura_torre_m": 35, "alcance_nm": 250, "k_factor": 1.333333, "acimuts": 720}
```

## 4. Calcular: `--progress`

```
php berta/main.php -r "barajas paracuellos1" -s 0,400,10 [-1] [-2] [-c] -j auto \
    -d <trabajo>/entrada -O <trabajo>/salida --cache-dir datos/cache --progress
```

| Opción | Uso en berta-web |
|---|---|
| `-r "s1 s2 …"` | Sensores elegidos, separados por espacios, en **un solo** argumento. |
| `-s min,max,paso` | Niveles de vuelo. Por defecto `0,400,10` (41 niveles). Un nivel suelto: `-s 100`. |
| `-1` | Monoradar: un KMZ por sensor y nivel en `salida/MONO/`, y una carpeta `monoradar` en cada KMZ multiradar. |
| `-2` | Multiradar: un KMZ por nivel en `salida/MULTI/<conjunto>/`. Con un solo sensor no hay multiradar. **`-2` sin `-1` no escribe nada de la monoradar** (sus coberturas se calculan igual, porque son la entrada de la multiradar). Sin `-1` ni `-2`, BERTA hace monoradar. berta-web pasa siempre las opciones de forma explícita. |
| `-c` | Resta el cono de silencio. |
| `-j auto` | Siempre. BERTA decide cuántos procesos según núcleos y memoria. |
| `-d` | Instantánea de entrada del trabajo (contiene `radar_data.rbk/`). |
| `-O` | Salida del trabajo. |
| `--cache-dir` | Caché compartida por todos los trabajos (`datos/cache`). |
| `--progress` | Marcas de progreso por stdout. |

**stdout con `--progress`** contiene solo estas líneas (nada más):

| Línea | Cuándo |
|---|---|
| `BERTA-NIVELES <niveles> <procesos>` | La primera, al empezar a calcular. |
| `BERTA-TRABAJANDO <fl>` | Empieza un nivel. |
| `BERTA-TRABAJANDO <fl> <sensor>` | Empieza un sensor de ese nivel. |
| `BERTA-NIVEL-TERMINADO <fl>` | Termina un nivel. |

- Con `-j N`, los niveles se reparten entre N procesos y sus marcas se intercalan: varios niveles pueden estar
  «en curso» a la vez. El progreso es `terminados / niveles`. Los niveles en curso son los empezados y no
  terminados.
- Tras el último `BERTA-NIVEL-TERMINADO` puede quedar trabajo sin marcas: con `--min-altitude` (no lo usa
  berta-web) y el resumen final. El trabajo ha terminado cuando el proceso sale.
- Si el lector de stdout desaparece, BERTA termina en la siguiente marca (no deja procesos huérfanos calculando).
- **stderr** es el log, una línea por mensaje: `AAAA-MM-DD HH:MM:SS.mmm X> texto` con X = `E` (error), `N` (aviso),
  `I` (información), y líneas de resultado sin fecha. Se guarda tal cual en `log.txt`. **No se interpreta** para
  decidir nada (el texto puede cambiar). Solo se muestra: por ejemplo, la última línea `E>` si el trabajo falla.
- **Código de salida**: 0 si todo va bien; distinto de 0 si falla (con `-j`, BERTA para los demás procesos y dice
  qué niveles faltan).
- **Cancelar**: SIGTERM al proceso de BERTA. Con `-j`, BERTA para a sus procesos, escribe
  `E> Interrumpido (señal 15), procesos parados` y sale con código **255**, el mismo que un error: berta-web sabe que
  fue una cancelación porque la pidió (fichero `cancelar`). Comprobado: para en menos de 1 s. Conviene lanzarlo en su propio
  grupo de procesos (`posix_setsid()` en un envoltorio, o `setsid` como primer elemento del array) y mandar la
  señal al grupo.
- **Un nivel sin cobertura no genera fichero** (por encima del alcance, o por debajo del radar). Es normal que falten
  niveles en `salida/`, e incluso que no haya ningún KMZ (`-s 0`): `MULTI/<conjunto>/sensores.txt` se escribe igual.

### Ficheros de salida

```
salida/MONO/<nivel>/<sensor>-FL<nnn>.kmz        un KMZ por sensor y nivel (agrupados por nivel)
salida/MONO/<sensor>/<sensor>-FL<nnn>.kmz       los mismos, agrupados por sensor
salida/MULTI/<conjunto>/<nnn>.kmz                multiradar de cada nivel, con leyenda de colores
salida/MULTI/<conjunto>/sensores.txt             sensores del conjunto
```

`<nnn>` es el nivel con tres cifras (`FL000`, `FL100`). `<conjunto>` es un nombre corto formado con los sensores
(`baras_para1`). Para el ZIP de descarga basta con recorrer `salida/` y meter todos los `.kmz` con su ruta relativa.
La monoradar está duplicada (por nivel y por sensor): el ZIP puede incluir solo una de las dos vistas.

## 5. Resolución del screening de un `.rdb`

La línea `screening:` de un `.rdb` puede ser absoluta o relativa. Una ruta relativa se busca, en este orden:

1. junto al `.rdb` (en su directorio y, si el `.rdb` es un enlace simbólico, en el del fichero real);
2. desde el directorio actual (así se escribían los de SASSC: `./spain.tsk/radar_data.rbk/x.scr`);
3. por su nombre de fichero junto al `.rdb` (en los mismos dos directorios).

Consecuencias para berta-web:

- **Sensor de SASSC en un trabajo**: basta un enlace simbólico a su `.rdb`. El screening se encuentra junto al
  `.rdb` real (paso 3), sea cual sea el directorio actual.
- **Sensor del proyecto**: `<nombre>.rdb` con `screening: "<nombre>.scr"` y el `.scr` al lado. En la instantánea del
  trabajo se copia el `.rdb` y se pone un enlace duro al `.scr`.

## 6. Caché

- La caché monoradar de cada sensor y nivel lleva la firma de sus datos en el nombre
  (`<caché>/<sensor>/<sensor>-FL100-1a2b3c4d.json`). La firma es el sha1 del **contenido** del `.rdb` y del `.scr`
  (más cono y versión), no de su ruta. Por eso:
  - un sensor de SASSC no modificado reutiliza la misma caché en todos los proyectos y trabajos;
  - un sensor del proyecto con el mismo nombre que uno de SASSC (otro alcance u otro screening) tiene su propia
    caché, y no se pisan;
  - **un `.rdb` copiado debe conservar su contenido byte a byte** para reutilizar la caché. No se reescribe el
    `.rdb` al hacer la instantánea.
- La multiradar se guarda en `<caché>/multi/` con una clave de sus entradas.
- La caché crece sin límite: la limpieza de berta-web debe vigilar su tamaño (borrar los ficheros más antiguos
  por fecha de acceso o modificación es seguro: solo cuesta recalcular).

## 7. Versión de BERTA necesaria

Las opciones `--progress`, `--json`, `--cache-dir`, `--rdb-dir`, la resolución del screening junto al `.rdb` y `-2` sin
monoradar están en BERTA desde el commit `ef2694a` (PR #3; comprobaciones W1–W6 de `tests/verify_fixes.php`). Es la
versión mínima; el submódulo sigue siempre la última de `master` (§1). Última revisión del contrato: `ef2694a`
(2026-12-15), comprobado ejecutando BERTA. Comprobación rápida:

```
php berta/main.php -h | grep -- --progress
```
