# berta-web

Interfaz web sobre [BERTA](https://github.com/ifsnop/berta) para calcular coberturas radar multiradar a partir de
las definiciones y screenings de SASSC/PREDICT, y descargar colecciones de KMZ.

- Lista y selección de sensores (tabla y mapa).
- Cálculo de coberturas monoradar y multiradar por niveles de vuelo (por defecto FL000 a FL400 cada 10), en una cola
  de trabajos con progreso en tiempo real.
- Proyectos con nombre: cambiar el alcance de un sensor o subir screenings versión 2 sin tocar los datos de SASSC, y
  volver a la situación de SASSC en cualquier momento.
- Sin base de datos ni compilación: PHP, JavaScript con módulos ES y ficheros en disco.

**Estado**: arquitectura validada y cambios necesarios en BERTA hechos. La aplicación está por implementar
([plan](docs/PLAN.md)).

## Documentación

- [Arquitectura](docs/ARQUITECTURA.md)
- [Plan de trabajo](docs/PLAN.md)
- [Cómo usa berta-web a BERTA](docs/BERTA-INTERFAZ.md)

## Instalación (desarrollo)

```
git clone --recurse-submodules https://github.com/ifsnop/berta-web.git
cd berta-web
(cd berta && composer install --no-dev)
```

Requiere PHP ≥ 8.3 con las extensiones `zip`, `pcntl` y `posix`.

## Licencia

[GPL-3.0](LICENSE), como BERTA.
