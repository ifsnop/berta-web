# berta-web — Installation

A short guide to install berta-web on a server with nginx and PHP-FPM. Everything runs on one machine, and the
application needs no internet access once installed (only the installation itself downloads code).

## 1. Server requirements

| What | Needed |
|---|---|
| System | Linux (tested on Ubuntu 24.04 LTS). |
| PHP | 8.3 or newer: **CLI** (worker and BERTA) and **FPM** (web), with the extensions `zip`, `mbstring`, `zlib`, `json`, `pcntl` and `posix` (CLI), and OPcache (recommended: BERTA uses its JIT). |
| Web server | nginx. |
| Tools | `git`, `composer` (BERTA's PHP dependencies), `setsid` (util-linux), `/usr/bin/find`. |
| CPU and memory | 4 cores and 8 GB or more. BERTA computes several flight levels at once (`-j auto`, from cores and memory): 10 sensors × 41 levels take about 45 s on 4 cores. |
| Disk | 20 GB free or more. A large job writes about 50 MB of KMZ files, and BERTA's shared cache grows with every new sensor and level (the cleanup keeps it under `cache_max_gb`, default 5). |
| SASSC data | A directory with the radar definitions (`.rdb`) and their screenings, readable by the service user. Paths **without spaces**. |

On Ubuntu 24.04:

```
sudo apt install php8.3-cli php8.3-fpm php8.3-zip php8.3-mbstring php8.3-opcache nginx git composer util-linux
```

(`pcntl`, `posix`, `zlib` and `json` are part of the PHP packages.)

## 2. Service user and code

The web (PHP-FPM) and the worker must run as **the same user**, which owns `data/`. Here it is `berta`, and the code
lives in `/opt/berta-web`.

```
sudo useradd --system --home-dir /opt/berta-web --shell /usr/sbin/nologin berta
sudo git clone --recurse-submodules https://github.com/ifsnop/berta-web.git /opt/berta-web
cd /opt/berta-web
sudo composer install --no-dev --working-dir=berta
sudo mkdir data && sudo chown berta:berta data
```

**Installing as root.** Installing the code as root is fine (root owns everything except `data/`), but nothing that
touches the data may run as root: PHP-FPM never runs a pool as root, so a `data/` owned by root, or a directory
created in it by hand as root, cannot be written by the web, and directories the worker creates as root cannot be
changed from the web. So:

- `data/` and everything in it belongs to `berta` (`sudo chown -R berta:berta /opt/berta-web/data` fixes an
  installation that got it wrong). Do not create its subdirectories by hand: berta-web creates them on first use.
- The PHP-FPM pool (§4) and the worker (§6) run as `berta`; to use another user (`www-data`, say), change both, and
  the cleanup unit, to that user.
- Scripts in `bin/` that use the data run as that user too: `sudo -u berta php bin/enqueue.php …`, never as root.

Check it with `sudo -u berta touch /opt/berta-web/data/.check && sudo rm /opt/berta-web/data/.check`.

### Access to the SASSC data

The user must be able to read the SASSC directory and every directory above it. The production data is
`/home/dtorres/radar_db`, inside a home directory that others cannot enter (`drwxr-x---`). Give the user only what it
needs, with ACLs:

```
sudo apt install acl
sudo setfacl -m u:berta:x /home/dtorres                      # enter the home directory, not list it
sudo setfacl -R -m u:berta:rX /home/dtorres/radar_db          # read the data
sudo setfacl -R -d -m u:berta:rX /home/dtorres/radar_db       # and whatever is added later
sudo -u berta ls /home/dtorres/radar_db/rdb | head -3         # check
```

berta-web never writes to the SASSC directory.

## 3. Configuration

```
sudo cp config.example.php config.php
sudo editor config.php
```

| Key | Value |
|---|---|
| `sassc` | The SASSC directory: `/home/dtorres/radar_db`. |
| `data` | `data` (inside `/opt/berta-web`) or another directory owned by `berta`, on one file system. |
| `php` | `null`: the PHP CLI next to the running PHP (`/usr/bin/php`). Set a path only if that is not the CLI. |
| `old_job_days` | Ended jobs older than this (default 30) are offered for deletion in the interface; nothing is deleted without confirmation. 0 turns the notice off. |
| `cache_max_gb`, `upload_max_mb` | Cache and upload limits (defaults: 5 GB, 50 MB). |

Paths are absolute or relative to `/opt/berta-web`.

## 4. PHP-FPM

A pool of its own, running as `berta`. `/etc/php/8.3/fpm/pool.d/berta-web.conf`:

```
[berta-web]
user = berta
group = berta
listen = /run/php/berta-web.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 8
env[PATH] = /usr/local/bin:/usr/bin:/bin
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 55M
php_admin_value[max_execution_time] = 300
```

```
sudo systemctl restart php8.3-fpm
```

## 5. nginx

Only `public/` is served; `lib/`, `bin/`, `data/` and `config.php` stay out of reach. `/etc/nginx/sites-available/berta-web`:

```
server {
    listen 80;
    server_name berta.example.org;            # adjust
    root /opt/berta-web/public;
    index index.html;
    client_max_body_size 55m;                 # screening uploads

    location / {
        try_files $uri $uri/ =404;
    }
    location ~ ^/api/[a-z]+\.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/berta-web.sock;
        fastcgi_read_timeout 300;             # large ZIP downloads
    }
    location ~ \.php$ { return 404; }         # includes api/_bootstrap.php
    location ~ /\.    { return 404; }
}
```

```
sudo ln -s /etc/nginx/sites-available/berta-web /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

There is no login: anyone who reaches the site can see and change everything. Restrict access in nginx
(`allow`/`deny`, or the internal network) if needed.

## 6. Worker

```
sudo cp systemd/berta-worker@.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now berta-worker@1
systemctl status berta-worker@1               # and: journalctl -u berta-worker@1
```

One worker is enough: each job already uses every core.

### Daily cleanup

Trims BERTA's cache when it goes over `cache_max_gb` (least recently used files first: it only costs recomputing)
and removes temporary leftovers older than a day. **It never deletes jobs or projects**, nor touches the SASSC
directory. It only reports in its log the jobs that ended more than `old_job_days` ago; they are deleted from the
interface ("Trabajos" → "Revisar y borrar…"), after confirming.

```
sudo cp systemd/berta-web-cleanup.service systemd/berta-web-cleanup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now berta-web-cleanup.timer
systemctl list-timers berta-web-cleanup.timer
sudo -u berta php bin/berta-web-cleanup.php --dry-run   # what it would delete now
journalctl -u berta-web-cleanup                         # its reports
```

## 7. Check

```
cd /opt/berta-web
sudo -u berta php tests/run.php               # all tests pass (they use their own temporary data)
sudo -u berta php bin/enqueue.php -r "barajas paracuellos1" -s 100,140,20 -2
```

The last command ends with `finished 3/3` and three KMZ files. Then open `http://berta.example.org/`: the table and
map show the SASSC sensors.

## 8. Updating

```
cd /opt/berta-web
sudo git pull
sudo git submodule update --init
sudo composer install --no-dev --working-dir=berta
sudo -u berta php tests/run.php
sudo systemctl restart berta-worker@1
```

Restarting the worker cancels the job it is running ("detenido al parar el servicio de cálculo"); it can be
relaunched from the interface.

### From a version before f507297

Earlier versions copied the SASSC screening into the project when a SASSC sensor's range was changed. Screenings
are not the user's to change, so they are no longer copied; remove the old copies once (each is removed only if it
is identical to the SASSC screening, after its `.rdb` is pointed at the SASSC file; uploaded screenings stay):

```
sudo -u berta php bin/remove-copied-screenings.php --dry-run
sudo -u berta php bin/remove-copied-screenings.php
```

## 9. Troubleshooting

**"Cannot create directory …/data/projects"** (or "Cannot write to directory …"). The message says which user
berta-web runs as and who owns the directory. Almost always `data/`, or a directory in it, belongs to root because
something was done as root. Give it to the service user and restart (§2, *Installing as root*):

```
ps -eo user,cmd | grep -E 'php-fpm: pool|berta-worker' | grep -v grep   # both must show the same user
sudo chown -R berta:berta /opt/berta-web/data
sudo systemctl restart php8.3-fpm berta-worker@1
```
