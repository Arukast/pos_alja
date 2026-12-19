# Deployment

## 1. Runtime

- PHP 8.5 FPM with `pdo_pgsql`, `bcmath`, `intl`, `gd`, `zip`, `pcntl`, and `opcache`.
- PostgreSQL 16.
- `postgresql-client-16` from the PGDG apt repository, so `pg_dump` and `pg_restore` match the server major version. Debian bookworm's default client is 15, which refuses a PostgreSQL 16 server.
- A queue `worker` and a `scheduler` run the same app image as `app`. Scheduled backups need the scheduler, and every queued run needs the worker.
- Nginx serves `frontend/dist` and proxies `/api`, `/sanctum`, `/broadcasting`, and `/up` to PHP-FPM, with 600-second FastCGI timeouts on `/api` and `/sanctum` for large backup downloads. An exact location serves `/site.webmanifest` with `application/manifest+json`; `try_files $uri =404` keeps a missing manifest a 404, and the generic `location /` still provides the SPA fallback for client routes. The web image is the non-root `nginxinc/nginx-unprivileged:1.28-alpine`, listening on container port 8080 (host `80` by default, bound to `127.0.0.1`); see section 4.1 for the shared security-headers snippet, login rate limit, `/app` WebSocket proxy, and cache locations.
- Laravel Reverb runs on container port 8080 and host port 8084 by default (host bind `127.0.0.1`).

## 2. Deployment Modes

There are two deployment modes. They share one codebase; only the runtime and edge differ.

### 2.1 Local Development

```mermaid
flowchart LR
    Browser["Browser"]
    subgraph LOCAL["Developer machine"]
        Vite["Vite :5173"]
        PHP["php artisan serve :8000"]
        Reverb["Reverb :8080"]
        DB[("SQLite / local PostgreSQL")]
    end

    Browser -->|"http://localhost:5173"| Vite
    Vite -->|"proxy /api /sanctum /broadcasting"| PHP
    PHP -->|"SQL"| DB
    PHP -->|"broadcast"| Reverb
    Browser -->|"ws://localhost:8080"| Reverb
```

Use this mode for development and local demos. It runs on one machine, does not use TLS, and does not integrate two branches. Native development defaults to SQLite; the backup dumper refuses a non-`pgsql` connection, so real backups require the Docker/PostgreSQL runtime.

### 2.2 Online Multi-Branch (Primary)

```mermaid
flowchart LR
    subgraph BRANCH_A["Cabang A"]
        A["Browser / SPA"]
    end
    subgraph BRANCH_B["Cabang B"]
        B["Browser / SPA"]
    end
    subgraph EDGE["Public edge"]
        TLS["TLS reverse proxy<br/>or Cloudflare Tunnel<br/>HTTPS/WSS :443"]
    end
    subgraph HOST["Central Docker Compose host"]
        Nginx["nginx :8080 (host 80)"]
        App["app :9000<br/>Laravel API"]
        Worker["worker<br/>queue:work + pg_dump"]
        Scheduler["scheduler<br/>schedule:work"]
        Reverb["reverb :8080"]
        DB[("PostgreSQL 16<br/>one central database")]
        Volume[("backupdata<br/>local dumps")]
    end
    Backup[("S3-compatible object storage<br/>Cloudflare R2<br/>remote dumps")]

    A -->|"HTTPS/WSS 443"| TLS
    B -->|"HTTPS/WSS 443"| TLS
    TLS -->|"HTTP :80"| Nginx
    TLS -->|"WSS /app"| Reverb
    Nginx -->|"FastCGI /api /sanctum /broadcasting"| App
    App -->|"SQL :5432"| DB
    App -->|"queue jobs"| Worker
    Scheduler -->|"backup:tick"| DB
    Worker -->|"local dump"| Volume
    Worker -->|"remote dump"| Backup
    App -->|"broadcast :8080"| Reverb
    Reverb -->|"events"| TLS
    TLS -->|"events"| A
    TLS -->|"events"| B
```

This is the primary deployment for integration between Cabang A and Cabang B:

1. Both branches use only a browser; there is no application server at each branch.
2. One central PostgreSQL stores both branches; `branch_id` isolates data.
3. Owner sees all branches; manager, cashier, designer, and production are branch-scoped.
4. SPA, API, and CSRF traffic go through the HTTPS edge to Nginx.
5. Reverb events go through the same edge as WSS on `443`, not `ws://host:8084`.
6. The backup arrows are implemented PB-10 flows: the `worker` writes the requested local dump to the `backupdata` volume and uploads the remote copy to S3-compatible object storage, with Cloudflare R2 recommended.

### 2.3 Optional Edge

| Edge option | Public IP | Inbound ports | TLS/WSS | Notes |
| :--- | :--- | :--- | :--- | :--- |
| VPS + Caddy/Nginx + Let's Encrypt | Yes | 443 | Yes | Most self-contained; proxy `/api`, `/sanctum`, `/broadcasting` and `/app` WebSocket to the app/Reverb |
| Cloudflare Tunnel | No | None | Cloudflare edge | `cloudflared` makes outbound connections. On the host: route `app.example.com` to `127.0.0.1:80` (host port for Nginx container port 8080) and `ws.example.com` to `127.0.0.1:80/app` via the Nginx `/app` WebSocket proxy, or directly to `127.0.0.1:8084` (published Reverb port). On the `edge` Docker network: route to `nginx:8080` / `reverb:8080` by service name |
| Local development | No | None | No | Browser, Vite, PHP, and Reverb on one machine; not for two-branch integration |

Cloudflare Tunnel notes:

1. Use a named tunnel, not Quick Tunnel `trycloudflare.com`, for a stable deployment.
2. Store the tunnel token as a secret; never commit it.
3. Set `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_SECURE_COOKIE`, and `TRUSTED_PROXIES` for the public hostnames.
4. Rebuild the SPA with `VITE_REVERB_HOST=ws.example.com`, `VITE_REVERB_PORT=443`, and `VITE_REVERB_SCHEME=https`.
5. Do not put Cloudflare Access in front of the API without testing Sanctum cookies and CSRF.

## 3. Required Environment

Set these in the production `.env` before starting Compose:

| Variable | Purpose |
| :--- | :--- |
| `APP_ENV=production` | Production mode |
| `APP_DEBUG=false` | Never expose stack traces |
| `APP_KEY` | Laravel application key |
| `APP_URL` | Public HTTPS URL |
| `APP_LOCALE=id`, `APP_FALLBACK_LOCALE=en` | Indonesian messages; `en` supplies fallback keys |
| `DB_CONNECTION=pgsql`, `DB_HOST=db`, `DB_PORT=5432` | PostgreSQL connection |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database credentials |
| `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true` | HTTPS session cookie; `SESSION_ENCRYPT=true` is required in production (`.env.example` comments it and ships `false` for local development) |
| `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` | Same-origin SPA domains |
| `BROADCAST_CONNECTION=reverb` | Realtime driver |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Reverb credentials |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Server-side Reverb target |
| `REVERB_ALLOWED_ORIGINS` | Comma-separated allowed WebSocket origins (trimmed, empties filtered). `.env.example` ships `*` for local development; production must set the exact public hostnames |
| `REVERB_APP_RATE_LIMITING_ENABLED=true`, `REVERB_APP_MAX_CONNECTIONS` | Production Reverb hardening: enable per-app rate limiting and set a connection cap sized to the deployment (no default cap in `config/reverb.php`) |
| `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | SPA build-time Reverb values |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | R2/S3 token (operator-only; never shown to the owner UI) |
| `AWS_DEFAULT_REGION` | `auto` for R2; confirm with the operator |
| `AWS_ENDPOINT` | R2/S3 endpoint URL |
| `AWS_BACKUP_BUCKET` | Private backup bucket. Leave the key absent to fall back to `AWS_BUCKET`, or set it explicitly; an empty `AWS_BACKUP_BUCKET=` suppresses the fallback and remote backup counts as unconfigured |
| `AWS_BACKUP_PREFIX` | Object key prefix, default `pos-alja-backups` |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `false` for R2 unless the operator requires path-style |
| `BACKUP_REMOTE_ENABLED` | Seeds `backup_settings.remote_enabled` on first access; the owner UI is authoritative afterwards |
| `BACKUP_LOCAL_AT=02:00`, `BACKUP_REMOTE_AT=02:30` | Seed times, application timezone |
| `BACKUP_TIMEOUT=600` | `pg_dump` and job timeout, seconds |
| `BACKUP_REMOTE_QUOTA_MB=10240` | Quota used for the usage percentage and warnings |
| `BACKUP_PG_DUMP` | Optional `pg_dump` binary override; empty means `pg_dump` on `PATH` |
| `BACKUP_PG_RESTORE` | Optional `pg_restore` binary override used by dump verification (`pg_restore --list`); empty means `pg_restore` on `PATH` |
| `BACKUP_VERIFY_DUMP` | Enable `pg_restore --list` dump verification after `pg_dump` (default `true`). Read via Laravel `env()` casting, so set an explicit boolean-safe value `true` or `false`; an arbitrary non-empty string casts truthy |
| `BACKUP_STALE_MINUTES` | Active-backup stale threshold in minutes (default `30`) used by the 409 lock, the reaper, and the dashboard alert |
| `TRUSTED_PROXIES` | Exact proxy CIDRs, never `*` unless the proxy is fully trusted |
| `APP_IMAGE`, `WEB_IMAGE` | Shared image tags (`pos-alja-app:latest` / `pos-alja-web:latest` defaults); commented in `.env.example` |
| `NGINX_BIND_HOST`, `NGINX_PORT`, `REVERB_BIND_HOST`, `REVERB_EXTERNAL_PORT` | Host bind/port overrides; defaults are `127.0.0.1`/`80` for Nginx and `127.0.0.1`/`8084` for Reverb (commented in `.env.example`) |

The SPA is built during the Docker image build. Rebuild the `nginx` target whenever the `VITE_REVERB_*` values change.

`config/app.php` defaults `locale` to `id`, but a production `.env` with `APP_LOCALE=en` overrides that default and silently re-enables English API messages even though the SPA copy stays Indonesian.

## 4. Docker Compose

```bash
docker compose up -d --build
docker compose exec app php artisan migrate --force
```

Services:

- `app`: PHP-FPM, Laravel API.
- `nginx`: static SPA plus API proxy; `fastcgi_read_timeout` and `fastcgi_send_timeout` are 600s on `/api` and `/sanctum` only, so large backup downloads are not cut at the default 60s.
- `db`: PostgreSQL with a named volume.
- `reverb`: Reverb WebSocket server.
- `worker`: same image as `app`, command `php artisan queue:work --sleep=3 --tries=1 --timeout=600`, mounts `backupdata`.
- `scheduler`: same image as `app`, command `php artisan schedule:work`; it only dispatches `backup:tick`, so it does not mount `backupdata`.

Named volumes: `pgdata` for PostgreSQL and `backupdata` mounted at `/var/www/html/storage/app/backups` on `app` and `worker`. `app`, `worker`, and `scheduler` share the same Compose environment anchor (`APP_ENV`, `DB_CONNECTION=pgsql`, `DB_HOST=db`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `BROADCAST_CONNECTION=reverb`, etc.), not only `env_file: .env`.

`DB_QUEUE_RETRY_AFTER=900` is set in the Compose environment. It must stay above the job timeout (`BACKUP_TIMEOUT`, default 600) so a long dump is not retried while it is still running. `RunBackup` has `$tries = 1`; a failed job is not retried automatically.

The Compose file reads `.env` through `env_file`. `DB_PASSWORD` is required; there is no default. Do not run `docker compose config` on a production `.env`, because it prints interpolated secrets; use `docker compose config --services` or `--quiet` for validation.

### 4.1 Infrastructure Hardening (2026-12-19)

Branch `feat/infra-security-cicd-hardening` (base `staging` `f5ff693`; Tasks 2-9 commits `b1e1333`..`1edec74`), documented in this change under Task 10. Current-state runtime facts:

- **Images.** `APP_IMAGE`/`WEB_IMAGE` are the shared `pos-alja-app`/`pos-alja-web` images; only `app` and `nginx` carry build blocks, the other services reuse `APP_IMAGE`. The `vendor` stage in `docker/php/Dockerfile` builds an optimized autoloader with Composer and the Composer binary is never copied to the app stage; the app stage does not install `git`/`unzip`, keeps `postgresql-client-16`, and runs no `docker-php-ext-install opcache` (PHP 8.5 ships Zend OPcache built-in; it is configured via `docker/php/opcache.ini`). The app stage copies `docker/php/php.ini`, `opcache.ini`, `zz-fpm.conf`, and `entrypoint.sh`, and runs as `www-data` (non-root). The web stage copies the Nginx config and snippet as root, normalizes permissions, then drops to `USER 101`. **2026-12-19 hardening review follow-up (branch `fix/hardening-review-findings`, base `staging` `02100c6`):** the `vendor` stage is split for layer caching — `composer install --no-dev --no-scripts --no-autoloader` runs on `composer.json`/`composer.lock` only, the app source (`app/`, `bootstrap/`, `config/`, `database/`, `routes/`, `artisan`) is copied after, then `composer dump-autoload --optimize --no-dev --no-scripts` runs, so editing `app/` no longer busts the Composer install layer (final image and the app-stage `package:discover` are unchanged). `reverb`/`worker`/`scheduler` set `pull_policy: never` so a fresh host `docker compose up -d --build` builds `pos-alja-app` locally first and never pulls it from Docker Hub, and `nginx` now also depends on `reverb: service_healthy` alongside `app` (no cycle: `reverb` depends only on `db`). **2026-12-19 real-IP follow-up (branch `fix/hardening-realip-followup`, base `88764b7`):** `pull_policy: never` stays on `reverb`/`worker`/`scheduler` (verified in `docker-compose.yml`; no edit in this follow-up). A future GHCR CD must run `docker compose pull app` explicitly first or switch those services to an env-driven `pull_policy` (for example an `APP_PULL_POLICY` variable defaulting to `never`) — **not implemented now and no new env var is added**.
- **Entrypoint and OPcache.** `entrypoint.sh` runs `config:cache`, `route:cache`, and `event:cache` only when the command is `php-fpm` and `APP_ENV=production`; it never runs migrations (`migrate --force` remains an explicit operator/CD step after a verified backup). `opcache.validate_timestamps=0` means a deploy must recreate containers for new code to take effect; editing mounted files in a running container does not reload PHP code.
- **Build context.** `.dockerignore` excludes `.env` and `.env.*` (except `.env.example`), `database/*.sqlite*`, `bootstrap/cache/*.php`, and the storage framework/testing/private contents, so local state and secrets stay out of images.
- **Logging.** `LOG_CHANNEL=stderr` with `LOG_LEVEL=${LOG_LEVEL:-warning}`; all six services share the `x-logging` json-file rotation (`max-size: 10m`, `max-file: 5`).
- **Networks.** `edge` and `internal` (bridge; `internal` has no external route). `nginx` is edge-only; `app`, `worker`, and `reverb` attach to edge+internal; `scheduler` and `db` are internal-only, so the database is unreachable from Nginx.
- **Healthchecks and startup order.** All six services have healthchecks: `app` probes FPM TCP 9000; `nginx` probes `/up` on 8080 and depends on a healthy `app` and a healthy `reverb`; `reverb` probes TCP 8080; `worker`/`scheduler` check the PID-1 command line; `db` uses `pg_isready`.
- **Hardening flags.** Every service sets `security_opt: no-new-privileges:true`. `cap_drop: [ALL]` applies to `app`, `nginx`, `reverb`, `worker`, and `scheduler`; `db` drops ALL then adds back only `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID`, `SETUID`. Nginx is `read_only` with tmpfs at `/tmp`, `/var/cache/nginx`, and `/var/run`. Memory limits: `nginx` 128m, `reverb` 256m, `scheduler` 256m, `app`/`worker`/`db` 1g. The `worker` stop grace period is 10m so queued backup jobs outlive `BACKUP_TIMEOUT=600` on shutdown.
- **Host ports.** Published ports default to loopback: `${NGINX_BIND_HOST:-127.0.0.1}:${NGINX_PORT:-80}:8080` and `${REVERB_BIND_HOST:-127.0.0.1}:${REVERB_EXTERNAL_PORT:-8084}:8080`. Behind a host TLS reverse proxy, Nginx trusts real-IP headers only from loopback plus RFC1918/RFC4193 ranges (`127.0.0.1`, `::1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `fc00::/7`) with `real_ip_recursive on`, so `$remote_addr`/`$binary_remote_addr` and the login rate-limit bucket are per real client when the immediate peer is the host proxy/`cloudflared`; this resolves the parked RG1 note. Remaining caveat: a direct Cloudflare-edge peer outside those private ranges is not trusted here — add the Cloudflare ranges or edge rate limiting before exposing nginx directly. Because private ranges are trusted, `NGINX_BIND_HOST` must remain loopback/proxy-only (default `127.0.0.1`); if nginx is bound to a LAN or other private address, any private peer could spoof `X-Forwarded-For` and shift the per-client login buckets — narrow the trusted CIDRs to the actual proxy addresses in that case. HSTS belongs at the TLS edge, not on this internal HTTP listener. **2026-12-19 real-IP follow-up (branch `fix/hardening-realip-followup`, base `88764b7`):** `$remote_addr`/`$binary_remote_addr` remain the real client after `real_ip` rewriting (login buckets unchanged), but the five FastCGI locations (`= /api/v1/auth/login`, `^~ /api`, `^~ /sanctum`, `^~ /broadcasting`, `= /up`) now pass `REMOTE_ADDR $realip_remote_addr` immediately after `include fastcgi_params;`, so Laravel `trustProxies` sees the trusted proxy peer and honours `X-Forwarded-Proto`/`X-Forwarded-Host`; `/app` keeps `REMOTE_ADDR $remote_addr` for Reverb (real client). The trusted ranges and `limit_req_zone $binary_remote_addr` are unchanged.
- **Nginx edge.** `docker/nginx/security-headers.conf` is included at server level and in every location that adds headers (headers do not inherit into a location that sets its own `add_header`): `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, and a strict CSP (`default-src 'self'`, `script-src 'self'`, `style-src 'self' 'unsafe-inline'`, `connect-src 'self' ws: wss:`). `server_tokens off` and gzip are on. `POST /api/v1/auth/login` has an exact-match rate limit of `10r/m` with burst 10 (`limit_req_status 429`). `/app` proxies WebSocket upgrades to `reverb:8080` through Nginx, so `443` WSS at the edge can terminate here instead of publishing Reverb directly; since the 2026-12-19 follow-up this is `location ^~ /app/` with Docker-DNS `resolver 127.0.0.11` and a variable upstream (no URI rewrite, so Reverb re-resolves on restart without an Nginx reload), and `Scheme`/`X-Forwarded-Proto` carry `$forwarded_proto` (the inbound `X-Forwarded-Proto`, falling back to `$scheme` when absent). Since the 2026-12-19 real-IP follow-up, `/app` `X-Forwarded-For` carries `$forwarded_for` from the top-level `map $http_x_forwarded_for $forwarded_for` (inbound XFF verbatim, falling back to `$remote_addr` — the real client — when XFF is absent), instead of appending the already-rewritten client address a second time. Cache locations: `/assets/` is immutable (`max-age=31536000`), `/site.webmanifest` and `/theme-init.js` are `no-cache`, and `/index.html` is `no-cache, no-store, must-revalidate`.
- **Theme boot.** The dark-mode boot script is extracted to `frontend/public/theme-init.js` and loaded synchronously with `<script src="/theme-init.js"></script>` in `frontend/index.html`, so the saved theme applies pre-paint (no FOUC) while satisfying the strict CSP `script-src 'self'`; it is served `no-cache` so stale theme logic cannot pin users. The persistence contract is unchanged.

PostgreSQL tuning is passed as `-c` flags on the `db` service `command:` (no config file is mounted):

| Flag | Value |
| :--- | :--- |
| `shared_buffers` | `256MB` |
| `effective_cache_size` | `768MB` |
| `work_mem` | `8MB` |
| `max_connections` | `100` |
| `log_min_duration_statement` | `500` |
| `log_checkpoints` | `on` |
| `log_lock_waits` | `on` |

Verification limit (unchanged): this environment has no Docker CLI/daemon and no PostgreSQL/`pg_dump`, so nothing Docker/PostgreSQL was executed locally and PR CI results are the authoritative PostgreSQL/Docker verification (the local environment cannot run them); the local gate is the native `./init.sh` suite. In PR CI (section 6) the `docker` job builds both images, smoke-checks `php -m`, runs `nginx -t`, boots the web image read-only with the production tmpfs set (`--read-only --cap-drop ALL --tmpfs /tmp --tmpfs /var/cache/nginx --tmpfs /var/run`) and asserts static `/` returns HTTP 200, and validates Compose with `docker compose config --quiet` only — it still never runs `docker compose up`, so Compose runtime behavior (healthchecks, network reachability, full-stack startup) is **not** CI-verified and remains a live-operator follow-up, and local Docker runtime evidence stays CI-only because this environment has no Docker CLI/daemon; the `backend-pgsql` 4-shard matrix jobs (`backend-pgsql (<shard>)`) do execute PostgreSQL 16 migrations/seed/tests in CI.

## 5. Native Development

```bash
./init.sh
php artisan serve
php artisan reverb:start --host=0.0.0.0 --port=8080
npm --prefix frontend run dev
```

The SPA runs on `http://localhost:5173`; Vite proxies `/api`, `/sanctum`, and `/broadcasting` to `http://127.0.0.1:8000`.

## 6. CI

`.github/workflows/ci.yml` runs on `main`, `staging`, and pull requests:

- Backend: Composer install, tests, Pint `--test`, PHPStan, Composer audit on PHP 8.5.
- Frontend: Node 26, `npm audit --omit=dev --audit-level=high`, typecheck, lint, Vitest, production build.
- `backend-pgsql`: a 4-shard GitHub Actions matrix (`fail-fast: false`) named `backend-pgsql (<shard>)` running the full union of the test suite against a PostgreSQL 16-alpine service (migrate, seed with `SEED_MODE=minimal`, `migrate:fresh`, then the shard's `php artisan test` invocation with pgsql env overrides; the SQLite-PRAGMA-only `OperationsMigrationSqliteTest` remains skipped on PostgreSQL because it asserts SQLite in-place rebuild behavior while PostgreSQL alters tables in place). Shards: `seeders-heavy-a` runs `php artisan test --group=seeders-heavy-a` (the single 30-day stock-never-negative test); `seeders-heavy-b` runs `php artisan test --group=seeders-heavy-b` (the single 30-day December-anchor test); `seeders-rest` runs `php artisan test --group=seeders --exclude-group=seeders-heavy-a --exclude-group=seeders-heavy-b` (the remaining 82 `SeedersTest` tests); `other` runs `php artisan test --exclude-group=seeders` (2369 non-seeder tests currently: the original 2341 plus 3 `DocumentNumberTest` and 20 `InvoiceDateNormalizationTest` tests added by the 2026-12-19 follow-up and its reviewer fix round, plus 5 `InvoiceDateNormalizationTest` non-mutation regression tests added by the 2026-12-19 real-IP follow-up). Coverage union is 1+1+82+2369 = 2453 tests. PHPUnit group attributes were added to `SeedersTest` (`#[Group('seeders')]` on the class, `seeders-heavy-a`/`seeders-heavy-b` on the two 30-day tests); PHPUnit's `--exclude-group` does not split comma-separated values in this version, so the repeated `--exclude-group` flags in `seeders-rest` are intentional. The local suite still runs on SQLite; this matrix is the PostgreSQL execution proof. Measured performance (2026-12-19 as-built record, run 50492315924 at head `f59d54cc`, all jobs passed; that run's union was 2425 tests — 2341 non-seeder — before the follow-up tests above): baseline unsharded passing run 50481118798, job 2939s / Run tests 2901.78s; tuned-only experiment run 50486302383 showed no gain (job 2992s / Run tests 2948.47s; tuning reverted in `f59d54cc`); sharded max shard `backend-pgsql (seeders-heavy-a)` job 766s / Run tests 721s — job-wall speedup 3.84x (73.9% reduction), tests speedup 4.02x (75.1% reduction), exceeding the >200% (3x) target.
- `docker`: builds the `app` and `web` image targets, smoke-checks `php -v` and `php -m` (including `Zend OPcache`), asserts `pg_dump`/`pg_restore` are on PATH and the container user is non-root `www-data`, runs `nginx -t` with `app`/`reverb` added as hosts, boots the web image read-only with the production tmpfs set and asserts static `/` returns HTTP 200, and validates Compose with `docker compose config --quiet` using a temporary dummy `.env` (`DB_PASSWORD=ci-dummy`, `REVERB_APP_KEY=ci-dummy`; the file is never printed). Trivy scans both images for HIGH/CRITICAL (unfixed ignored): the app scan is now **blocking** (`exit-code: '1'`, baseline `pos-alja-app:ci` CLEAN with 0 HIGH/CRITICAL in run `50496110576` job `155809141489`), while the web scan stays report-only (`exit-code: '0'`): at the PR #154 baseline (run `50496110576`) it carried 78 HIGH/CRITICAL findings from its Alpine 3.21.3 base; the web base is now upgraded to `nginxinc/nginx-unprivileged:1.28-alpine` in the 2026-12-19 real-IP follow-up, but web Trivy remains report-only pending the PR CI baseline — flip web to `'1'` only after PR CI confirms zero HIGH/CRITICAL (debt recorded in `docs/requirements/implementation-gaps.md`). The `backend-pgsql` job no longer installs the `postgresql-client` apt package (no `psql`/`pg_dump` is invoked there; PHP `pdo_pgsql` is the only client path).

Workflow hygiene: a concurrency group keyed on the workflow ref cancels superseded runs (`cancel-in-progress: true`); all actions are SHA-pinned with version comments (checkout v4, cache v4, setup-node v4, setup-php v2, setup-buildx v4.4.1, build-push v7.4.0, trivy v0.36.0); `permissions: contents: read`; Composer dependencies are cached keyed on `composer.lock` in the backend jobs. Dependabot tracks Docker images weekly against `staging` for `/docker/php` and `/` (parked verification: if Compose-referenced image updates do not appear from the root `docker` ecosystem, switch that entry to the `docker-compose` ecosystem in GitHub).

CI does not auto-commit formatting changes. Local Task 11 pre-merge verification passed (`./init.sh`: backend 2417 tests / 42134 assertions; frontend 1713 tests / 163 files; typecheck/lint/build pass); after merging staging (#152/#153), the first test-side PostgreSQL portability fixes, and the second fix batch (the one 2026-12-19 repair migration plus `Invoice` date accessors), the local follow-up gate also passed (`./init.sh`: backend 2425 tests / 42388 assertions; frontend 1764 tests / 163 files; typecheck PASS; lint PASS with 0 errors / 68 warnings; build PASS; Pint, PHPStan 0, and composer audit PASS). PR CI results for the `backend-pgsql` 4-shard matrix (`backend-pgsql (<shard>)`, union 2425 tests in the measured run 50492315924 at `f59d54cc`, before the 2026-12-19 follow-up tests; current matrix union is 2453 tests — `other` 2369 + 1 + 1 + 82; see the measured-performance record on the `backend-pgsql` bullet above: baseline 2939s job / 2901.78s Run tests vs max shard 766s / 721s, 3.84x wall / 4.02x tests), `docker`, Trivy, and `npm audit` are the authoritative PostgreSQL/Docker verification because this environment has no Docker or PostgreSQL and cannot run them locally. Browser smoke was not run locally (tooling/server not started), and the Vite >500kB chunk warning is pre-existing.

**2026-12-19 repair migration (current state):** `2026_12_19_000001_rename_products_branch_id_foreign_key.php` is additive and idempotent — constraint rename only (`"1"` to `products_branch_id_foreign` on the `products.branch_id` FK), no data or column change, and `down()` is a documented no-op (FK semantics unchanged). It deploys before app traffic as part of the normal `php artisan migrate --force` step; no backup gate is required for this rename. The PostgreSQL-specific escaped `ALTER TABLE ... RENAME CONSTRAINT` is a documented explicit exception to the no-platform-raw-SQL rule because Laravel has no portable constraint-rename API; the migration no-ops off PostgreSQL (SQLite does not preserve/enforce FK constraint names) and adds no standalone `products.branch_id` index.

## 7. Backups

PB-10 implements FR26. Run rows are recorded in `backups` and audited:

1. **Manual by the owner.** `POST /api/v1/backups` returns `202` and queues the job; the dump never runs in the request. Destination is `both` (local + R2) when remote backup is enabled and configured, `local` when remote is disabled, and `422` with no row when remote is enabled but unconfigured. The check and row creation lock `backup_settings`; any `queued`/`running` backup within `BACKUP_STALE_MINUTES` returns `409` `Backup lain sedang berjalan.`.
2. **Scheduled local.** `backup:tick` queues a local run when the owner-set local time is due and local backup is enabled.
3. **Scheduled remote (R2/S3).** `backup:tick` queues a remote-only run when the owner-set remote time is due and remote backup is enabled. When both destinations are due together, the tick creates one `destination=both` row. A dispatch failure marks the row failed and leaves the schedule date unstamped for the next tick.

### 7.1 Scheduling And Settings

- `routes/console.php` schedules `backup:tick` every minute with `withoutOverlapping(5)`: the mutex expires after five minutes, not the framework default 24 hours. It also schedules `backup:reap-stale` every 15 minutes with `withoutOverlapping(5)` to fail `queued`/`running` rows older than `BACKUP_STALE_MINUTES` and clean their pending files.
- The tick locks the `backup_settings` singleton row, skips while any active backup exists, creates one `destination=both` row when local and remote are due together, and stamps `last_local_date`/`last_remote_date` only after queue dispatch succeeds, so a dispatch failure retries on the next tick.
- The tick reads `backup_settings` every run, so owner time/retention changes apply on the next tick without a scheduler restart. A missed time catches up on the next tick after downtime; `last_local_date`/`last_remote_date` stop duplicate daily runs.
- Defaults seed from `config/backup.php` on first access: local enabled at `02:00`, remote at `02:30` (application timezone, `Asia/Jakarta`), remote disabled by `BACKUP_REMOTE_ENABLED=false`. After the row exists, the database is the source of truth and env values are initial defaults only.
- The owner edits enable flags, times, and retention at `/owner/backups`. R2 credentials are never editable there; the operator sets them in `.env`.

### 7.2 Retention And Quota

- Retention is GFS per destination, applied only to the destinations written by that run.
- Default windows: local 30/12/12/3 and remote 7/4/12/3 (daily/weekly/monthly/yearly). The owner may change them within 7-90, 4-52, 6-24, and 1-10.
- Selection keeps the newest file overall, the newest file in the current and previous daily/weekly/monthly/yearly periods, and every pinned filename. Everything else in the destination tree `YYYY/MM/DD/*.dump` is deleted; the matching `local_path` or `remote_path` is set to `null` and the history row remains.
- Pinned files are exempt from deletion, still count toward usage, and can still be downloaded. Unpinning makes a file eligible on the next successful run. Only `success`/`partial` rows with an available local or remote file can be pinned (422 on `pinned` otherwise); failed/empty unpinned rows with no available file can be deleted through `DELETE /api/v1/backups/{backup}` (204). Both write audit rows.
- A retention window below 1 fails closed (the prune throws) rather than deleting everything; the failure is recorded in `meta.retention_error` and does not change a successful dump/upload status.
- `POST /api/v1/backups/prune` (owner, `sensitive`) applies retention on demand; it returns 409 `Backup lain sedang berjalan.` while an active backup exists and runs local and configured remote retention in independent try/catch blocks, returning `pruned` counts plus any per-destination `errors` and a `PRUNE` audit row. A partial failure does not roll back local deletions.
- Lowering retention is irreversible on the next successful run; raising it cannot restore deleted files.
- R2 quota defaults to 10 GB (`BACKUP_REMOTE_QUOTA_MB=10240`). `remote_usage_percent = remote_usage_bytes / remote_quota_bytes * 100`, computed from tracked rows; local usage is `local_usage_bytes`. The page warns at 80% (amber) and 100% (red); the app never deletes archives or rewrites retention to meet the quota.

### 7.3 Image And Compose

- The app image adds the PGDG repository and `postgresql-client-16`, then creates `storage/app/backups` and `storage/app/backup-tmp` before the `www-data` chown. `pg_dump` and `pg_restore` must be on `PATH` for `www-data`; `pg_restore` is required both for manual restore and for the `pg_restore --list` dump verification (`BACKUP_PG_RESTORE`, `BACKUP_VERIFY_DUMP`). Verification stamps `verified_at` and stores `sha256` on the backup row; a failed verification fails the run.
- Application code stays root-owned and read-only at runtime; the image normalizes it with `chmod -R a+rX,go-w` so `www-data` can read and traverse it, and only `storage` and `bootstrap/cache` are chowned to `www-data` for writes.
- The web stage normalizes `/usr/share/nginx/html` the same way, because build contexts with a restrictive umask produce 600 files that nginx workers cannot read.
- `worker` runs `php artisan queue:work --sleep=3 --tries=1 --timeout=600` and mounts the `backupdata` volume at `/var/www/html/storage/app/backups`. A backup is queued, never inline; without a worker the row stays `queued`.
- `scheduler` runs `php artisan schedule:work` and does not mount the volume.
- `DB_QUEUE_RETRY_AFTER=900` must exceed the job timeout (`BACKUP_TIMEOUT=600`).
- nginx sets `fastcgi_read_timeout 600s` and `fastcgi_send_timeout 600s` on the `/api` and `/sanctum` locations only; `/broadcasting`, `/up`, and static files keep nginx defaults. A large local or R2 download is not cut at 60 seconds.
- Remote-only runs dump to `storage/app/backup-tmp` and delete the temporary file after upload; `both` dumps once to the local volume and uploads that file. Retention never sees temp files.

### 7.4 Required Environment

The backup and R2 variables are listed once in the required-environment table in section 3. This section adds only the production requirements: keep the bucket private, enable R2 server-side encryption, use TLS, and scope the token to the backup bucket. Client-side encryption is deferred; the dump is not encrypted by the app. `.env.example` ships `AWS_DEFAULT_REGION=us-east-1`; R2 needs `auto`, so confirm that value and `AWS_USE_PATH_STYLE_ENDPOINT` with the operator. `BACKUP_VERIFY_DUMP` is read through Laravel's `env()` casting; set it to `true` or `false` explicitly so the boolean is unambiguous. `POST /api/v1/backup-settings/test-r2` probes the configured bucket with a temporary `.healthcheck-<uuid>.txt` object and returns a generic success/failure message without exposing credentials; failed probes are logged with actor context only.

### 7.5 Restore Procedure

No restore API or UI exists. Restore is an operator procedure. Never restore over the application database.

1. Create a scratch database in the running PostgreSQL:

   ```bash
   docker compose exec -e PGPASSWORD=<password> worker createdb -h db -U <user> <scratch_db>
   ```

2. For a local volume backup, restore the dump into the scratch database:

   ```bash
   docker compose exec -e PGPASSWORD=<password> worker pg_restore --clean --if-exists --no-owner -h db -U <user> -d <scratch_db> /var/www/html/storage/app/backups/YYYY/MM/DD/<file>.dump
   ```

3. For an R2 backup, download the object first (an S3 client or `rclone copy` from `<bucket>/<prefix>/YYYY/MM/DD/<file>.dump` on the host), copy it into the worker with `docker compose cp ./<file>.dump worker:/tmp/<file>.dump`, then run the same `pg_restore` with `/tmp/<file>.dump`.

4. Verify the restored copy and drop the scratch database:

   ```bash
   docker compose exec -e DB_DATABASE=<scratch_db> worker php artisan migrate:status
   docker compose exec -e PGPASSWORD=<password> worker psql -h db -U <user> -d <scratch_db> -c "select count(*) from invoices;"
   docker compose exec -e PGPASSWORD=<password> worker psql -h db -U <user> -d <scratch_db> -c "select count(*) from payments;"
   docker compose exec -e PGPASSWORD=<password> worker dropdb -h db -U <user> <scratch_db>
   ```

5. Record the drill in this section and in the session handoff.

| Drill owner | Date | Dump file | Local/R2 | Result |
| :--- | :--- | :--- | :--- | :--- |
| Not run | - | - | - | RPO/RTO unclaimed |

Drill status: **not verified.** This environment has no Docker CLI, no PostgreSQL 16 server, and no `pg_dump`/`psql`, so no restore was executed and no RPO (<= 24 h) or RTO (<= 4 h) evidence exists. The test suite runs on SQLite with a fake dumper and `Storage::fake('backups-s3')`. A live R2 upload is also unverified.

### 7.6 Known Limitations

- The dump covers PostgreSQL only. Uploaded files and object-storage assets are not backed up.
- No client-side encryption, no point-in-time recovery, and no WAL archiving.
- No in-app restore and no backup of the backup.
- `backup:reap-stale` fails stale `queued`/`running` rows every 15 minutes (`withoutOverlapping(5)`) using `BACKUP_STALE_MINUTES`, cleaning pending files and writing one `BACKUP` audit row. A killed worker is therefore cleared within roughly one reaper interval after the threshold, and the page also labels the row `Mungkin macet` after 30 minutes. Automatic retry of the failed run is still not implemented.
- Dump verification depends on `pg_restore` being available and `BACKUP_VERIFY_DUMP` being set to a boolean-safe value; a verification failure marks the run failed and clears `sha256`/`verified_at`. Live `pg_restore --list` execution is unverified in this environment.
- The first real dump size is unknown, so whether the lean R2 set fits the free tier is unmeasured. The defaults are 7/4/12/3 on R2 and 30/12/12/3 locally.
- The `change()` migration (`backups.filename` nullable), the Docker image with `postgresql-client-16`, and the nginx config are unverified in this environment (no Docker, no `pg_dump`, no nginx binary).
- UI smoke and 390/768/1440 screenshots are recorded in `.ai-docs/screens/pb10/`; dark mode remains unverified.

### 7.1 Irreversible Drop Migrations

The Unit A drop migrations (`2026_11_27_000003_drop_product_category_discounts_table.php` and `2026_11_27_000004_drop_attribute_types_table.php`) are irreversible. Their `down()` methods recreate empty tables only; dropped rows cannot be recovered.

Before `php artisan migrate --force` on any database that may contain rows in `product_category_discounts` or `attribute_types`, take and verify a backup: at minimum `pg_dump -Fc -t product_category_discounts -t attribute_types <database>` (a full database dump is also acceptable), confirm it restores, and get Owner approval to proceed. If either table is non-empty and no verified backup exists, stop.

### B4 Pricing Redesign (Irreversible Drop)

Four migrations run in filename order: `2026_11_27_000011_create_product_quantity_discounts_table.php` (new global tiers), `000012_add_pricing_snapshots_to_orders_table.php` (six order columns), `000013_drop_pricing_id_from_orders_table.php`, and `000014_drop_pricing_and_attribute_pricing_tables.php`. They use only portable Schema/Builder operations with no platform-specific raw SQL; SQLite rebuilds tables for column drops while PostgreSQL issues native `DROP COLUMN`/`DROP TABLE`. The automated suite exercises them on SQLite; PostgreSQL DDL and rollback on a populated database remain unverified here.

The last two migrations are irreversible: every `pricing` and `attribute_pricing` row and every `orders.pricing_id` value is deleted with no backfill. Historical orders keep their money snapshots but render null product/material identity. `down()` restores only empty tables or the `pricing_id` column, never the dropped rows.

Before deploying to any database that may hold matrix rows, take a verified backup (`pg_dump -Fc <database>` or a verified equivalent), confirm it restores to a scratch database, record the dump location and verification result, and get Owner approval. If a verified backup is absent, stop the deploy. Run the backend and migration first, then the SPA: the old SPA shows `Matriks Harga` and sends `pricing_id`, so it cannot operate against the new API. Rollback requires restoring the verified dump; a partial `migrate:rollback` does not recover data.

### Expense Accounting Fixes (Irreversible Drop And Lossy Normalization)

Three new migrations run in filename order:

1. `2026_12_01_000001_add_payment_method_and_drop_type_from_expenses_table.php` adds `payment_method` (`string(20)`, NOT NULL, default `Cash`) and drops `type` in a separate `Schema::table` closure so SQLite rebuilds the table safely. `down()` re-adds `type` with default `laba` and drops `payment_method`; the original values are not recoverable.
2. `2026_12_01_000002_add_void_columns_to_expenses_table.php` adds nullable `voided_at`, nullable `voided_by` (UUID FK to `users` with `nullOnDelete`), and nullable `void_reason`. `down()` drops the foreign key before the three columns in the same callback so the SQLite foreign-key rebuild stays portable.
3. `2026_12_01_000003_normalize_expense_categories.php` reads the distinct `category` values through the query builder and updates them in PHP: `Bahan Baku -> Supplies`, `Gaji -> Salary`, `Sewa -> Rent`, `Listrik & Air -> Utilities`, `Maintenance`/`Transport`/`Marketing` pass through, `Operasional -> Office`, and `Lain-lain`, `Petty Cash`, unknown, empty, or null -> `Other`. There is no platform-specific raw SQL, `lower()`, or `CASE WHEN`. The migration is idempotent and `down()` is a documented no-op; original free-text values cannot be reconstructed.

No merged migration was edited. All three use portable Schema/Builder operations and are exercised on SQLite; PostgreSQL DDL, the `down()` FK rebuild, and void concurrency under `lockForUpdate()` remain unverified here.

**Backup gate:** before running these migrations against any persistent database, export the full `expenses` table and record its row count and distinct `category` and `type` values, verify that the backup restores to a scratch database, and obtain Owner approval of the legacy mapping above. If no verified backup exists, stop. `down()` restores structure only, never the dropped `type` values or the original category strings; recovery requires the verified dump. Tests run `RefreshDatabase` on SQLite `:memory:` and do not touch persistent data, so this gate applies to deployment only.

Deploy the API (migrations and backend) before the SPA: the new form sends `payment_method` and the nine-category list, and the void action needs the new `POST /expenses/{expense}/void` route.

### Material Availability Flags (Additive)

`2026_11_27_000005_add_is_active_to_materials_and_material_branch_stock.php` adds `materials.is_active` and `material_branch_stock.is_active`, both boolean default `true`. Existing rows read true. It has no backfill, no data loss, and no index. Run `php artisan migrate --force` as usual; `down()` drops only the two flags, so stock, ledger, and history remain.

Take the usual verified pre-deploy backup. The B4 pricing-matrix removal has since dropped the `pricing` table, so this historical pre-flight check is no longer runnable; material availability is now enforced from `materials.is_active` and `material_branch_stock.is_active`, and new quote/invoice lines carry their own `material_id`. Have the Owner decide whether materials should remain orderable; no automatic data change is made. Deploy the API (migration and backend) before the SPA. The old SPA ignores the new fields and keeps working against the new API; the availability toggles require the new API, because the PATCH routes return 404 against an older API.

### Attribute Types (Additive + Column Widening)

`2026_11_27_000006_create_attribute_types_and_widen_attributes_type.php` widens `attributes.type` from 20 to 100 characters and creates `attribute_types` with unique `name` and `slug` (both 100), `sort_order`, `is_active`, and indexes on both. It seeds Finishing (`finishing`), Potong (`cut`), and Display (`display`) at sort orders 1/2/3, then backfills every other non-empty legacy `attributes.type` with its exact slug and a headline name, suffixing a numeric name on collision. Attribute rows are not rewritten; the seed/backfill is idempotent, while `create`/`change` are not re-runnable. `down()` drops the new table; `attributes.type` intentionally stays at 100 so stored values are not truncated.

Take the usual verified pre-deploy backup, then deploy the API (migration and backend) before the SPA. The old SPA ignores the new fields and keeps working against the new API, because the only finishing/display options it sends exist as seeds.

Run these read-only checks on PostgreSQL after migrating:

```sql
SELECT character_maximum_length FROM information_schema.columns
WHERE table_name = 'attributes' AND column_name = 'type';
-- expect 100
SELECT count(*) FROM attribute_types; -- expect >= 3
SELECT a.type FROM attributes a
LEFT JOIN attribute_types t ON t.slug = a.type
WHERE t.id IS NULL; -- expect 0 rows
SELECT count(*) FROM attributes WHERE type = ''; -- expect 0; inspect before deploy
```

SQLite does not enforce varchar length, so the widening, the seed/backfill, and long-slug storage must be verified on PostgreSQL, not by the SQLite test suite.

### Product Composition And Nullable Pricing (B2)

Two new migrations are additive in `up()` and run in filename order:

1. `2026_11_27_000007_add_product_composition_columns_and_pivots.php` adds `products.requires_material` and `products.uses_attributes` (boolean, default `true`, cast boolean) and creates `attribute_type_product` and `attribute_product`. Each pivot has a composite primary key on its two UUID columns, foreign keys to `products` and `attribute_types`/`attributes` with `cascadeOnDelete()`, and timestamps. There is no backfill: existing products keep both flags true and both pivots empty, which means all active types/attributes, so current behavior is preserved until an Owner edits the product. `down()` drops both pivots and the two columns; configured memberships are lost on rollback.
2. `2026_11_27_000008_make_pricing_material_id_nullable.php` changes `pricing.material_id` to nullable with `change()` and no backfill; existing rows are untouched. On SQLite `change()` rebuilds the table; `NoMaterialOrderApiTest` asserts the rebuilt table still has the `material_id` foreign key to `materials` with `cascade` on delete. On PostgreSQL run the migration normally and verify the column and constraint explicitly (the SQLite suite does not execute PostgreSQL DDL):

   ```bash
   docker compose exec app php artisan migrate --force
   docker compose exec db psql -U <user> -d <database> -c "select column_name, is_nullable from information_schema.columns where table_name = 'pricing' and column_name = 'material_id';" -c "select conname, confrelid::regclass from pg_constraint where conrelid = 'pricing'::regclass and confrelid = 'materials'::regclass;"
   ```

   Expect `is_nullable = YES` and a foreign key from `pricing` to `materials`. A null `material_id` is only valid for a product with `requires_material = false`; the API rejects other pairings.

`down()` on the nullable migration refuses to run while any `pricing` row still has a null `material_id`: it throws `RuntimeException` with `Tidak dapat mengembalikan pricing.material_id menjadi NOT NULL selama masih ada baris tanpa bahan.` Rollback procedure: take a verified backup first, then either delete the no-material pricing rows or backfill `material_id` with valid material UUIDs, verify with `select count(*) from pricing where material_id is null;` (expect 0), and only then run `php artisan migrate:rollback --step=1`. Never backfill a material for a product that has `requires_material = false`. The pivot-migration rollback is a separate step and drops configured memberships.

Rollout order: deploy the product flags/pivots migration and API first, then the nullable `pricing` migration and API, then the SPA. The old SPA ignores the new flags and name arrays and keeps working against the new API; the `Tanpa bahan` option and product capability selects require the new SPA. No new route or environment variable is introduced. PostgreSQL DDL and the `down()` rollback with null rows present remain unverified in this environment (SQLite tests only).

### Printing Catalog And Pricing (Data Repair, Irreversible)

Six migrations run in filename order:

1. `2026_12_04_000001_add_pricing_unit_and_material_usage_to_attributes.php` adds `attributes.pricing_unit` (string 20, default `per_pcs`), `attributes.material_usage_per_unit` (`decimal(12,4)`, nullable), and the same two nullable columns to `attribute_product`; it then backfills seeded attributes and infers `per_m2` only when every linked product is `m2`. `down()` drops the columns and loses the backfilled values.
2. `2026_12_04_000002_add_yield_quantity_to_material_product.php` adds `material_product.yield_quantity` (`decimal(12,4)`, default `1.0000`) and sets `2.0000` for the two A5 paper products. `down()` drops the column and the seeded yields.
3. `2026_12_04_000003_add_design_mode_and_fee_to_orders.php` adds `orders.design_mode` (string 20, default `design_service`) and `orders.design_fee` (`decimal(15,2)`, default `0.00`), then sets `file_ready` for rows with `requires_design = false` and zeroes every fee. `down()` drops both columns and loses stored modes/fees.
4. `2026_12_04_000004_backfill_and_dedupe_attributes.php` copies legacy global attributes into each using branch, rewires `attribute_product` and the order JSON in chunks of 500, merges same-`(branch_id, name)` duplicates into the oldest active row, and deletes the globals inside one `DB::transaction()`. It is idempotent and **irreversible**: `down()` is empty, and the original global IDs, merged duplicate rows, and old order JSON cannot be reconstructed from the new rows.
5. `2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php` calls `CatalogBranchRepair::assertNoProductDuplicates()` first (fails with the `(branch_id, name)` pairs when active product duplicates exist), snapshots `attribute_product`, changes `attributes.branch_id` to NOT NULL, restores the pivots, and creates the partial unique indexes `products_branch_id_name_unique` and `attributes_branch_id_name_unique` with `WHERE deleted_at IS NULL`. On SQLite the nullable-to-NOT-NULL `change()` rebuilds the table; the pivot snapshot/restore plus the `nullable` guard make a re-run safe, because dropping the table would otherwise drop the partial predicate. `down()` drops the indexes and makes the column nullable again; the branch copies and merges from `000004` are not reverted.
6. `2026_12_04_000006_normalize_product_categories.php` renames a legacy `NOTA` category to `Nota`, merges it into an existing `Nota` row (repointing products and materials), and fills empty seeded descriptions. The rename/merge is irreversible; `down()` is a no-op.

**Backup gate:** before `php artisan migrate --force` on any persistent database, take a verified `pg_dump -Fc <database>`, confirm it restores to a scratch database, record the dump location and verification, and obtain Owner approval. `000004` and `000006` cannot be rolled back, and `000005` fails the whole deploy when duplicate product names exist. Pre-flight the product duplicates read-only:

```sql
SELECT branch_id, name, count(*)
FROM products
WHERE deleted_at IS NULL
GROUP BY branch_id, name
HAVING count(*) > 1;
```

Resolve the returned pairs by merging or renaming products before migrating; the migration does not merge products automatically. Time `000004` on a production-sized copy: its cost grows with attribute, `attribute_product`, and order counts. Run the API (migrations and backend) before the SPA, because the new attribute/product payloads (`branch_id`, `pricing_unit`, `material_usage_per_unit`, `material_yields`, `attribute_overrides`) and the design fields are required by the new UI. `pricing_unit`/usage/yield data and the `Nota` rename are not recoverable from a partial `migrate:rollback`; recovery requires the verified dump. All six migrations are exercised on SQLite; PostgreSQL DDL for the NOT NULL `change()`, the partial-index DDL, and the populated-data repair remain unverified in this environment.

### Owner Audit Fixes (Additive, No Backfill)

One new migration runs after the six 2026-12-04 catalog migrations:

1. `2026_12_04_000007_add_unit_cost_to_wasted_materials.php` adds nullable `wasted_materials.unit_cost` (`decimal(15,2)`, no default) with **no backfill**; `down()` drops the column and the snapshotted costs. New waste rows store the branch-effective material cost at logging time, while legacy rows keep `unit_cost = null` and reports fall back to the current branch-effective cost. Historical waste cost is therefore exact only for rows written after the deploy.

The other owner-audit changes need no migration: `App\Rules\BranchFilter` is application code, the service-level row locks and guards are already in the schema, and the tier, dashboard, expense, and audit changes reuse existing columns. No new environment variable, route family, or dependency is introduced. Deploy the API before the SPA because the renamed `revenue`/`cash_collected` dashboard and net-profit fields, `voided_by`, and the audit `branch_id` filter are read by the new UI. Run the migration on SQLite and PostgreSQL; PostgreSQL DDL for the nullable column is straightforward but remains unexercised in this environment, and the last-active-branch `lockForUpdate()` is a no-op on SQLite, so its concurrency stays unverified until a PostgreSQL run.

### Batch 2 Admin Ops (Additive, 2026-12-15)

Three portable additive migrations run in filename order, all with reversible `down()`:

1. `2026_12_15_000001_add_security_columns_to_users_table.php` adds `users.must_change_password` (boolean, default `false`, not null), `users.last_login_at` (nullable timestamp), and `users.session_version` (unsigned integer, default `1`, not null).
2. `2026_12_15_000002_add_request_meta_and_indexes_to_activity_logs_table.php` adds nullable `activity_logs.ip_address` (`string(45)`) and `user_agent` (`string(512)`), plus indexes `activity_logs_branch_id_index`, `activity_logs_action_index`, and `activity_logs_model_type_index`.
3. `2026_12_15_000003_add_verification_columns_to_backups_table.php` adds nullable `backups.sha256` (`string(64)`) and `verified_at` (timestamp).

No backfill is required: existing users keep `must_change_password = false` and `session_version = 1`, existing audit rows have null IP/user-agent, and existing backups have null checksum/verification time. Deploy the API before the SPA: the new UI uses `/users/{user}/reset-password`, `/users/{user}/revoke-sessions`, `/audit-logs/export`, `/audit-logs/{id}`, `/backups/prune`, `/backups/{id}` delete, `/backup-settings/test-r2`, `receipt_settings`, and `backup_alert`, and `POST /branches`/`PUT /branch-settings` accept the flat receipt keys. Configure `BACKUP_VERIFY_DUMP=true`, `BACKUP_STALE_MINUTES=30`, and `BACKUP_PG_RESTORE=pg_restore` (or leave defaults) and ensure the scheduler runs both `backup:tick` and `backup:reap-stale`. PostgreSQL DDL for the three migrations remains unverified locally (SQLite suite only).

## 8. Deployment Checklist

1. Set production `.env` values, including HTTPS session and Sanctum domains.
2. Build and start Compose.
3. For databases with B4 matrix rows (or Unit A drop-table rows), verify the backup and Owner approval first, then run migrations.
4. Confirm `/up` returns 200.
5. Run `php artisan tinker --execute="echo app()->getLocale();"`; it must print `id`.
6. Log in through the SPA; verify CSRF, cookies, and one flow per role.
7. Confirm Reverb connects and `OrderUpdated` arrives on the private channel.
8. Confirm the SPA is served from `frontend/dist` and API paths never return the SPA shell.
9. Confirm the `worker` and `scheduler` services are running; `docker compose exec scheduler php artisan schedule:list` must show `backup:tick` every minute and `backup:reap-stale` every 15 minutes, each with `withoutOverlapping`.
10. Open `/owner/backups`; save settings, run one manual backup, confirm it leaves `queued`, and download the file. Inspect `backups` and the `BACKUP` audit row.
11. Run the restore drill in section 7.5 and record the result; until then RPO/RTO stay unclaimed.
12. Record any skipped verification in the change description.
13. For B2, verify `attribute_type_product`, `attribute_product`, and both new `products` flags. The nullable `pricing.material_id` check was relevant before B4 dropped the table; record that PostgreSQL DDL and the null-row rollback remain unverified here.
14. For B4, confirm the verified pre-deploy backup and Owner approval, then verify `product_quantity_discounts`, the six `orders` snapshots, and the absence of `pricing`, `attribute_pricing`, and `orders.pricing_id`. Confirm the SPA has no `Matriks Harga` page; record that PostgreSQL DDL and a populated-database rollback remain unverified here.
15. For the expense accounting fixes, confirm the exported `expenses` row count and distinct `category`/`type` values, the verified backup, and Owner approval of the legacy mapping before migrating. After migration verify that `type` is gone, `payment_method` defaults to `Cash`, all category values are in the nine-value list, and void rows remain listable but absent from reports; record that PostgreSQL DDL, the `down()` FK rebuild, and void concurrency remain unverified here.
16. For the printing catalog and pricing change, run the product-duplicate pre-flight query, confirm the verified backup and Owner approval, then migrate. After migration verify `attributes.branch_id` is NOT NULL, no attribute has a null branch, both partial unique indexes exist, seeded attributes carry their pricing units, `Brosur A5 Full Colour`/`Flyer A5` carry yield `2.0000`, the `Nota` category is canonical (no `NOTA` row), and `orders.design_mode`/`design_fee` are populated. Record that the PostgreSQL NOT NULL rebuild, the partial-index DDL, the repair duration, and the irreversibility of `000004`/`000006` are unverified until a real PostgreSQL run.
17. For the owner audit fixes, run `2026_12_04_000007_add_unit_cost_to_wasted_materials.php` after the catalog migrations; it is additive with no backfill, so legacy `wasted_materials.unit_cost` stays null and reports fall back to the current cost. Confirm the dashboard/net-profit payloads carry `revenue`/`cash_collected` and no legacy gross-revenue field, `/reports/expenses` detail shows voided rows while its totals and exports exclude them, and the audit `branch_id` filter and queue branch 422/403 rules behave as documented. Record that PostgreSQL DDL for the new column and last-active-branch lock concurrency remain unverified.
18. For Batch 2 admin ops, set `BACKUP_VERIFY_DUMP=true`, `BACKUP_STALE_MINUTES=30`, and `BACKUP_PG_RESTORE=pg_restore` in `.env`, confirm `pg_restore` is on `PATH` for `www-data`, and run the three `2026_12_15_*` additive migrations. Verify `users.session_version`, `activity_logs.ip_address`/`user_agent` plus the three new indexes, and `backups.sha256`/`verified_at`; confirm `schedule:list` shows `backup:reap-stale` every 15 minutes; check Manager audit access excludes global rows; confirm production responses omit `receipt_settings`/raw `settings` and other roles omit `backup_alert`. Record that PostgreSQL DDL and concurrency remain unverified locally.
