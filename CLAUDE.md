# berta-web — instrucciones para agentes

Interfaz web (PHP + JavaScript sin compilar) para calcular con BERTA coberturas multiradar y descargar los KMZ.

Antes de escribir código, lee por este orden:

1. `docs/ARQUITECTURA.md` — decisiones validadas por el propietario. No las cambies sin preguntar.
2. `docs/PLAN.md` — fases, tareas y criterios de aceptación. Trabaja fase a fase, en orden, y no des una fase por
   terminada sin cumplir sus criterios.
3. `docs/BERTA-INTERFAZ.md` — contrato exacto con BERTA (opciones, marcas de progreso, JSON, ficheros).

Puntos que no se negocian:

- Sin base de datos: todo en ficheros bajo `datos/`, con escrituras atómicas.
- Sin inicio de sesión: todos los usuarios lo ven y lo pueden cambiar todo.
- El directorio de SASSC es de solo lectura. Nunca se escribe en él.
- Sin Vue ni nada que haya que compilar. Librerías de terceros copiadas en `public/vendor/` (sin acceso a internet
  en ejecución).
- BERTA está en `berta/` (submódulo git) y se ejecuta como programa con `proc_open` y un array de argumentos. Si
  algo necesita un cambio en BERTA, no lo parchees desde aquí: anótalo y pregunta al propietario.
- BERTA siempre en su última versión: al empezar a trabajar, `git submodule update --remote berta`, lee los commits
  nuevos y adapta el contrato (`docs/BERTA-INTERFAZ.md`), el plan y el código a lo que haya cambiado. Procedimiento
  completo en `docs/BERTA-INTERFAZ.md` §1.
- Desarrollo con `php -S 127.0.0.1:8080 -t public`; producción con nginx + PHP-FPM.

Puesta en marcha:

```
git submodule update --init
(cd berta && composer install --no-dev)
cp config.example.php config.php     # cuando exista (fase 1)
php bin/berta-worker.php &           # cuando exista (fase 1)
php -S 127.0.0.1:8080 -t public
```

Pruebas: `php tests/run.php` (a partir de la fase 1). BERTA tiene las suyas:
`(cd berta && php tests/verify_fixes.php --quick)`.
