#!/bin/sh
# Container entrypoint: bring the schema up to date, make the attachment
# directory writable, then hand over to the CMD (php-fpm + nginx).
#
# Migrations run here rather than in the CMD because the image is the code while
# the schema lives in the database: a freshly pulled image must update the
# database before php-fpm answers its first request (an unmigrated database
# answers `503 schema_not_ready` to every write and the panel shows a banner).
# `bin/migrate.php` is idempotent — on an up-to-date database it only reads the
# ledger — so running it on every start is safe, and `migrate_run()` takes a
# MySQL advisory lock so several containers starting together cannot apply the
# same version twice.
#
# `var/storage` (storage.driver = local) is bind-mounted from the host by both
# compose files. Docker creates a missing host directory as root, and PHP-FPM
# runs its workers as www-data, so without this the first upload fails on a
# permission error. The `chown` is not recursive on purpose: a large attachment
# tree must not slow down every container start, and the files inside are created
# by www-data anyway.
set -e

app_dir="${BCMDB_APP_DIR:-/var/www/html}"

# --- Schema migrations -------------------------------------------------------
# The database may still be starting: the bundle compose waits for MariaDB's
# healthcheck, but an external server has no such dependency, so a *connection*
# failure is retried. Any other failure — missing DDL privileges, a broken
# migration — is reported once and does not stop the container: the panel still
# renders the "schema not ready" banner and a superadmin can finish from
# Settings → Maintenance (or a DBA applies sql/schema.sql).
skip_migrate=0
case "${BCMDB_AUTO_MIGRATE:-1}" in
    0|false|FALSE|no|NO|off|OFF) skip_migrate=1 ;;
esac

if [ "$skip_migrate" = "1" ]; then
    echo "entrypoint: BCMDB_AUTO_MIGRATE=${BCMDB_AUTO_MIGRATE} — leaving the schema untouched." >&2
else
    attempts="${BCMDB_MIGRATE_ATTEMPTS:-30}"
    delay="${BCMDB_MIGRATE_DELAY:-2}"
    case "$attempts" in ''|*[!0-9]*) attempts=30 ;; esac
    case "$delay" in ''|*[!0-9]*) delay=2 ;; esac

    attempt=1
    while :; do
        if output="$(php "${app_dir}/bin/migrate.php" 2>&1)"; then
            printf '%s\n' "$output"
            break
        fi
        case "$output" in
            *"Cannot connect to the database"*)
                if [ "$attempt" -ge "$attempts" ]; then
                    echo "entrypoint: database still unreachable after ${attempt} attempt(s); starting with the schema unchanged." >&2
                    break
                fi
                echo "entrypoint: database not ready (attempt ${attempt}/${attempts}), retrying in ${delay}s." >&2
                attempt=$((attempt + 1))
                sleep "$delay"
                ;;
            *)
                printf '%s\n' "$output" >&2
                echo "entrypoint: migrations failed; starting anyway (Settings → Maintenance can retry)." >&2
                break
                ;;
        esac
    done
fi

# --- Attachment directory ----------------------------------------------------
storage_dir="${BCMDB_STORAGE_PATH:-/var/www/html/var/storage}"
mkdir -p "$storage_dir"
if [ "$(id -u)" = "0" ]; then
    chown www-data:www-data "$storage_dir" 2>/dev/null || true
fi

exec "$@"
