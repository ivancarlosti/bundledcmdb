# Apply schema migrations automatically at container start

## Context

`bin/migrate.php` has to be run by hand after `docker compose up` (README,
`docker-compose-bundle.yml` header, `docs/development.md`, `docs/frontend.md`),
because the image ships the code but not the schema. Every upgrade therefore has
two failure modes: an operator who forgets the second command gets a panel
banner and `503 schema_not_ready` on every write, and a `docker compose pull &&
up -d` (the natural upgrade gesture, and what a watchtower/renovate setup does)
replaces the image without ever touching the database.

The application already anticipates an unmigrated database (`db_try()`, the
`app_schema_ready()` banner, the Maintenance tab), so the missing part is only
*wiring*: something has to run the idempotent migrator when a container starts.

## Goal

Apply pending migrations automatically when the app container boots, with no
manual step for a normal install or upgrade, while keeping:

* the manual/`sql/schema.sql` path for DBA-managed databases (application user
  without DDL privileges) — an opt-out, not a removal;
* idempotency (restarting a container must not change anything);
* safety when several replicas boot at the same time (no double `ALTER TABLE`
  and no duplicate ledger insert);
* a container that still starts when the database is unreachable or a migration
  fails, so the banner/Settings → Maintenance remain reachable.

## Steps

1. **`bin/docker-entrypoint.sh`** — before `exec "$@"`, run
   `php "${BCMDB_APP_DIR:-/var/www/html}/bin/migrate.php"`. Retry only when the
   output says `Cannot connect to the database` (DB still starting; bounded by
   `BCMDB_MIGRATE_ATTEMPTS` × `BCMDB_MIGRATE_DELAY`, default 30 × 2s); on any
   other failure print the log and start anyway. `BCMDB_AUTO_MIGRATE=0` skips
   the step entirely. `set -e` stays, so a broken entrypoint is loud.
2. **`lib/migrate.php`** — `migrate_lock_name()`, `migrate_lock()` and
   `migrate_unlock()` around MySQL `GET_LOCK()` (name derived from the database
   server + database name, truncated to MySQL's 64-character limit). `migrate_run()`
   takes the lock (new `$lockTimeout = 60` parameter) before touching the ledger
   and releases it in a `finally`; a timeout throws instead of racing. Dry runs
   stay lock-free and read-only. `lib/panel/settings.php` maps that throw to
   `409 migration_in_progress` (the toast shows the message) instead of a 500.
3. **`docker/docker-compose-bundle.yml`** — pass `BCMDB_AUTO_MIGRATE` (default
   1) through to the app; update the header comment (no manual step, DB health
   already gates the start). `docker-compose.yml` uses `env_file`, so the same
   variable in `docker/.env` reaches that stack without a change.
4. **`docker/.env.example`** — document `BCMDB_AUTO_MIGRATE` (opt-out) and the
   `BCMDB_MIGRATE_ATTEMPTS`/`BCMDB_MIGRATE_DELAY` retry bounds.
5. **Docs** — README (deployment + bundle quickstart + feature bullet),
   `docs/development.md` (layout, local stack, CLI, attachments),
   `docs/frontend.md` (local stack), `docs/settings.md` (Migrations section:
   boot-time behaviour, lock, opt-out).
6. **Tests** — `bin/test-panel-api.php`: hold the advisory lock from a second
   PDO connection and assert `migrate_run($pdo, false, 1)` refuses, then that the
   lock is free after release.
7. **Validation** — `sh -n` the entrypoint, `php -l` the touched PHP,
   `php bin/check-schema.php`, then a real bundle-stack boot from a fresh
   `sql/legacy.sql` volume (entrypoint must reach 27 applied versions, second
   boot must report 0 applied, `/api/v1/health` must report
   `schema_ready: true`).

## Risks

* **Concurrent boots.** Mitigated by the advisory lock; a loser fails its boot
  log line and starts, and the winner has already migrated. The lock is released
  by the server when a connection dies, so a killed container cannot wedge the
  schema.
* **Long `ALTER TABLE` at boot.** The start blocks while the migration runs, so
  the container is not serving yet and the orchestrator healthcheck fails until
  it returns. That is the same window as the old manual command, just automatic;
  `BCMDB_AUTO_MIGRATE=0` remains the escape hatch for a maintenance window.
* **No DDL privileges.** The run logs the error and the container starts with
  the banner — the previous behaviour, now visible in `docker logs`. Documented
  that such installs set `BCMDB_AUTO_MIGRATE=0` and use `sql/schema.sql`.
* **Unexpected DDL in production.** The version set is the shipped
  `migrations()`; the boot adds no new SQL, only the trigger. `--dry-run`/the
  Maintenance tab still preview it.
* **Entrypoint used for one-off commands** (`docker compose run app php …`)
  applies migrations first. Harmless: the run is idempotent and the requested
  command still executes.
