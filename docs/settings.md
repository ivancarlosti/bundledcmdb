# Settings, sources and custom fields

Everything on **Settings** (superadmin only) is stored in the database,
so an installation can move away from `.env` without code changes.

`/settings` is superadmin-only **except for Users**. Every `settings.*`
capability and `permissions.manage` is flagged `superadmin_only` in
`lib/permissions.php`, so the role matrix lists them but cannot grant them, a
stored `role_capabilities` row is ignored, and migration `0022_settings_superadmin_only`
deletes the grants an older installation may have written. `users.manage` is the
one delegable settings capability (default: admin + superadmin): it opens the
navigation entry and a one-tab screen, while every other tab and handler stays
refused for an admin. An admin is additionally scoped to its own company and to
the roles below its own rank (see [Users](#users-tenant-scoped)).

## Precedence (DB → ENV → default)

Every field shows a badge telling which tier answered:

* **DB** — a row exists in `app_settings`.
* **ENV** — the environment variable (`APP_DEFAULT_LOCALE`, `APP_TIMEZONE`;
  kept for backwards compatibility).
* **DEFAULT** — built-in default from `lib/settings.php`.

"Hits" on the DB tier have a *Reset to env/default* button that deletes the row.
Placeholder values shipped in `docker/.env.example` (anything starting with
`YOUR`) are treated as "not configured".

Object storage is the one exception to the table above: `s3.*` has **no** ENV
tier, so the values only ever live in the database (the secret encrypted). An
installation that used the old `S3_*` variables must enter them once under
Settings → Storage after upgrading.

Database credentials (`DB_*`), `APP_ENCRYPTION_KEY` and Keycloak stay
environment-only: they are needed *before* the settings table can be read.

## Tabs

### General
* Default language — combo box with the 7 supported locales (`en-US`, `pt-BR`,
  `es-MX`, `fr-FR`, `zh-CN`, `hi-IN`, `ar-SA`). Empty = follow `Accept-Language`.
* Timezone — applied to the panel and CSV exports; the API always returns UTC
  ISO-8601.
* Default theme (`system`, `light`, `dark`) and rows per page.
* Assets group: default source for panel-created assets and whether a serial
  number is mandatory.

> The `ui.spa_enabled` switch is gone: 11.0.0 deleted the legacy PHP panel, so
> `/` always redirects to `/app/`. Migration `0008_retire_spa_flag` removes the
> stored row and the option is no longer rendered.

### Columns
The installation-wide device-grid layout (order, visibility, lock). See
[Columns](#columns) below for the rules; the tab is `settings.manage`
(superadmin-only, like the whole screen).

### Attachment storage
The Storage tab has two cards: **Attachment storage** (`storage.*`) and **S3
connection** (`s3.*`). This card's **Driver** is `s3` (default) or `local`
(`lib/storage.php`). `local` keeps the attachments under `var/storage`, created
`0700` on first upload; nothing else changes, because the driver is selected at
upload time and the database row keeps the same object key.

The directory is **not** a setting. Both compose files bind-mount it
(`${BCMDB_UPLOADS_DIR:-../uploads}` → `/var/www/html/var/storage`, so the default
is `<checkout>/uploads`), and an editable path could point PHP-FPM outside the
mount, where the files would die with the container. `BCMDB_STORAGE_PATH`
overrides it for the test suite and non-Docker installs. Migration
`0013_retire_storage_local_path` drops the old row from `app_settings`; an
install that had set one must move its files to `var/storage`.

Boolean settings render first in each card with their explicit **Enable …**
label. Downloads go through
`GET /panel-api/v1/devices/{id}/files/{fileId}/download`, which streams the file
for `local` and redirects to a presigned GET for `s3`, so the bucket never has to
be public and the local directory never lives inside the document root. Use
`local` for a laptop, a lab install or a zip deployment without object storage;
`s3` for anything with more than one app container.

### Upload size
`PANEL_MAX_UPLOAD_BYTES` (`lib/panel/device_writes.php`) is the ceiling for both
drivers and is published to the SPA as `meta.limits.maxUploadBytes`: **100 MiB**.
The image raises nginx (`client_max_body_size 101m`) and PHP
(`upload_max_filesize = 100M`, `post_max_size = 101M`) above it, because PHP
silently turns an oversized body into an empty `$_FILES` — which the API now
reports as `422 file=too_large` instead of `file=required`.

### S3 connection
Region, bucket, endpoint, access key, secret key, path-style URLs, presigned URL
lifetime and key prefix. The secret is encrypted with AES-256-GCM using
`APP_ENCRYPTION_KEY` and is never echoed back (masked, "clear" checkbox).
**Test connection** performs a `HeadBucket` with the values in the form (or the
saved ones) before you commit them.

**Object key prefix** is a template, not a folder name. It ships as
`{{company}}-{{asset}}-` and expands per asset at upload time
(`storage_prefix_resolve()` in `lib/storage.php`):

| Placeholder | Value |
| --- | --- |
| `{{company}}` | company of the asset |
| `{{asset}}` | asset tag |
| `{{id}}` | asset id |
| `{{sn}}` | serial number |
| `{{hostname}}` | hostname |
| `{{source}}` | source slug |

Values are sanitised to `[A-Za-z0-9._-]`, so a company called `ACME / BR` cannot
invent a folder. A token with no value expands to nothing and the doubled
separator it leaves collapses (`{{company}}-{{asset}}-` on a tagless asset is
`ACME-`). An unknown token is refused on save (`422 invalid_placeholder`) rather
than being written into every key. The panel lists the tokens as chips under the
field and inserts them at the caret; the catalogue comes from
`settings_definitions()` (`s3.prefix.placeholders`), so the two cannot drift.

The join depends on the last character: a prefix ending in `-` or `_` runs into
the key (`ACME-NB-1-assets/42/x.pdf`), anything else is a folder
(`uploads/assets/42/x.pdf`). Expanding an empty template yields no prefix at all
(`assets/42/x.pdf`). Uploads are the only place the prefix is applied — the row
in `device_files.file_path` holds the final key, and downloads/deletes build the
client with `prefix => ''` — so **changing the prefix only affects new uploads**
and never strands a stored file. That also makes the default a behaviour change
for an instance that never saved a prefix: new keys start with the company and
asset tag instead of `uploads/`.

Any setting whose badge says **DB** has a **Reset to default** button
(`PATCH /settings` with `{"reset": [...]}`): it deletes the `app_settings` row so
the environment or built-in default answers again, and the form is re-seeded from
the response — the rest of the form is sent along, so edits in other cards are
not discarded. Secrets are the exception: they are wiped with `{"clear": [...]}`
and a reset on one answers `422 not_a_secret`.

Generate a key once per environment:

```bash
openssl rand -base64 32
# docker/.env (copy docker/.env.example) or your orchestrator secret:
APP_ENCRYPTION_KEY=...
```

Without the key the panel still works but secrets are stored with a `plain:`
prefix — the Storage tab and Maintenance tab show a warning.

### API
`api.enabled`, global IP allowlist (IPv4/IPv6/CIDR, one per line), whether to
trust `X-Forwarded-For`, the maximum page size and **panel writes per minute per
user** (`api.panel_rate_limit`, default 120). The last one is the fixed-window
counter in `lib/rate_limit.php`: every panel mutation (`POST`/`PATCH`/`PUT`/
`DELETE`) costs one hit and the 121st inside the same minute answers
`429 rate_limited` with `Retry-After`. Reads are never counted — the grid fetches
`/devices` and `/session` on every navigation. Below the settings are the API
keys:

* create/edit: label, company scope, default source, allowed sources, IP
  allowlist, read/write/delete scopes plus **Users** (`can_users`, off by
  default) which is what allows the key to manage the `users` roster over
  `POST/PATCH/DELETE /api/v1/users`. It is a separate scope on purpose: a device
  sync key must not be able to create accounts, and a bound key can never grant
  `superadmin`;
* rotate (new token, old one invalid immediately), enable/disable, delete;
* the new token is displayed exactly once, with a copy hint.

See [api.md](api.md) for the endpoints.

### Sources
Provenance values for `assets.source`. `api` and `manual` are seeded and
protected (`is_system`); custom ones can be added for other integrations and
deleted while unused. The default source gets `is_default=1` and a colour used by
the badges in the grid.

ESET is no longer seeded. Migration `0015` deletes an unreferenced `eset` row and
otherwise demotes it to a normal source; move its assets and API-key references
with **Move references** and then delete it. The move rewrites `assets.source`,
`api_keys.source_slug`, `api_keys.allowed_sources` and `assets.default_source`
or `asset_sources.is_default` in one transaction, and is audited as a source
update.

### Columns
`/settings?tab=columns` is the installation-wide device-grid layout
(`app_settings["grid.columns"]`, `lib/grid_layout.php`) and needs
`settings.manage` (superadmin-only). It offers every column `/meta` can publish —
including the ones the code ships hidden (`CPUs`, `Agent GPU`, `Agent RAM in GB`,
`Physical Disks`) and the grid-visible custom fields:

* **Order** — the list is the order the grid renders. A column the layout does
  not mention keeps its code position at the end, so a column shipped by a later
  release still appears.
* **Visibility** — unticked columns stay in the list (and keep their slot) but
  have `in_grid: false`, so the grid and the column picker skip them. The
  CSV/XLSX download does **not** skip them: the export writes every column
  `/meta` publishes plus every active custom field, with two exceptions that are
  never exported for any role — `CypherKey` (the sync credential) and `Notes`
  (free-form text that tends to hold the same kind of secret) — see
  `docs/frontend.md`. The last visible column cannot be unticked: an empty grid
  looks like a bug, not a preference.
* **Lock** — with the lock on, the grid ignores the per-user layout
  (`user_preferences.grid_state`) for order *and* visibility and disables the
  column picker; `/meta` publishes `gridLayout.locked` so the SPA knows.
* **Restore defaults** deletes the setting, so the layout falls back to the
  `grid` flags in `asset_column_defs()` and every custom field's
  `show_in_grid`.

`GET/PUT/DELETE /panel-api/v1/settings/columns` backs the tab; a save is audited
as a `grid_layout` update with the previous and the new list.

Custom fields keep one switch: this tab now owns their grid presence (the
`show_in_grid` checkbox in the Fields tab only decides the default), which is why
`/meta.fields[].in_grid` follows the layout.

### Permissions
`/settings?tab=permissions` is the persisted role × capability and role × field
matrix (`role_capabilities`, `role_field_permissions`). It requires
`permissions.manage`, which is `superadmin_only` along with the rest of the
screen.

* Capabilities gate every panel endpoint through `session_require_capability()`;
  the historical role lists are only the defaults.
* Field permissions control create/update. Read visibility keeps the existing
  company/role scope, so the matrix cannot hide data that the API still returns.
* Superadmin is immutable and always allowed, both in the matrix and in
  `session_require_capability()`; a row equal to the code default is deleted
  instead of stored, so a new capability inherits its intended default.
* `settings.*` and `permissions.manage` are shown but locked: the checkbox is
  disabled for every role and a `PUT` that tries to grant one is dropped (it
  never reaches `role_capabilities`), so `/settings` cannot be delegated.
* Custom fields still keep `asset_field_defs.editable_roles` authoritative; the
  matrix and the Fields tab both update that column.

### Custom fields
Dynamic per-asset fields (EAV):

* key (immutable), label, optional per-locale labels;
* 12 data types; options for `select`/`multiselect`;
* default value, min/max/maxlength/pattern rules, required, unique, searchable,
  show-in-grid, editable roles, sort order, active flag.

Values live in `asset_custom_values` (one row per asset+field, JSON encoded) with
an index on `(field_id, value(64))`. That keeps ESET full-row rewrites from
destroying panel data and keeps filtering/sorting cheap.

Deactivating a field keeps its values; deleting it removes them.

### Audit log retention
The Logs tab holds one setting: **`logs.retention_days`** (default 180, 7–3650).
It is the policy behind the audit trail (`asset_events`, `lib/logs.php`):

* the purge deletes rows older than the window in 5 000-row chunks, so a large
  table never locks;
* the panel has no scheduler, so `GET /session` triggers a check. A `log_purge`
  row records each run, and one run per 12 hours is enforced from it — a busy
  instance trims twice a day without any cron;
* `php bin/purge-logs.php` runs the same purge on demand
  (`--dry-run` counts, `--before=YYYY-MM-DD` overrides the window, `--status`
  shows retention, row count and the last purge);
* the Logs screen (`/app/logs`) lists the events and — when the role has
  `logs.purge` (superadmin by default) — offers a purge by date. Deleting history
  is instance-wide, so a company admin can read the log but not destroy it
  unless the matrix grants `logs.purge`.

Dates are inclusive in the configured timezone: "purge before 2026-06-01"
removes everything older than 2026-06-01 00:00 local time. Values written by a
settings write are recorded with secrets masked (`••••••`), never in clear.

### Collect data (superadmin)
The experimental collector (`lib/collect.php`). Three settings, all under
`collect.*`:

* **Enable the data collector** (`collect.enabled`, default `0`) — the feature is
  off until an installation opts in. Turning it off hides `/app/collect` and makes
  every in-flight download answer `403 collect_disabled`.
* **Collector link lifetime** (`collect.token_ttl_minutes`, default `120`, 5–10080)
  — how long a downloaded file keeps working. A longer window is a longer-lived
  credential on somebody's desktop.
* **Collector writes per minute** (`collect.rate_limit`, default `10`) — the
  per-token throttle; the per-address bucket is six times this value so an office
  behind one NAT address still works.

The capability that opens the user-facing screen (`/app/collect`) is
`devices.collect` (default: every role, revocable in Settings → Permissions).
These three settings stay `settings.manage`, so only a superadmin can turn the
feature on or lengthen the window. See [collect.md](collect.md) for the
user-facing flow and the security model.

### Maintenance
Schema status (applied/pending migrations), secret-encryption state, a *Run
migrations* button (with dry-run), and diagnostics (version, PHP, DB, timezone,
counts).

### Companies (superadmin)
The company (tenant) registry: create a name here before adding its first user or
device, and delete it once nothing references it. Tenancy itself is still the
`company` string on `users`, `assets`, `api_keys` and `asset_events` — there are
no foreign keys, so the registry records which names exist rather than owning
rows. `asset_companies()` (the derived list behind the device form) is unchanged.

The table shows the usage counts (users, devices, API keys) and a delete is
disabled while any of them is non-zero; the server answers `409 in_use` with the
same counts. New names reject `/`, `\`, `{`, `}` and control characters because
`s3.prefix` expands `{{company}}` into an object key; the name is otherwise
trimmed, limited to 191 characters and matched case-insensitively (a duplicate is
`422 errors.name = "duplicate"`). Creation audits an `asset_events` row with
`entity = company`.

The registry is available only to a superadmin: `settings.companies` is
`superadmin_only`. An admin's user form is pinned to their own company and reads
that name from the session instead of the registry.

### Inventory categories (superadmin)
The controlled vocabulary behind the (required) `category` field of the Assets and
Systems tabs, one list per kind (see [inventory.md](inventory.md#categories) for
the model and the rules). `inventory_categories` stores the *name* and the tab
groups the rows per kind, so the same word cannot mean two things in one tab.
Migrations `2026_11_26_0026` and `2026_11_27_0027` ship the defaults (8 asset
names, 11 system names, `Other` last on both); the list is editable, so this screen
is the source of truth after the first rename. `2026_12_02_0028` adds the
`label_key` column: the shipped rows carry the catalogue key the screens
translate, while a typed name (or a renamed row) has none and shows its own text
in every language (see
[inventory.md](inventory.md#labels-label_key-vs-the-stored-name)).

| Operation | Request | Answer |
|---|---|---|
| create | `POST /settings/categories` `{ "kind": "asset", "name": "Printer" }` | `201` + the refreshed list, `meta.id` |
| rename | `PATCH /settings/categories/{id}` `{ "name": "Printers" }` | the items follow in the same transaction, `meta.items`; the row loses its `label_key` |
| delete | `DELETE /settings/categories/{id}?reassign_to=Other` | `meta.deleted` + `meta.reassigned` |
| re-add defaults | `POST /settings/categories/defaults` (no body) | `meta.added` / `meta.relabelled` / `meta.reordered` |

Validation is keyed like a device write: `422 errors.kind = "invalid_option"`
(only `asset`/`system`), `errors.name = "required" | "too_long" | "duplicate"`
(the duplicate check is case-insensitive, and a rename ignores its own row).
`kind` is immutable — a rename never moves a row to the other tab.

Deleting is the interesting part, because the items point at the name:

* it is refused while items still reference it and no target was named
  (`409 in_use`, with `usage` and the sibling names);
* a target that is not another category of the same kind is `422
  invalid_target` — a cross-kind move would leave the items unfilterable;
* the last category of a kind is refused outright (`409 last_category`), since
  with an empty list the required field could never be filled again;
* the target travels as `?reassign_to=` on a plain `DELETE` (a body is also
  accepted), because proxies are free to drop a DELETE body.

Both the create and the delete audit an `asset_events` row with
`entity = category` and the previous name, so the Logs screen can show where the
items went. `settings.categories` is `superadmin_only`; without migration
`0026_inventory_categories` the table is missing, the list is empty and any
category is accepted (an unmigrated installation keeps working).

**Re-add default categories** is the one maintenance action: the button in the
tab asks for a confirm and calls `POST /settings/categories/defaults`, which
re-inserts the shipped names that are missing, re-labels the untouched rows that
lost their `label_key` and restores the canonical `sort_order`. It never deletes,
renames or moves a row and never rewrites an item, so the call is safe to repeat —
a second run answers `meta.added = 0`, `meta.relabelled = 0`,
`meta.reordered = 0`. An unmigrated database answers `409 unmigrated` instead of
half-applying the seed.

### Users (tenant-scoped)
`users.manage` opens the roster for admins and superadmins. The e-mail is the
identity of the row, so it is the path parameter of the write. The search box and
company filter work on the roster the endpoint already returned (no extra request
while typing) and a summary reports how many rows are shown.

* A **superadmin** sees every company, may assign any role, may move a row to
  another registered company and may create a company-less superadmin. An empty
  company is what makes an account a superadmin: demoting such a row to another
  role is `422 errors.company = "company_required"`.
* An **admin** only ever receives the rows of its own company (the SQL predicate
  is `company = ?`), may assign `user`/`manager` only, cannot change the company
  and cannot touch a row at or above its own rank. A cross-company e-mail answers
  `404`, not `403`, so the endpoint does not disclose that the row exists. An
  admin whose session has no company is refused (`403`): without a company it
  would be a superadmin.
* **Self edits are refused**: role (`409 self_role_change`) and delete
  (`409 self_delete`). The last superadmin guard (`409 last_superadmin`) is shared
  with the REST API, and a create with an existing e-mail is `409 duplicate`.

Creating a row only authorises an existing Keycloak account; no account is
created. The same roster is available to integrations through `/api/v1/users`,
behind the dedicated `can_users` key scope (see
[api.md](api.md#users-the-roster)). Every panel request re-reads the caller's row
(`session_roster_sync()`), so a delete or a role change made through the API
applies on the next request instead of at the next login. `lib/users.php` owns
both paths; `lib/companies.php` owns the registry.

## REST API (`/panel-api/v1/settings*`)

The SPA renders the same tabs against these endpoints; the handlers are thin
wrappers over `lib/settings.php` (and `lib/inventory.php` for the category
registry), so `/app/settings` and `bin/test-panel-api.php` cannot disagree about
validation, defaults or protection rules.

Every endpoint below is **superadmin-only** except the four `/settings/users*`
routes: the capability column names the area, `settings.*` and
`permissions.manage` are flagged `superadmin_only`, and `users.manage` is
delegable but scoped by company and role rank inside the handler (the SPA only
hides the tabs it cannot open — see [frontend.md](frontend.md) for the gating).

| Method + path | Capability | Notes |
|---|---|---|
| `GET /settings` | `settings.manage` | Settings grouped for the tabs + sources, locales, timezones and themes |
| `PATCH /settings` | `settings.manage` | `{ "values": {...}, "clear": [...], "reset": [...] }`; answers the refreshed payload + `meta.saved` |
| `GET /settings/sources` | `settings.sources` | Includes `usage` (assets per source) |
| `POST /settings/sources` | `settings.sources` | `{ slug, label, color, is_default }` |
| `POST /settings/sources/move` | `settings.sources` | `{ "from": "eset", "to": "manual" }`; moves assets + API-key refs/default |
| `PATCH /settings/sources/{slug}` | `settings.sources` | `slug` is immutable |
| `DELETE /settings/sources/{slug}` | `settings.sources` | `409 system_source` / `409 in_use` |
| `GET /settings/fields` | `settings.fields` | Definitions + `usage` + the type/role lists |
| `POST /settings/fields` | `settings.fields` | `{ key, label, type, options, default, validation, required, unique, searchable, in_grid, editable_roles, sort_order, active }` |
| `PATCH /settings/fields/{id}` | `settings.fields` | Same body; omitted keys keep their stored value |
| `DELETE /settings/fields/{id}` | `settings.fields` | Also drops the stored EAV values |
| `POST /settings/fields/reorder` | `settings.fields` | `{ "ids": [3, 1, 2] }` — literal path, registered before `{id}` |
| `GET /settings/permissions` | `permissions.manage` | Capability/field catalogue + `matrix` |
| `PUT /settings/permissions` | `permissions.manage` | `{ "capabilities": {role: {key: bool}}, "fields": {field: [roles]} }`; omitted sections untouched |
| `GET /settings/api-keys` | `settings.api_keys` | Keys (prefix only, never the hash) + sources |
| `POST /settings/api-keys` | `settings.api_keys` | The token is in `meta.token` **once** |
| `PATCH /settings/api-keys/{id}` | `settings.api_keys` | Scopes/label only, the token is untouched |
| `POST /settings/api-keys/{id}/rotate` | `settings.api_keys` | New token in `meta.token`; the old one dies immediately |
| `DELETE /settings/api-keys/{id}` | `settings.api_keys` | |
| `GET /settings/users` | `users.manage` | Scoped roster: `email`, `company`, `role`, `is_self`, `manageable` + `roles`/`companies`/`scope`/`can_create` |
| `POST /settings/users` | `users.manage` | `{ email, company, role }`; an admin is pinned to its own company and may assign user/manager |
| `PATCH /settings/users/{email}` | `users.manage` | `{ "role": "manager", "company": "Acme" }`; only a superadmin may send `company` |
| `DELETE /settings/users/{email}` | `users.manage` | `409 self_delete` / `409 last_superadmin`; cross-company is `404` |
| `GET /settings/companies` | `settings.companies` | Registry rows + `users`/`assets`/`api_keys` usage |
| `POST /settings/companies` | `settings.companies` | `{ "name": "Acme" }`; `422 duplicate` / `invalid_name` |
| `DELETE /settings/companies/{name}` | `settings.companies` | `409 in_use` while users, devices or keys reference it |
| `GET /settings/categories` | `settings.categories` | `categories` (`id`, `kind`, `name`, `label_key`, `usage`) grouped per kind + `kinds` |
| `POST /settings/categories` | `settings.categories` | `{ "kind": "asset", "name": "Printer" }`; `422` on `kind`/`name` |
| `POST /settings/categories/defaults` | `settings.categories` | additive re-seed of the shipped names + keys; `meta.added`/`relabelled`/`reordered`, `409 unmigrated` |
| `PATCH /settings/categories/{id}` | `settings.categories` | `{ "name": "Printers" }`; the items follow, `meta.items` says how many |
| `DELETE /settings/categories/{id}` | `settings.categories` | `?reassign_to=Other` (or a body); `409 in_use` / `409 last_category`, `422 invalid_target` |
| `GET /settings/maintenance` | `settings.maintenance` | Migrations + diagnostics (no credentials) |
| `POST /settings/maintenance/migrate` | `settings.maintenance` | `{ "dry_run": true }` is the default; `meta.log` carries the steps |
| `GET /settings/columns` | `settings.manage` | Column catalogue (`id`, `label`, `label_key`, `group`, `enabled`, `default`) + the stored layout |
| `PUT /settings/columns` | `settings.manage` | `{ "order": [...], "enabled": [...], "locked": bool }`; omitted keys keep their value, unknown ids are `422 unknown_column` |
| `DELETE /settings/columns` | `settings.manage` | Drops the override (back to the `grid` code defaults) |

Two rules are worth calling out because they protect working installations:

* **Secrets are write-only.** `GET` returns `value: ""` and `configured: true`, so
  the SPA never holds a stored secret. `PATCH` treats an empty string on a
  `secret` key as "unchanged"; wiping one is explicit (`{"clear": ["s3.secret_key"]}`).
* **`reset` is how a DB hit goes back to DEFAULT/ENV.** It deletes the row, audits
  old → new, and lists the key in `meta.saved`; `values` are applied first, so a
  reset always wins for its own key. Secrets are refused (`not_a_secret`) because
  `clear` is the operation that keeps the old value out of the audit trail.
* **Every entry carries `default` and `placeholders`.** The first is the built-in
  value the reset restores (never for a secret), the second is the `{{token}}`
  catalogue — only `s3.prefix` has one today.
* **Validation is per key.** A rejected write answers
  `422 { "error": { "code": "validation_failed", "errors": { "<key or field>": "<code>" } } }`,
  the same envelope the device writes use, and the SPA renders each code next to
  its input (`set_err_*` catalogue keys).

`bin/test-panel-api.php` covers the whole surface, including the route ordering
(`/settings/fields/reorder` versus `/settings/fields/{id}`) that keeps a literal
segment from being read as an id.

## Migrations

`bin/migrate.php` is idempotent and also callable from the panel:

```bash
php bin/migrate.php --status
php bin/migrate.php --dry-run
php bin/migrate.php
```

The container runs it on its own: `bin/docker-entrypoint.sh` applies the pending
migrations before php-fpm starts, so pulling a new image and restarting is
enough to upgrade the schema. Two guards make that safe:

* **Idempotency** — applied versions are recorded in `schema_migrations` and
  every step is guarded by `information_schema` checks (MySQL 8 has no
  `ADD COLUMN IF NOT EXISTS`), so a restart on an up-to-date database only reads
  the ledger.
* **Advisory lock** — `migrate_run()` takes a MySQL `GET_LOCK()` (named per
  database) and releases it when done, so several containers that boot at the
  same time cannot apply the same `ALTER TABLE` or backfill twice. A run that
  cannot get the lock within 60s changes nothing and fails; the entrypoint logs
  it and starts the container anyway.

Boot-time behaviour is controlled by environment variables:
`BCMDB_AUTO_MIGRATE=0` disables it (manual migrations, a maintenance window, or
a DBA-managed database — see below), `BCMDB_MIGRATE_ATTEMPTS` (default 30) and
`BCMDB_MIGRATE_DELAY` (default 2s) bound how long the entrypoint waits for a
database that is still starting. A migration that fails for any other reason
(missing DDL privileges, a broken step) is logged and the container still starts,
because the panel renders the "schema not ready" banner and Settings →
Maintenance can retry it.

The Maintenance **Apply** button uses the same lock, so clicking it while a
container is booting cannot interleave two runs: it waits up to a minute for the
boot to finish and then answers `409 migration_in_progress` with the reason,
which the toast shows verbatim.

For databases where the application user cannot run DDL, a DBA can apply
`sql/schema.sql` once (it also records the migration versions) and set
`BCMDB_AUTO_MIGRATE=0`. Because that file records itself as applied, a table it
forgets never reaches those installations — `php bin/check-schema.php` fails
when it and `lib/migrate.php` disagree about a table or a version.

## Language support

Catalogues: `public/lang/<code>.php`. Resolution order is explicit choice →
Settings default → `Accept-Language` → `en-US`. Missing keys fall back to
`en-US`, then to the key itself. `ar-SA` switches the document to `dir="rtl"`.

`bin/check-i18n.php` validates the files, reports coverage per locale and fails on
unknown keys, on keys referenced from PHP/TSX that en-US lacks, and on en-US keys
that nothing references any more:

```bash
php bin/check-i18n.php
```

Current coverage: en-US, pt-BR and es-MX 100 %, fr-FR/zh-CN/hi-IN/ar-SA 70 % (the
whole React panel — every `ui_*`, `col_*`, `status_*`, `theme_*` and `role_*`
string — plus the inventory screens, the audit log, the permission matrix and the
category vocabulary). The remaining `set_*` keys are the settings screens, which
fall back to en-US in those four locales; `ui/src/i18n/coverage.test.ts` keeps
both groups complete so a new `col_*` or `logs_*` key cannot ship untranslated.
