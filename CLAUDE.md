# berta-web — instructions for agents

Web interface (PHP + JavaScript with no build step) to compute multi-radar coverages with BERTA and download the
KMZ files.

Before writing code, read in this order:

1. `docs/ARCHITECTURE.md` — decisions validated by the owner. Do not change them without asking.
2. `docs/PLAN.md` — phases, tasks and acceptance criteria. Work phase by phase, in order, and do not call a phase
   finished until it meets its criteria.
3. `docs/BERTA-INTERFACE.md` — the exact contract with BERTA (options, progress markers, JSON, files).

Non-negotiable:

- No database: everything in files under `data/`, with atomic writes.
- No login: every user sees and can change everything.
- The SASSC directory is read-only. Nothing is ever written to it.
- No Vue or anything that needs building. Third-party libraries copied into `public/vendor/` (no internet access
  at run time).
- BERTA lives in `berta/` (git submodule) and is run as a program with `proc_open` and an argument array.
- **Never change BERTA from this project**, not even in the submodule. When berta-web needs a change in BERTA,
  write it as a plan in `../berta/BERTA-WEB-PLAN.md` (the BERTA repository; add to it if it exists) and stop there:
  the agent that works on BERTA carries it out. Mark the item as pending in `docs/BERTA-INTERFACE.md` and
  `docs/ARCHITECTURE.md` §8.2.
- BERTA always at its latest version: when starting work, `git submodule update --remote berta`, read the new
  commits and adapt the contract (`docs/BERTA-INTERFACE.md`), the plan and the code to what changed. Full procedure
  in `docs/BERTA-INTERFACE.md` §1.
- English for everything in this project: documentation (`docs/`, README, this file, commit messages, plans written
  for BERTA), code, identifiers, file names and comments. Only the interface texts are in Spanish.
- Development with `php -S 127.0.0.1:8080 -t public` (with `-d upload_max_filesize=50M -d post_max_size=55M`: real
  screenings are about 8 MB and PHP accepts 2 MB by default); production with nginx + PHP-FPM.

Getting started:

```
git submodule update --init
(cd berta && composer install --no-dev)
cp config.example.php config.php     # once it exists (phase 1)
php bin/berta-worker.php &           # once it exists (phase 1)
php -d upload_max_filesize=50M -d post_max_size=55M -S 127.0.0.1:8080 -t public
```

Tests: `php tests/run.php` (from phase 1 on). BERTA has its own:
`(cd berta && php tests/verify_fixes.php --quick; git checkout -- tests/fix-status.md)`.
