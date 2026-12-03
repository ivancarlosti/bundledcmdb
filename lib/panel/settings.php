<?php
declare(strict_types=1);

/**
 * lib/panel/settings.php — administration endpoints for `/panel-api/v1/settings*`.
 *
 *   GET    /settings                       definitions + current values   (superadmin)
 *   PATCH  /settings                       validate and store a subset   (superadmin)
 *   GET    /settings/sources               provenance sources            (superadmin)
 *   POST   /settings/sources                                             (superadmin)
 *   POST   /settings/sources/move          drain a source                 (superadmin)
 *   PATCH  /settings/sources/{slug}                                      (superadmin)
 *   DELETE /settings/sources/{slug}        refused while in use          (superadmin)
 *   GET    /settings/permissions           role × capability/field map   (superadmin)
 *   PUT    /settings/permissions           persist the matrix            (superadmin)
 *   GET    /settings/fields                custom-field definitions      (superadmin)
 *   POST   /settings/fields                                              (superadmin)
 *   POST   /settings/fields/reorder        drag-and-drop order           (superadmin)
 *   PATCH  /settings/fields/{id}                                         (superadmin)
 *   DELETE /settings/fields/{id}           drops stored values too       (superadmin)
 *   GET    /settings/api-keys              keys without their hash       (superadmin)
 *   POST   /settings/api-keys              token returned once           (superadmin)
 *   POST   /settings/api-keys/{id}/rotate  token returned once           (superadmin)
 *   PATCH  /settings/api-keys/{id}                                       (superadmin)
 *   DELETE /settings/api-keys/{id}                                       (superadmin)
 *   GET    /settings/users                 role roster, scoped per company (users.manage)
 *   POST   /settings/users                 add a roster row              (users.manage)
 *   PATCH  /settings/users/{email}         change role / company         (users.manage)
 *   DELETE /settings/users/{email}         revoke the authorisation row  (users.manage)
 *   GET    /settings/companies             tenant registry + usage       (superadmin)
 *   POST   /settings/companies             register a company            (superadmin)
 *   DELETE /settings/companies/{name}      refused while in use          (superadmin)
 *   GET    /settings/categories            category vocabulary + usage   (superadmin)
 *   POST   /settings/categories            add a category                (superadmin)
 *   PATCH  /settings/categories/{id}       rename, cascades to items     (superadmin)
 *   DELETE /settings/categories/{id}       reassign items, then delete   (superadmin)
 *   GET    /settings/maintenance           schema state + diagnostics    (superadmin)
 *   POST   /settings/maintenance/migrate   run (or dry-run) migrations   (superadmin)
 *
 * The settings screen is superadmin-only except for the Users tab: every
 * `settings.*` capability and `permissions.manage` is flagged `superadmin_only`
 * in `lib/permissions.php`, while `users.manage` (admin + superadmin) opens just
 * the roster. An admin only ever sees the rows of their own company, cannot
 * assign a role at or above their own and cannot move a row to another tenant;
 * a non-superadmin without a company is refused outright, because a user with
 * no company is a superadmin.
 *
 * The handlers are thin on purpose: every rule (validation, protection of system
 * sources, token hashing, migration ledger) already lives in the model helpers
 * (`lib/settings.php`, `lib/sources.php`, `lib/api_auth.php`, `lib/migrate.php`),
 * so the REST API in `public/api.php` and this panel cannot drift. What this file
 * adds is the JSON shape, the role gate and the `ApiError` mapping
 * (`validation_failed` + `errors` per field, like the device writes).
 */

/**
 * Capability allowed to open a settings area.
 *
 * The named capability keeps each handler self-describing (and is the key the
 * docs list), but all of them are `superadmin_only`, so
 * `session_require_capability()` only ever lets the recovery role through.
 */
function panel_settings_user(string $capability = 'settings.manage'): array
{
    return session_require_capability($capability);
}

/** Guard for a mutating handler: capability first, then the CSRF header. */
function panel_settings_writer(string $capability = 'settings.manage'): array
{
    $user = panel_settings_user($capability);
    session_csrf_require();
    return $user;
}

/** Positive integer path parameter. */
function panel_settings_id(array $params, string $name = 'id'): int
{
    $id = (int) ($params[$name] ?? 0);
    if ($id <= 0) {
        throw new ApiError('invalid_id', 'Expected a positive numeric ' . $name . '.', 400);
    }
    return $id;
}

/** Decoded JSON body as an array (empty body => []). */
function panel_settings_body(): array
{
    return request_json_body();
}

/**
 * Options for a `select` setting: `['dark' => 'Dark']` => `[{value, label}]`.
 *
 * @param array<string, string> $options
 * @return list<array{value: string, label: string}>
 */
function panel_settings_options(array $options): array
{
    $out = [];
    foreach ($options as $value => $label) {
        $out[] = ['value' => (string) $value, 'label' => (string) $label];
    }
    return $out;
}

/**
 * One setting as the SPA renders it.
 *
 * Secrets never leave the server: `value` stays empty and `configured` says
 * whether something is stored (DB or env), which is what the form needs to show
 * "configured — leave blank to keep it".
 */
function panel_settings_entry(string $key, array $entry): array
{
    $def = $entry['def'];
    $isSecret = !empty($def['secret']);

    return [
        'key'          => $key,
        'group'        => (string) ($def['group'] ?? 'general'),
        'label'        => (string) ($def['label'] ?? $key),
        'label_key'    => 'setting_' . str_replace('.', '_', $key),
        'type'         => (string) ($def['type'] ?? 'text'),
        'options'      => panel_settings_options((array) ($def['options'] ?? [])),
        'min'          => $def['min'] ?? null,
        'max'          => $def['max'] ?? null,
        'source'       => (string) $entry['source'],
        'secret'       => $isSecret,
        'configured'   => $isSecret ? settings_secret_configured($key) : null,
        'value'        => $isSecret ? '' : (string) ($entry['value'] ?? ''),
        // The SPA's "Reset to default" button deletes the DB row and re-seeds the
        // form from this, so the default has to travel with the entry (never for
        // a secret: its value is write-only).
        'default'      => $isSecret ? null : (string) ($def['default'] ?? ''),
        'placeholders' => (array) ($def['placeholders'] ?? []),
    ];
}

/** Full `GET /settings` payload (also returned after a write). */
function panel_settings_payload(): array
{
    $groups = [];
    $labels = [
        'general' => 'set_group_general',
        'assets'  => 'set_group_assets',
        'api'     => 'set_group_api',
        'storage' => 'set_group_storage',
        's3'      => 'set_group_s3',
        'logs'    => 'set_group_logs',
        'collect' => 'set_group_collect',
    ];

    foreach (settings_all(true) as $key => $entry) {
        if (!empty($entry['def']['hidden'])) {
            // Settings with their own screen (grid layout) stay out of this form.
            continue;
        }
        $group = (string) ($entry['def']['group'] ?? 'general');
        if (!isset($groups[$group])) {
            $groups[$group] = [
                'id'        => $group,
                'label_key' => $labels[$group] ?? 'set_group_general',
                'settings'  => [],
            ];
        }
        $groups[$group]['settings'][] = panel_settings_entry((string) $key, $entry);
    }

    return [
        'groups'    => array_values($groups),
        'sources'   => panel_settings_source_rows(db()),
        'locales'   => panel_locales_payload(),
        'timezones' => DateTimeZone::listIdentifiers(),
        'themes'    => user_preferences_themes(),
    ];
}

/** GET /settings */
function panel_settings_show(array $params = []): array
{
    panel_settings_user();
    return ['data' => panel_settings_payload()];
}

/**
 * Validate and store one setting.
 *
 * @return string|null error code, null when stored
 */
function panel_settings_store(string $key, mixed $raw, string $actor): ?string
{
    $defs = settings_definitions();
    $def = $defs[$key] ?? null;
    if ($def === null) {
        return 'unknown_setting';
    }
    $type = (string) ($def['type'] ?? 'text');

    if ($type === 'bool') {
        settings_set($key, filter_var((string) $raw, FILTER_VALIDATE_BOOLEAN) ? '1' : '0', $actor);
        return null;
    }
    if ($type === 'locale') {
        $locale = trim((string) $raw);
        if ($locale !== '' && !in_array($locale, locales_supported(), true)) {
            return 'invalid_locale';
        }
        settings_set($key, $locale, $actor);
        return null;
    }
    if ($type === 'source') {
        $slug = trim((string) $raw);
        if ($slug !== '' && !source_exists(db(), $slug)) {
            return 'unknown_source';
        }
        settings_set($key, $slug, $actor);
        return null;
    }
    if ($key === 'api.ip_allowlist' && !ip_allowlist_validate((string) $raw)['ok']) {
        return 'invalid_ip';
    }
    if ($key === 's3.prefix' && storage_prefix_unknown_token((string) $raw) !== null) {
        // A typo would otherwise land in every object key verbatim.
        return 'invalid_placeholder';
    }

    $normalized = settings_normalize($key, $raw);
    if (!$normalized['ok']) {
        return (string) $normalized['error'];
    }
    settings_set($key, $normalized['value'], $actor);

    return null;
}

/**
 * Value written to the audit trail instead of a stored secret.
 *
 * The Logs screen must be able to say "the S3 secret was changed" without ever
 * exposing it (and without leaking it into a table that is purged less often
 * than the secret is rotated).
 */
const PANEL_AUDIT_SECRET = '••••••';

/**
 * Append one settings/user-management event.
 *
 * Every settings screen writes global rows, so `company` stays null unless the
 * row it describes belongs to a tenant (an API key can). A company-bound admin
 * sees the null-company rows, which is exactly right: global configuration is
 * part of what happens to their instance.
 *
 * @param array<string, array{0: ?string, 1: ?string}> $changes
 */
function panel_settings_audit(
    PDO $pdo,
    array $user,
    string $action,
    string $entity,
    string $entityId,
    string $label,
    array $changes = [],
    ?string $note = null,
    ?string $company = null
): void {
    asset_event_record(
        $pdo,
        null,
        $action,
        (string) ($user['email'] ?? 'system'),
        $changes,
        $note,
        [
            'entity'       => $entity,
            'entity_id'    => $entityId,
            'entity_label' => $label,
            'company'      => $company,
        ]
    );
}

/**
 * PATCH /settings
 *
 * Body: `{ "values": { "<key>": <value> }, "clear": ["<secret key>"], "reset": ["<key>"] }`.
 * A secret is only written when a non-empty value is sent, so an untouched form
 * field can never wipe a stored secret. `reset` drops the DB row, which is what
 * the "Reset to default" button sends: the value falls back to the environment
 * or the built-in default and the badge switches back. `values` are applied
 * first, `reset` last, so a reset always wins for its own key.
 */
function panel_settings_update(array $params = []): array
{
    $user = panel_settings_writer();
    $body = panel_settings_body();

    $values = $body['values'] ?? null;
    if (!is_array($values)) {
        throw new ApiError('validation_failed', 'Expected a `values` object.', 422, ['values' => 'required']);
    }
    $clear = array_values(array_filter((array) ($body['clear'] ?? []), 'is_string'));
    $reset = array_values(array_filter((array) ($body['reset'] ?? []), 'is_string'));

    $errors = [];
    $saved = [];
    $audit = [];

    foreach ($clear as $key) {
        $def = settings_definitions()[$key] ?? null;
        if ($def === null || empty($def['secret'])) {
            $errors[$key] = 'not_a_secret';
            continue;
        }
        $audit[] = ['key' => $key, 'old' => PANEL_AUDIT_SECRET, 'new' => null];
        settings_set($key, '', $user['email']);
        $saved[] = $key;
    }

    foreach ($values as $key => $raw) {
        $key = (string) $key;
        $def = settings_definitions()[$key] ?? null;
        if ($def === null) {
            $errors[$key] = 'unknown_setting';
            continue;
        }
        if (!empty($def['secret'])) {
            $secret = trim((string) $raw);
            if ($secret === '') {
                // Unchanged: the form never receives the stored value.
                continue;
            }
            $audit[] = ['key' => $key, 'old' => PANEL_AUDIT_SECRET, 'new' => PANEL_AUDIT_SECRET];
            settings_set($key, $secret, $user['email']);
            $saved[] = $key;
            continue;
        }
        $before = settings_get($key);
        $error = panel_settings_store($key, $raw, $user['email']);
        if ($error !== null) {
            $errors[$key] = $error;
            continue;
        }
        $audit[] = ['key' => $key, 'old' => $before, 'new' => settings_get($key)];
        $saved[] = $key;
    }

    foreach ($reset as $key) {
        $def = settings_definitions()[$key] ?? null;
        if ($def === null) {
            $errors[$key] = 'unknown_setting';
            continue;
        }
        if (!empty($def['secret'])) {
            // A stored secret is wiped with `clear` (which audits a placeholder
            // instead of the value); "reset" only applies to plain settings.
            $errors[$key] = 'not_a_secret';
            continue;
        }
        $before = settings_get($key);
        settings_forget($key);
        $audit[] = ['key' => $key, 'old' => $before, 'new' => settings_get($key)];
        $saved[] = $key;
    }

    if ($errors !== []) {
        throw new ApiError('validation_failed', 'Some settings were rejected.', 422, $errors);
    }

    $pdo = db();
    $defs = settings_definitions();
    foreach ($audit as $entry) {
        $key = (string) $entry['key'];
        $old = $entry['old'] === null ? null : (string) $entry['old'];
        $new = $entry['new'] === null ? null : (string) $entry['new'];
        if ($old === $new) {
            // The form re-submits every field; only real changes are audited.
            continue;
        }
        panel_settings_audit(
            $pdo,
            $user,
            'update',
            'setting',
            $key,
            (string) ($defs[$key]['label'] ?? $key),
            [$key => [$old, $new]],
            null,
            null
        );
    }

    return ['data' => panel_settings_payload(), 'meta' => ['saved' => array_values(array_unique($saved))]];
}

// --- Sources (provenance) ------------------------------------------------

/**
 * Sources plus how many assets use each one, so the UI can explain a refused
 * delete instead of only showing "in use".
 *
 * @return list<array>
 */
function panel_settings_source_rows(PDO $pdo): array
{
    $usage = [];
    if (db_table_exists($pdo, 'assets')) {
        foreach ($pdo->query('SELECT `source`, COUNT(*) AS total FROM assets GROUP BY `source`')->fetchAll() as $row) {
            $usage[(string) $row['source']] = (int) $row['total'];
        }
    }

    $out = [];
    foreach (sources_all($pdo) as $row) {
        $slug = (string) $row['slug'];
        $out[] = [
            'slug'       => $slug,
            'label'      => (string) $row['label'],
            'color'      => $row['color'] === null ? null : (string) $row['color'],
            'is_system'  => (int) $row['is_system'] === 1,
            'is_default' => (int) $row['is_default'] === 1,
            'usage'      => $usage[$slug] ?? 0,
        ];
    }

    return $out;
}

function panel_settings_sources_payload(PDO $pdo): array
{
    return ['sources' => panel_settings_source_rows($pdo)];
}

/** GET /settings/sources */
function panel_settings_sources_index(array $params = []): array
{
    panel_settings_user('settings.sources');
    return ['data' => panel_settings_sources_payload(db())];
}

/** POST /settings/sources */
function panel_settings_sources_store(array $params = []): array
{
    $user = panel_settings_writer('settings.sources');
    $pdo = db();
    $body = panel_settings_body();

    $slug = trim((string) ($body['slug'] ?? ''));
    if ($slug === '') {
        // The legacy form asks for the slug; the SPA derives it from the label.
        $slug = source_slugify((string) ($body['label'] ?? ''));
    }
    $payload = [
        'slug'       => $slug,
        'label'      => (string) ($body['label'] ?? ''),
        'color'      => (string) ($body['color'] ?? ''),
        'is_default' => !empty($body['is_default']),
    ];

    $errors = source_validate($pdo, $payload);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The source could not be saved.', 422, $errors);
    }

    source_create($pdo, $payload);

    panel_settings_audit($pdo, $user, 'create', 'source', $slug, (string) $payload['label'], [
        'slug'  => [null, $slug],
        'label' => [null, (string) $payload['label']],
        'color' => [null, (string) $payload['color']],
    ]);

    return [
        'data'   => panel_settings_sources_payload($pdo),
        'status' => 201,
        'meta'   => ['slug' => $slug],
    ];
}

/** PATCH /settings/sources/{slug} */
function panel_settings_sources_update(array $params = []): array
{
    $user = panel_settings_writer('settings.sources');
    $pdo = db();
    $slug = (string) ($params['slug'] ?? '');
    $source = source_get($pdo, $slug);
    if ($source === null) {
        throw new ApiError('not_found', 'No source named ' . $slug . '.', 404);
    }

    $body = panel_settings_body();
    $merged = [
        'slug'       => $slug,
        'label'      => array_key_exists('label', $body) ? (string) $body['label'] : (string) $source['label'],
        'color'      => array_key_exists('color', $body) ? (string) $body['color'] : (string) ($source['color'] ?? ''),
        'is_default' => array_key_exists('is_default', $body) ? !empty($body['is_default']) : (int) $source['is_default'] === 1,
    ];

    // The slug is the identity: `source_update()` only ever changes label/colour
    // and can move the default flag, never clear it.
    $errors = source_validate($pdo, $merged, $slug);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The source could not be saved.', 422, $errors);
    }

    source_update($pdo, $slug, $merged);

    $changes = asset_event_diff(
        ['label' => (string) $source['label'], 'color' => (string) ($source['color'] ?? ''), 'is_default' => (string) (int) $source['is_default']],
        ['label' => (string) $merged['label'], 'color' => (string) $merged['color'], 'is_default' => $merged['is_default'] ? '1' : '0']
    );
    if ($changes !== []) {
        panel_settings_audit($pdo, $user, 'update', 'source', $slug, (string) $merged['label'], $changes);
    }

    return ['data' => panel_settings_sources_payload($pdo)];
}

/** DELETE /settings/sources/{slug} */
function panel_settings_sources_delete(array $params = []): array
{
    $user = panel_settings_writer('settings.sources');
    $pdo = db();
    $slug = (string) ($params['slug'] ?? '');
    $source = source_get($pdo, $slug);
    $result = source_delete($pdo, $slug);

    if (!$result['ok']) {
        $code = (string) $result['error'];
        $status = $code === 'not_found' ? 404 : 409;
        throw new ApiError($code, 'The source "' . $slug . '" cannot be deleted.', $status, ['slug' => $code]);
    }

    panel_settings_audit(
        $pdo,
        $user,
        'delete',
        'source',
        $slug,
        $source === null ? $slug : (string) $source['label'],
        ['slug' => [$slug, null]]
    );

    return ['data' => panel_settings_sources_payload($pdo), 'meta' => ['deleted' => $slug]];
}

// --- Custom-field definitions -------------------------------------------

/**
 * One definition in JSON form, plus how many asset values reference it (so the
 * UI can warn before the destructive delete).
 *
 * @return list<array>
 */
function panel_settings_field_rows(PDO $pdo): array
{
    $usage = [];
    if (db_table_exists($pdo, 'asset_custom_values')) {
        foreach ($pdo->query('SELECT field_id, COUNT(*) AS total FROM asset_custom_values GROUP BY field_id')->fetchAll() as $row) {
            $usage[(int) $row['field_id']] = (int) $row['total'];
        }
    }

    $out = [];
    foreach (field_defs($pdo, false) as $def) {
        $id = (int) $def['id'];
        $labelI18n = json_decode((string) ($def['label_i18n'] ?? ''), true);
        $out[] = [
            'id'             => $id,
            'key'            => (string) $def['field_key'],
            'label'          => (string) $def['label'],
            'label_i18n'     => is_array($labelI18n) ? $labelI18n : [],
            'type'           => (string) $def['data_type'],
            'options'        => field_options($def),
            'default'        => (string) ($def['default_value'] ?? ''),
            'validation'     => field_rules($def),
            'required'       => (int) ($def['is_required'] ?? 0) === 1,
            'unique'         => (int) ($def['is_unique'] ?? 0) === 1,
            'searchable'     => (int) ($def['is_searchable'] ?? 0) === 1,
            'in_grid'        => (int) ($def['show_in_grid'] ?? 0) === 1,
            'editable_roles' => field_editable_roles($def),
            'sort_order'     => (int) ($def['sort_order'] ?? 0),
            'active'         => (int) ($def['is_active'] ?? 0) === 1,
            'usage'          => $usage[$id] ?? 0,
        ];
    }

    return $out;
}

function panel_settings_fields_payload(PDO $pdo): array
{
    $types = [];
    foreach (field_types() as $value => $meta) {
        $types[] = [
            'value' => (string) $value,
            'label' => (string) ($meta['label'] ?? $value),
            'input' => (string) ($meta['input'] ?? 'text'),
        ];
    }

    return [
        'fields' => panel_settings_field_rows($pdo),
        'types'  => $types,
        'roles'  => array_keys(SESSION_ROLES),
    ];
}

/** Definition row => the input array `field_normalize_payload()` expects. */
function panel_settings_field_input(array $row): array
{
    return [
        'field_key'      => (string) ($row['field_key'] ?? ''),
        'label'          => (string) ($row['label'] ?? ''),
        'label_i18n'     => (array) (json_decode((string) ($row['label_i18n'] ?? ''), true) ?: []),
        'data_type'      => (string) ($row['data_type'] ?? 'text'),
        'options'        => field_options($row),
        'default_value'  => (string) ($row['default_value'] ?? ''),
        'validation'     => field_rules($row),
        'is_required'    => (int) ($row['is_required'] ?? 0) === 1,
        'is_unique'      => (int) ($row['is_unique'] ?? 0) === 1,
        'is_searchable'  => (int) ($row['is_searchable'] ?? 0) === 1,
        'show_in_grid'   => (int) ($row['show_in_grid'] ?? 0) === 1,
        'editable_roles' => field_editable_roles($row),
        'sort_order'     => (int) ($row['sort_order'] ?? 0),
        'is_active'      => (int) ($row['is_active'] ?? 1) === 1,
    ];
}

/**
 * Overlay a JSON body on that input shape.
 *
 * Only keys the model understands are copied, so a newer SPA sending extra
 * fields cannot break an older server.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $body
 * @return array<string, mixed>
 */
function panel_settings_field_apply(array $input, array $body): array
{
    $map = [
        'key'            => 'field_key',
        'label'          => 'label',
        'label_i18n'     => 'label_i18n',
        'type'           => 'data_type',
        'options'        => 'options',
        'default'        => 'default_value',
        'validation'     => 'validation',
        'required'       => 'is_required',
        'unique'         => 'is_unique',
        'searchable'     => 'is_searchable',
        'in_grid'        => 'show_in_grid',
        'editable_roles' => 'editable_roles',
        'sort_order'     => 'sort_order',
        'active'         => 'is_active',
    ];
    foreach ($body as $key => $value) {
        $target = $map[(string) $key] ?? null;
        if ($target !== null) {
            $input[$target] = $value;
        }
    }

    return $input;
}

/** GET /settings/fields */
function panel_settings_fields_index(array $params = []): array
{
    panel_settings_user('settings.fields');
    return ['data' => panel_settings_fields_payload(db())];
}

/** POST /settings/fields */
function panel_settings_fields_store(array $params = []): array
{
    $user = panel_settings_writer('settings.fields');
    $pdo = db();
    $input = panel_settings_field_apply(panel_settings_field_input([]), panel_settings_body());
    $payload = field_normalize_payload($input);

    $errors = field_validate($pdo, $payload);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The field could not be saved.', 422, $errors);
    }

    $id = field_create($pdo, $input, (string) session_user_email());

    panel_settings_audit($pdo, $user, 'create', 'field', (string) $id, (string) $input['label'], [
        'field_key' => [null, (string) $input['field_key']],
        'label'     => [null, (string) $input['label']],
        'data_type' => [null, (string) $input['data_type']],
    ]);

    return ['data' => panel_settings_fields_payload($pdo), 'status' => 201, 'meta' => ['id' => $id]];
}

/** PATCH /settings/fields/{id} */
function panel_settings_fields_update(array $params = []): array
{
    $user = panel_settings_writer('settings.fields');
    $pdo = db();
    $id = panel_settings_id($params);
    $existing = field_def_by_id($pdo, $id);
    if ($existing === null) {
        throw new ApiError('not_found', 'No custom field with id ' . $id . '.', 404);
    }

    $input = panel_settings_field_apply(panel_settings_field_input($existing), panel_settings_body());
    $payload = field_normalize_payload($input);

    $errors = field_validate($pdo, $payload, $id);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The field could not be saved.', 422, $errors);
    }

    field_update($pdo, $id, $input, (string) session_user_email());

    // Only scalars: `options`/`label_i18n`/`validation` are arrays and would
    // either bloat the audit row or trip the string cast inside the diff.
    $audited = ['field_key', 'label', 'data_type', 'default_value', 'editable_roles'];
    $before = [];
    $after = [];
    foreach ($audited as $key) {
        $beforeValue = $existing[$key] ?? '';
        $afterValue = $input[$key] ?? '';
        $before[$key] = is_array($beforeValue) ? implode(',', $beforeValue) : (string) $beforeValue;
        $after[$key] = is_array($afterValue) ? implode(',', $afterValue) : (string) $afterValue;
    }
    $changes = asset_event_diff($before, $after);
    if ($changes !== []) {
        panel_settings_audit($pdo, $user, 'update', 'field', (string) $id, (string) $input['label'], $changes);
    }

    return ['data' => panel_settings_fields_payload($pdo), 'meta' => ['id' => $id]];
}

/** DELETE /settings/fields/{id} — also drops every stored value. */
function panel_settings_fields_delete(array $params = []): array
{
    $user = panel_settings_writer('settings.fields');
    $pdo = db();
    $id = panel_settings_id($params);
    $existing = field_def_by_id($pdo, $id);
    if ($existing === null) {
        throw new ApiError('not_found', 'No custom field with id ' . $id . '.', 404);
    }

    field_delete($pdo, $id);

    panel_settings_audit(
        $pdo,
        $user,
        'delete',
        'field',
        (string) $id,
        (string) ($existing['label'] ?? $id),
        ['field_key' => [(string) ($existing['field_key'] ?? ''), null]]
    );

    return ['data' => panel_settings_fields_payload($pdo), 'meta' => ['deleted' => $id]];
}

/** POST /settings/fields/reorder — body `{"ids": [3, 1, 2]}`. */
function panel_settings_fields_reorder(array $params = []): array
{
    panel_settings_writer('settings.fields');
    $pdo = db();
    $ids = panel_settings_body()['ids'] ?? null;
    if (!is_array($ids) || $ids === []) {
        throw new ApiError('validation_failed', 'Expected a non-empty `ids` array.', 422, ['ids' => 'required']);
    }

    $known = [];
    foreach (field_defs($pdo, false, true) as $def) {
        $known[(int) $def['id']] = true;
    }
    foreach ($ids as $id) {
        if (!isset($known[(int) $id])) {
            throw new ApiError('validation_failed', 'Unknown field ids in the new order.', 422, ['ids' => 'not_found']);
        }
    }

    field_reorder($pdo, array_map('intval', $ids));

    return ['data' => panel_settings_fields_payload($pdo)];
}

// --- API keys ------------------------------------------------------------

/**
 * Key row => JSON. The hash never leaves the server; the prefix is enough to
 * tell two keys apart in the UI.
 *
 * @param array<string, mixed> $row
 */
function panel_settings_key_row(array $row): array
{
    $public = api_key_public($row);

    return [
        'id'              => (int) $public['id'],
        'label'           => (string) $public['label'],
        'prefix'          => (string) $public['prefix'],
        'company'         => $public['company'] === null ? null : (string) $public['company'],
        'source_slug'     => $public['source_slug'] === null ? null : (string) $public['source_slug'],
        'allowed_sources' => array_values(array_filter(explode(',', (string) ($public['allowed_sources'] ?? '')))),
        'ip_allowlist'    => (string) ($public['ip_allowlist'] ?? ''),
        'can_read'        => (int) $public['can_read'] === 1,
        'can_write'       => (int) $public['can_write'] === 1,
        'can_delete'      => (int) $public['can_delete'] === 1,
        'can_users'       => (int) ($public['can_users'] ?? 0) === 1,
        'is_active'       => (int) $public['is_active'] === 1,
        'created_at'      => $public['created_at'] === null ? null : (string) $public['created_at'],
        'created_by'      => $public['created_by'] === null ? null : (string) $public['created_by'],
        'rotated_at'      => $public['rotated_at'] === null ? null : (string) $public['rotated_at'],
        'last_used_at'    => $public['last_used_at'] === null ? null : (string) $public['last_used_at'],
        'last_used_ip'    => $public['last_used_ip'] === null ? null : (string) $public['last_used_ip'],
    ];
}

function panel_settings_keys_payload(PDO $pdo): array
{
    return [
        'keys'    => array_map('panel_settings_key_row', api_keys_all($pdo)),
        'sources' => panel_settings_source_rows($pdo),
    ];
}

/**
 * Input array for `api_key_normalize_payload()` from a stored row.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function panel_settings_key_input(array $row): array
{
    return [
        'label'           => (string) ($row['label'] ?? ''),
        'company'         => (string) ($row['company'] ?? ''),
        'source_slug'     => (string) ($row['source_slug'] ?? ''),
        'allowed_sources' => (string) ($row['allowed_sources'] ?? ''),
        'ip_allowlist'    => (string) ($row['ip_allowlist'] ?? ''),
        'can_read'        => (int) ($row['can_read'] ?? 1) === 1,
        'can_write'       => (int) ($row['can_write'] ?? 1) === 1,
        'can_delete'      => (int) ($row['can_delete'] ?? 0) === 1,
        'can_users'       => (int) ($row['can_users'] ?? 0) === 1,
        'is_active'       => (int) ($row['is_active'] ?? 1) === 1,
    ];
}

/** GET /settings/api-keys */
function panel_settings_keys_index(array $params = []): array
{
    panel_settings_user('settings.api_keys');
    return ['data' => panel_settings_keys_payload(db())];
}

/** POST /settings/api-keys — the token is returned exactly once. */
function panel_settings_keys_store(array $params = []): array
{
    $user = panel_settings_writer('settings.api_keys');
    $pdo = db();
    $payload = api_key_normalize_payload(panel_settings_body());

    $errors = api_key_validate($pdo, $payload);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The API key could not be created.', 422, $errors);
    }

    $created = api_key_create($pdo, $payload, $user['email']);

    panel_settings_audit(
        $pdo,
        $user,
        'create',
        'api_key',
        (string) $created['id'],
        (string) $payload['label'],
        [
            'label'   => [null, (string) $payload['label']],
            'company' => [null, (string) ($payload['company'] ?? '')],
            'can_read'  => [null, (string) $payload['can_read']],
            'can_write' => [null, (string) $payload['can_write']],
            'can_delete' => [null, (string) $payload['can_delete']],
            'can_users' => [null, (string) $payload['can_users']],
        ],
        null,
        $payload['company'] === null ? null : (string) $payload['company']
    );

    return [
        'data'   => panel_settings_keys_payload($pdo),
        'status' => 201,
        'meta'   => ['id' => $created['id'], 'token' => $created['token']],
    ];
}

/** PATCH /settings/api-keys/{id} — scopes only, the token is untouched. */
function panel_settings_keys_update(array $params = []): array
{
    $user = panel_settings_writer('settings.api_keys');
    $pdo = db();
    $id = panel_settings_id($params);
    $existing = api_key_get($pdo, $id);
    if ($existing === null) {
        throw new ApiError('not_found', 'No API key with id ' . $id . '.', 404);
    }

    $input = panel_settings_key_input($existing);
    foreach (panel_settings_body() as $key => $value) {
        if (array_key_exists((string) $key, $input)) {
            $input[(string) $key] = $value;
        }
    }
    $payload = api_key_normalize_payload($input);

    $errors = api_key_validate($pdo, $payload);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The API key could not be saved.', 422, $errors);
    }

    api_key_update($pdo, $id, $payload);

    $audited = ['label', 'company', 'source_slug', 'allowed_sources', 'ip_allowlist', 'can_read', 'can_write', 'can_delete', 'can_users', 'is_active'];
    $before = [];
    $after = [];
    foreach ($audited as $key) {
        $before[$key] = (string) ($existing[$key] ?? '');
        $after[$key] = (string) ($payload[$key] ?? '');
    }
    $changes = asset_event_diff($before, $after);
    if ($changes !== []) {
        panel_settings_audit(
            $pdo,
            $user,
            'update',
            'api_key',
            (string) $id,
            (string) $payload['label'],
            $changes,
            null,
            $payload['company'] === null ? null : (string) $payload['company']
        );
    }

    return ['data' => panel_settings_keys_payload($pdo), 'meta' => ['id' => $id]];
}

/** POST /settings/api-keys/{id}/rotate — new token, same scopes. */
function panel_settings_keys_rotate(array $params = []): array
{
    $user = panel_settings_writer('settings.api_keys');
    $pdo = db();
    $id = panel_settings_id($params);
    $existing = api_key_get($pdo, $id);
    $token = api_key_rotate($pdo, $id);
    if ($token === null) {
        throw new ApiError('not_found', 'No API key with id ' . $id . '.', 404);
    }

    panel_settings_audit(
        $pdo,
        $user,
        'key_rotate',
        'api_key',
        (string) $id,
        (string) ($existing['label'] ?? $id),
        [],
        'Token rotated',
        $existing === null || $existing['company'] === null ? null : (string) $existing['company']
    );

    return ['data' => panel_settings_keys_payload($pdo), 'meta' => ['id' => $id, 'token' => $token]];
}

/** DELETE /settings/api-keys/{id} */
function panel_settings_keys_delete(array $params = []): array
{
    $user = panel_settings_writer('settings.api_keys');
    $pdo = db();
    $id = panel_settings_id($params);
    $existing = api_key_get($pdo, $id);
    if (!api_key_delete($pdo, $id)) {
        throw new ApiError('not_found', 'No API key with id ' . $id . '.', 404);
    }

    panel_settings_audit(
        $pdo,
        $user,
        'delete',
        'api_key',
        (string) $id,
        (string) ($existing['label'] ?? $id),
        ['label' => [(string) ($existing['label'] ?? ''), null]],
        null,
        $existing === null || $existing['company'] === null ? null : (string) $existing['company']
    );

    return ['data' => panel_settings_keys_payload($pdo), 'meta' => ['deleted' => $id]];
}

// --- Users (tenant-scoped) ------------------------------------------------

/**
 * Signed-in actor allowed to manage the roster.
 *
 * `users.manage` opens the Users tab for admins and superadmins. An account
 * without a company is a superadmin by definition (`session_roster_sync()`
 * keeps the session row in step), so an unbound non-superadmin is refused
 * instead of silently matching an empty `company` predicate.
 */
function panel_settings_user_actor(): array
{
    $user = session_require_capability('users.manage');
    if (
        session_role_normalize((string) ($user['role'] ?? '')) !== 'superadmin'
        && trim((string) ($user['company'] ?? '')) === ''
    ) {
        throw new ApiError(
            'forbidden',
            'An account without a company is a superadmin; it cannot manage a tenant roster.',
            403
        );
    }

    return $user;
}

function panel_settings_is_superadmin(array $user): bool
{
    return session_role_normalize((string) ($user['role'] ?? '')) === 'superadmin';
}

/**
 * Roles an actor may assign.
 *
 * A superadmin assigns anything; an admin only down (user/manager). The
 * catalogue order is weakest first, which is what the select renders.
 *
 * @return list<string>
 */
function panel_settings_assignable_roles(array $user): array
{
    return panel_settings_is_superadmin($user) ? array_keys(SESSION_ROLES) : ['user', 'manager'];
}

/**
 * Rows visible to the actor, with the per-row write permission.
 *
 * The scope is applied in SQL (`company = ?`), not after the fetch: a
 * cross-company row must be indistinguishable from a missing one. `manageable`
 * adds the role ceiling — an admin cannot touch a row at or above their own
 * rank (self included, which the UI already disables).
 *
 * @return list<array{email: string, company: string, role: string, is_self: bool, manageable: bool}>
 */
function panel_settings_user_rows(PDO $pdo, array $actor): array
{
    if (!db_table_exists($pdo, 'users')) {
        return [];
    }

    $all = panel_settings_is_superadmin($actor);
    $sql = 'SELECT email, company, role FROM users';
    $bind = [];
    if (!$all) {
        $sql .= ' WHERE company = ?';
        $bind[] = (string) ($actor['company'] ?? '');
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($bind);

    $self = strtolower((string) ($actor['email'] ?? ''));
    $actorRank = session_role_rank((string) ($actor['role'] ?? ''));
    $assignable = panel_settings_assignable_roles($actor);

    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $email = (string) $row['email'];
        $role = session_role_normalize($row['role'] ?? null);
        $isSelf = strcasecmp($email, $self) === 0;
        $rows[] = [
            'email'      => $email,
            'company'    => (string) ($row['company'] ?? ''),
            'role'       => $role,
            'is_self'    => $isSelf,
            'manageable' => !$isSelf && ($all || (
                session_role_rank($role) < $actorRank && in_array($role, $assignable, true)
            )),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        $rank = session_role_rank($b['role']) <=> session_role_rank($a['role']);
        return $rank !== 0 ? $rank : strcasecmp($a['email'], $b['email']);
    });

    return $rows;
}

function panel_settings_users_payload(PDO $pdo, array $actor): array
{
    $all = panel_settings_is_superadmin($actor);
    $company = trim((string) ($actor['company'] ?? ''));

    return [
        'users'      => panel_settings_user_rows($pdo, $actor),
        'roles'      => panel_settings_assignable_roles($actor),
        // Admins never choose a company; the registry is only meaningful to a
        // superadmin, and their own tenant is the only option they can use.
        'companies'  => $all ? company_names($pdo) : ($company === '' ? [] : [$company]),
        'scope'      => ['company' => $company, 'all_companies' => $all],
        'can_create' => true,
    ];
}

/** GET /settings/users */
function panel_settings_users_index(array $params = []): array
{
    $actor = panel_settings_user_actor();
    return ['data' => panel_settings_users_payload(db(), $actor)];
}


/**
 * PATCH /settings/users/{email} — body `{ "role": "manager", "company": "Acme" }`.
 *
 * `company` is accepted only from a superadmin; an admin is pinned to their own
 * tenant. Cross-company lookups answer 404 (never 403) so the endpoint does not
 * disclose that a row exists elsewhere.
 */
function panel_settings_users_update(array $params = []): array
{
    $actor = panel_settings_writer('users.manage');
    $pdo = db();
    $email = trim(rawurldecode((string) ($params['email'] ?? '')));
    if ($email === '') {
        throw new ApiError('invalid_email', 'Expected an e-mail in the path.', 400);
    }

    $all = panel_settings_is_superadmin($actor);
    $sql = 'SELECT email, company, role FROM users WHERE email = ?';
    $bind = [$email];
    if (!$all) {
        $sql .= ' AND company = ?';
        $bind[] = (string) ($actor['company'] ?? '');
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($bind);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new ApiError('not_found', 'No user with e-mail ' . $email . '.', 404);
    }

    if (strcasecmp($email, (string) ($actor['email'] ?? '')) === 0) {
        // Removing your own rights would lock the instance out of user
        // management with no way back in from the panel.
        throw new ApiError('self_role_change', 'You cannot change your own role.', 409, ['role' => 'self_role_change']);
    }

    $targetRole = session_role_normalize((string) ($row['role'] ?? ''));
    if (!$all && session_role_rank($targetRole) >= session_role_rank((string) ($actor['role'] ?? ''))) {
        throw new ApiError(
            'forbidden',
            'You cannot change a user at or above your own role.',
            403,
            ['role' => 'role_not_allowed']
        );
    }

    $body = panel_settings_body();
    $role = array_key_exists('role', $body)
        ? strtolower(trim((string) $body['role']))
        : $targetRole;
    if (!isset(SESSION_ROLES[$role])) {
        throw new ApiError('validation_failed', 'Unknown role.', 422, ['role' => 'invalid_option']);
    }
    if (!in_array($role, panel_settings_assignable_roles($actor), true)) {
        throw new ApiError('validation_failed', 'Your role cannot assign that role.', 422, ['role' => 'role_not_allowed']);
    }

    $company = (string) ($row['company'] ?? '');
    if (array_key_exists('company', $body)) {
        if (!$all) {
            throw new ApiError('forbidden', 'You cannot move a user to another company.', 403, ['company' => 'forbidden']);
        }
        $company = trim((string) $body['company']);
        if ($company !== '') {
            $canonical = company_canonical($pdo, $company);
            if ($canonical === '') {
                throw new ApiError('validation_failed', 'Unknown company.', 422, ['company' => 'invalid_option']);
            }
            $company = $canonical;
        }
    }

    if ($company === '' && $role !== 'superadmin') {
        // A user without a company is a superadmin; keep the invariant instead
        // of creating a row no tenant can reach.
        throw new ApiError('validation_failed', 'A user without a company must be a superadmin.', 422, ['company' => 'company_required']);
    }

    $changes = asset_event_diff(
        ['company' => (string) ($row['company'] ?? ''), 'role' => $targetRole],
        ['company' => $company, 'role' => $role]
    );
    if ($changes === []) {
        return ['data' => panel_settings_users_payload($pdo, $actor), 'meta' => ['email' => $email, 'role' => $role]];
    }

    if ($role !== $targetRole) {
        user_guard_last_superadmin($pdo, $row, $role);
    }

    $pdo->prepare('UPDATE users SET company = ?, role = ? WHERE email = ?')->execute([$company, $role, $email]);

    user_audit(
        $pdo,
        $role !== $targetRole ? 'role_change' : 'update',
        (string) ($actor['email'] ?? 'system'),
        (string) $row['email'],
        $changes,
        $company === '' ? null : $company
    );

    return [
        'data' => panel_settings_users_payload($pdo, $actor),
        'meta' => ['email' => $email, 'role' => $role, 'company' => $company],
    ];
}


/**
 * POST /settings/users — body `{ "email", "company", "role" }`.
 *
 * The row authorises an existing Keycloak account; this endpoint never creates
 * one (see `lib/users.php`). An admin always creates inside their own company
 * and only with the roles below their rank.
 */
function panel_settings_users_store(array $params = []): array
{
    $actor = panel_settings_writer('users.manage');
    $pdo = db();
    $input = user_normalize_input(panel_settings_body());
    $data = $input['data'];

    $email = (string) ($data['email'] ?? '');
    $role = strtolower(trim((string) ($data['role'] ?? '')));
    $companyInput = trim((string) ($data['company'] ?? ''));

    $errors = [];
    foreach ($input['unknown'] as $key) {
        $errors[(string) $key] = 'unknown_field';
    }
    if ($email === '') {
        $errors['email'] = 'required';
    } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'invalid_email';
    } elseif (mb_strlen($email) > 191) {
        $errors['email'] = 'too_long';
    }
    if (!isset(SESSION_ROLES[$role])) {
        $errors['role'] = 'invalid_option';
    } elseif (!in_array($role, panel_settings_assignable_roles($actor), true)) {
        $errors['role'] = 'role_not_allowed';
    }

    if (panel_settings_is_superadmin($actor)) {
        if ($companyInput !== '') {
            $canonical = company_canonical($pdo, $companyInput);
            if ($canonical === '') {
                $errors['company'] = 'invalid_option';
            }
            $companyInput = $canonical;
        }
    } else {
        $ownCompany = (string) ($actor['company'] ?? '');
        if ($companyInput !== '' && strcasecmp($companyInput, $ownCompany) !== 0) {
            throw new ApiError(
                'forbidden',
                'You can only manage users of your own company.',
                403,
                ['company' => 'forbidden']
            );
        }
        $companyInput = $ownCompany;
    }

    if ($companyInput === '' && $role !== 'superadmin' && !isset($errors['company'])) {
        $errors['company'] = 'company_required';
    }

    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The user could not be created.', 422, $errors);
    }
    if (user_find($pdo, $email) !== null) {
        throw new ApiError('duplicate', 'A user with e-mail ' . $email . ' already exists.', 409, ['email' => 'duplicate']);
    }

    $created = user_create($pdo, [
        'email'   => $email,
        'company' => $companyInput,
        'role'    => $role,
    ], (string) ($actor['email'] ?? 'system'));

    return [
        'data'   => panel_settings_users_payload($pdo, $actor),
        'status' => 201,
        'meta'   => ['email' => $created['email']],
    ];
}

/**
 * DELETE /settings/users/{email}
 *
 * Removing the Keycloak account is out of scope: this only revokes the
 * authorisation row. The own row is refused (`409 self_delete`) and the last
 * superadmin stays protected.
 */
function panel_settings_users_delete(array $params = []): array
{
    $actor = panel_settings_writer('users.manage');
    $pdo = db();
    $email = trim(rawurldecode((string) ($params['email'] ?? '')));
    if ($email === '') {
        throw new ApiError('invalid_email', 'Expected an e-mail in the path.', 400);
    }

    $all = panel_settings_is_superadmin($actor);
    $sql = 'SELECT email, company, role FROM users WHERE email = ?';
    $bind = [$email];
    if (!$all) {
        $sql .= ' AND company = ?';
        $bind[] = (string) ($actor['company'] ?? '');
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($bind);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new ApiError('not_found', 'No user with e-mail ' . $email . '.', 404);
    }

    if (strcasecmp($email, (string) ($actor['email'] ?? '')) === 0) {
        throw new ApiError('self_delete', 'You cannot delete your own account.', 409, ['email' => 'self_delete']);
    }
    $targetRole = session_role_normalize((string) ($row['role'] ?? ''));
    if (!$all && session_role_rank($targetRole) >= session_role_rank((string) ($actor['role'] ?? ''))) {
        throw new ApiError(
            'forbidden',
            'You cannot delete a user at or above your own role.',
            403,
            ['role' => 'role_not_allowed']
        );
    }

    user_guard_last_superadmin($pdo, $row);
    $pdo->prepare('DELETE FROM users WHERE email = ?')->execute([(string) $row['email']]);

    user_audit(
        $pdo,
        'delete',
        (string) ($actor['email'] ?? 'system'),
        (string) $row['email'],
        [],
        (string) ($row['company'] ?? '') === '' ? null : (string) $row['company']
    );

    return [
        'data' => panel_settings_users_payload($pdo, $actor),
        'meta' => ['deleted' => (string) $row['email']],
    ];
}

// --- Companies (tenant registry, superadmin) -----------------------------

function panel_settings_companies_payload(PDO $pdo): array
{
    return ['companies' => company_rows($pdo)];
}

/** GET /settings/companies */
function panel_settings_companies_index(array $params = []): array
{
    panel_settings_user('settings.companies');
    return ['data' => panel_settings_companies_payload(db())];
}

/** POST /settings/companies — body `{ "name": "Acme" }`. */
function panel_settings_companies_store(array $params = []): array
{
    $actor = panel_settings_writer('settings.companies');
    $pdo = db();
    $name = trim((string) (panel_settings_body()['name'] ?? ''));
    $created = company_create($pdo, $name, (string) ($actor['email'] ?? 'system'));

    return [
        'data'   => panel_settings_companies_payload($pdo),
        'status' => 201,
        'meta'   => ['name' => $created['name']],
    ];
}

/** DELETE /settings/companies/{name} — refused while rows still reference it. */
function panel_settings_companies_delete(array $params = []): array
{
    $actor = panel_settings_writer('settings.companies');
    $pdo = db();
    $name = trim(rawurldecode((string) ($params['name'] ?? '')));
    if ($name === '') {
        throw new ApiError('invalid_name', 'Expected a company name in the path.', 400);
    }

    $result = company_delete($pdo, $name, (string) ($actor['email'] ?? 'system'));
    if (!$result['ok']) {
        $code = (string) ($result['error'] ?? 'not_found');
        if ($code === 'in_use') {
            $usage = (array) ($result['usage'] ?? []);
            throw new ApiError(
                'in_use',
                'The company still has users, devices or API keys.',
                409,
                ['name' => 'in_use', 'usage' => $usage]
            );
        }
        throw new ApiError('not_found', 'No company named ' . $name . '.', 404);
    }

    return [
        'data' => panel_settings_companies_payload($pdo),
        'meta' => ['deleted' => (string) ($result['name'] ?? $name)],
    ];
}

// --- Inventory categories -------------------------------------------------
//
// The vocabulary behind the (now required) `category` field of the Assets and
// Systems tabs. `kind` is fixed per row: the form of one tab never offers the
// other tab's names, and the items carrying a name are per kind, so "move it to
// the other tab" is a delete + create, not a rename.
//
// Like the company registry, a row in use cannot simply vanish: the delete names
// the category that receives the items (`reassign_to`), and the last category of
// a kind is refused outright — with no vocabulary left the required field could
// never be satisfied again.

/** GET /settings/categories */
function panel_settings_categories_index(array $params = []): array
{
    panel_settings_user('settings.categories');
    return ['data' => panel_settings_categories_payload(db())];
}

/**
 * POST /settings/categories — body `{ "kind": "asset", "name": "Printer" }`.
 *
 * `422` carries `errors` keyed like a device write (`kind` / `name`), which is
 * what the tab renders next to its input.
 */
function panel_settings_categories_store(array $params = []): array
{
    $actor = panel_settings_writer('settings.categories');
    $pdo = db();
    $body = panel_settings_body();
    $kind = trim((string) ($body['kind'] ?? ''));
    $name = trim((string) ($body['name'] ?? ''));

    $errors = panel_settings_category_errors($pdo, $kind, $name);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The category could not be saved.', 422, $errors);
    }

    $email = (string) ($actor['email'] ?? 'system');
    $id = inventory_category_create($pdo, $kind, $name, $email);
    panel_settings_audit($pdo, $actor, 'create', 'category', (string) $id, $name, ['kind' => $kind]);

    return [
        'data'   => panel_settings_categories_payload($pdo),
        'status' => 201,
        'meta'   => ['id' => $id],
    ];
}

/**
 * PATCH /settings/categories/{id} — body `{ "name": "…" }`.
 *
 * The rename cascades to `inventory_items`, so the items keep pointing at a name
 * the validator accepts. `meta.items` says how many moved.
 */
function panel_settings_categories_update(array $params = []): array
{
    $actor = panel_settings_writer('settings.categories');
    $pdo = db();
    $row = panel_settings_category_row($pdo, panel_settings_id($params));
    $kind = (string) $row['kind'];
    $previous = (string) $row['name'];
    $name = trim((string) (panel_settings_body()['name'] ?? ''));

    $errors = panel_settings_category_errors($pdo, $kind, $name, (int) $row['id']);
    if ($errors !== []) {
        throw new ApiError('validation_failed', 'The category could not be saved.', 422, $errors);
    }

    $email = (string) ($actor['email'] ?? 'system');
    $moved = inventory_category_rename($pdo, $row, $name, $email);

    if ($name !== $previous) {
        panel_settings_audit($pdo, $actor, 'update', 'category', (string) $row['id'], $name, [
            'kind'  => $kind,
            'from'  => $previous,
            'items' => $moved,
        ]);
    }

    return [
        'data' => panel_settings_categories_payload($pdo),
        'meta' => ['items' => $moved],
    ];
}

/**
 * DELETE /settings/categories/{id}
 *
 * Body `{ "reassign_to": "Other" }`, or `?reassign_to=Other` for a plain DELETE.
 *
 *  409 `in_use`         items still point at it and no target was named
 *  422 `invalid_target` the target is not another category of the same kind
 *  409 `last_category`  it is the only category of that kind
 */
function panel_settings_categories_delete(array $params = []): array
{
    $actor = panel_settings_writer('settings.categories');
    $pdo = db();
    $row = panel_settings_category_row($pdo, panel_settings_id($params));
    $kind = (string) $row['kind'];
    $name = (string) $row['name'];

    $body = panel_settings_body();
    $target = trim((string) ($body['reassign_to'] ?? ($_GET['reassign_to'] ?? '')));

    $usage = inventory_category_usage($pdo, $kind, $name);
    $siblings = array_values(array_filter(
        inventory_category_names($pdo, $kind),
        static fn (string $candidate): bool => $candidate !== $name
    ));

    if ($siblings === []) {
        throw new ApiError(
            'last_category',
            'The last category of this kind cannot be deleted.',
            409,
            ['name' => 'last_category']
        );
    }

    if ($target !== '') {
        if (!in_array($target, $siblings, true)) {
            throw new ApiError(
                'invalid_target',
                'Reassign the items to another category of the same kind.',
                422,
                ['reassign_to' => 'invalid_option', 'categories' => $siblings]
            );
        }
    } elseif ($usage > 0) {
        throw new ApiError(
            'in_use',
            'The category still has items; name the category that receives them.',
            409,
            ['name' => 'in_use', 'usage' => $usage, 'categories' => $siblings]
        );
    }

    $email = (string) ($actor['email'] ?? 'system');
    $moved = inventory_category_delete($pdo, $row, $target !== '' ? $target : null, $email);

    panel_settings_audit($pdo, $actor, 'delete', 'category', (string) $row['id'], $name, [
        'kind'        => $kind,
        'reassign_to' => $target !== '' ? $target : null,
        'reassigned'  => $moved,
    ]);

    return [
        'data' => panel_settings_categories_payload($pdo),
        'meta' => ['deleted' => $name, 'reassigned' => $moved],
    ];
}

/**
 * POST /settings/categories/defaults — "Re-add default categories".
 *
 * Puts back a shipped default that was deleted and gives an untouched one its
 * catalogue key back. Additive only: it never deletes or renames a registry row
 * and never writes `inventory_items`, so no item changes category. Repeating the
 * call is a no-op (an idempotent button is a safe button).
 *
 * `409 unmigrated` when the registry table does not exist at all: there is no
 * vocabulary to restore into.
 */
function panel_settings_categories_defaults_store(array $params = []): array
{
    $actor = panel_settings_writer('settings.categories');
    $pdo = db();

    if (!db_table_exists($pdo, 'inventory_categories')) {
        throw new ApiError(
            'unmigrated',
            'The category registry does not exist yet; run the migrations first.',
            409
        );
    }

    $email = (string) ($actor['email'] ?? 'system');
    $result = inventory_categories_restore_defaults($pdo, $email);

    // One row per field in the Logs diff: it reads `from → to`, so the list of
    // names goes on the "to" side and the previous state stays empty.
    $changes = [];
    if ($result['added'] !== []) {
        $changes['added'] = [null, implode(', ', $result['added'])];
    }
    if ($result['relabelled'] !== []) {
        $changes['relabelled'] = [null, implode(', ', $result['relabelled'])];
    }
    if ($changes !== []) {
        panel_settings_audit($pdo, $actor, 'update', 'category', 'defaults', 'default categories', $changes);
    }

    return [
        'data' => panel_settings_categories_payload($pdo),
        'meta' => [
            'added'      => count($result['added']),
            'relabelled' => count($result['relabelled']),
            'reordered'  => $result['reordered'],
        ],
    ];
}

/**
 * Registry rows with their item counts and catalogue keys, kind by kind in
 * display order.
 *
 * The usage map is one grouped query instead of N counts: the tab renders every
 * category of both kinds at once.
 */
function panel_settings_categories_payload(PDO $pdo): array
{
    $usage = [];
    if (db_table_exists($pdo, 'inventory_items')) {
        $rows = $pdo->query(
            "SELECT kind, category, COUNT(*) AS total
               FROM inventory_items
              WHERE category IS NOT NULL AND category <> ''
              GROUP BY kind, category"
        )->fetchAll() ?: [];
        foreach ($rows as $row) {
            $usage[(string) $row['kind'] . "\x1f" . (string) $row['category']] = (int) $row['total'];
        }
    }

    $categories = [];
    foreach (inventory_kinds() as $kind) {
        foreach (inventory_categories($pdo, $kind) as $row) {
            $name = (string) $row['name'];
            $categories[] = [
                'id'        => (int) $row['id'],
                'kind'      => $kind,
                'name'      => $name,
                // Catalogue key of a shipped default; the SPA renders
                // `t(label_key) ?? name`, so the stored name stays visible as
                // what the item and the API carry.
                'label_key' => $row['label_key'] ?? null,
                'usage'     => $usage[$kind . "\x1f" . $name] ?? 0,
            ];
        }
    }

    return ['categories' => $categories, 'kinds' => inventory_kinds()];
}

/**
 * Validate a category name for a kind.
 *
 * Duplicates are compared case-insensitively: `utf8mb4_unicode_ci` already folds
 * them in the unique index, and "Monitor"/"monitor" as two options would defeat
 * the point of a controlled vocabulary.
 *
 * @return array<string, string> field => error code
 */
function panel_settings_category_errors(PDO $pdo, string $kind, string $name, ?int $ignoreId = null): array
{
    if (!inventory_kind_valid($kind)) {
        return ['kind' => 'invalid_option'];
    }
    if ($name === '') {
        return ['name' => 'required'];
    }
    if (mb_strlen($name) > 64) {
        return ['name' => 'too_long'];
    }
    foreach (inventory_categories($pdo, $kind) as $existing) {
        if ($existing['id'] === $ignoreId) {
            continue;
        }
        if (mb_strtolower($existing['name']) === mb_strtolower($name)) {
            return ['name' => 'duplicate'];
        }
    }

    return [];
}

/** Registry row by path id; 404 when the table or the row is missing. */
function panel_settings_category_row(PDO $pdo, int $id): array
{
    $row = inventory_category_get($pdo, $id);
    if ($row === null) {
        throw new ApiError('not_found', 'No category with id ' . $id . '.', 404);
    }

    return $row;
}

// --- Role permissions ----------------------------------------------------

/** GET /settings/permissions */
function panel_settings_permissions_index(array $params = []): array
{
    panel_settings_user('permissions.manage');
    return ['data' => permission_matrix_payload(db())];
}

/**
 * PUT /settings/permissions
 *
 * Body: `{"capabilities": {"<role>": {"<capability>": bool}}, "fields": {"<field>": ["role", …]}}`.
 * Omitted sections are left untouched. Superadmin is forced on for every field
 * and is never stored as a capability override.
 */
function panel_settings_permissions_update(array $params = []): array
{
    $user = panel_settings_writer('permissions.manage');
    $pdo = db();
    $result = permission_matrix_save($pdo, panel_settings_body(), (string) $user['email']);
    if ($result['errors'] !== []) {
        throw new ApiError('validation_failed', 'The permission matrix could not be saved.', 422, $result['errors']);
    }

    if ($result['changed'] !== []) {
        panel_settings_audit(
            $pdo,
            $user,
            'update',
            'permission',
            'matrix',
            'Role permissions',
            $result['changed']
        );
    }

    return [
        'data' => permission_matrix_payload($pdo),
        'meta' => ['changed' => count($result['changed'])],
    ];
}

// --- Source move ---------------------------------------------------------

/**
 * POST /settings/sources/move — body `{"from": "eset", "to": "manual"}`.
 *
 * Rewrites assets, API-key defaults/allowlists and the configured default in one
 * transaction. The source row is not deleted; the admin can remove it afterwards
 * once the list shows it is unused.
 */
function panel_settings_sources_move(array $params = []): array
{
    $user = panel_settings_writer('settings.sources');
    $pdo = db();
    $body = panel_settings_body();
    $from = trim((string) ($body['from'] ?? ''));
    $to = trim((string) ($body['to'] ?? ''));
    if ($from === '' || $to === '') {
        throw new ApiError('validation_failed', 'Both source slugs are required.', 422, [
            'from' => $from === '' ? 'required' : null,
            'to'   => $to === '' ? 'required' : null,
        ]);
    }

    $source = source_get($pdo, $from);
    $result = source_move($pdo, $from, $to, (string) $user['email']);
    if (!$result['ok']) {
        $code = (string) $result['error'];
        $status = in_array($code, ['source_not_found', 'target_not_found'], true) ? 404 : 422;
        $field = $code === 'target_not_found' ? 'to' : 'from';
        throw new ApiError($code, 'The sources could not be moved.', $status, [$field => $code]);
    }

    panel_settings_audit(
        $pdo,
        $user,
        'update',
        'source',
        $from,
        $source === null ? $from : (string) $source['label'],
        [
            'assets'          => [null, (string) $result['assets']],
            'api_keys'        => [null, (string) $result['api_keys']],
            'target_source'   => [null, $to],
            'default_changed' => [null, $result['default_changed'] ? '1' : '0'],
        ],
        'Moved source references to ' . $to
    );

    return [
        'data' => panel_settings_sources_payload($pdo),
        'meta' => [
            'from'            => $from,
            'to'              => $to,
            'assets'          => $result['assets'],
            'api_keys'        => $result['api_keys'],
            'default_changed' => $result['default_changed'],
        ],
    ];
}

// --- Maintenance ---------------------------------------------------------

/**
 * Schema state plus the diagnostics the legacy Maintenance tab shows. No
 * credential is included: only the database *name* and the server version.
 */
function panel_settings_maintenance_payload(): array
{
    $pdo = db_try();
    $status = migrate_status($pdo);

    $counts = [];
    if ($pdo !== null) {
        foreach (['api_keys' => 'api_keys', 'sources' => 'asset_sources', 'fields' => 'asset_field_defs'] as $label => $table) {
            if (!db_table_exists($pdo, $table)) {
                $counts[$label] = 0;
                continue;
            }
            $counts[$label] = (int) $pdo->query(sprintf('SELECT COUNT(*) FROM `%s`', $table))->fetchColumn();
        }
    }

    return [
        'migrations'  => $status,
        'diagnostics' => [
            'app_version'    => defined('APP_VERSION') ? (string) APP_VERSION : '',
            'app_env'        => app_env(),
            'php_version'    => PHP_VERSION,
            'database'       => defined('DB_NAME') ? (string) DB_NAME : '',
            'db_version'     => $pdo === null ? '' : (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            'timezone'       => app_timezone(),
            'now'            => app_date(gmdate('Y-m-d H:i:s')),
            'encryption'     => crypto_enabled(),
            'counts'         => $counts,
        ],
    ];
}

/** GET /settings/maintenance */
function panel_settings_maintenance_show(array $params = []): array
{
    panel_settings_user('settings.maintenance');
    return ['data' => panel_settings_maintenance_payload()];
}

/**
 * Re-throw a migration-lock failure as the panel's 409.
 *
 * The container entrypoint migrates on every start, so a click here can collide
 * with a container that is already applying the same versions. That is a
 * conflict to retry, not a server error — and the 409 carries the timeout
 * message so the toast explains what to do.
 *
 * @return never
 */
function panel_migration_lock_conflict(RuntimeException $e): never
{
    throw new ApiError('migration_in_progress', $e->getMessage(), 409, ['migration' => 'in_progress']);
}

/**
 * POST /settings/maintenance/migrate — body `{"dry_run": true}`.
 *
 * The dry run is the default: a schema change has to be asked for explicitly.
 */
function panel_settings_maintenance_migrate(array $params = []): array
{
    $user = panel_settings_writer('settings.maintenance');
    $pdo = db();
    $dryRun = !empty(panel_settings_body()['dry_run']);

    try {
        $run = migrate_run($pdo, $dryRun);
    } catch (RuntimeException $e) {
        panel_migration_lock_conflict($e);
    }
    $payload = panel_settings_maintenance_payload();

    if (!$dryRun && $run['applied'] !== []) {
        panel_settings_audit(
            $pdo,
            $user,
            'update',
            'migration',
            'schema',
            'schema',
            [],
            'Applied: ' . implode(', ', $run['applied'])
        );
    }

    return [
        'data' => $payload,
        'meta' => [
            'dry_run' => $run['dry_run'],
            'applied' => $run['applied'],
            'skipped' => $run['skipped'],
            'log'     => $run['log'],
            'ready'   => $payload['migrations']['ready'],
        ],
    ];
}

// --- Grid columns --------------------------------------------------------

/**
 * Every column the admin may show in the grid, in the current order.
 *
 * Built-in columns come from `asset_column_defs()` (labelled with their `col_*`
 * translation key), custom fields from `asset_field_defs` (labelled with their
 * own localized label). `enabled` is what the device grid renders; ids missing
 * from `layout.order` are appended by `grid_layout_normalize()`.
 */
function panel_settings_columns_payload(?PDO $pdo = null): array
{
    $pdo ??= db_try();
    $layout = grid_layout_get($pdo);
    $defs = asset_column_defs();

    $custom = [];
    if ($pdo !== null && db_table_exists($pdo, 'asset_field_defs')) {
        foreach (field_defs($pdo) as $def) {
            $custom['custom:' . (string) $def['field_key']] = $def;
        }
    }

    $columns = [];
    foreach ((array) $layout['order'] as $id) {
        $id = (string) $id;
        if ($id === 'files') {
            $columns[] = [
                'id'        => 'files',
                'label'     => 'Attachments',
                'label_key' => 'col_files',
                'group'     => 'builtin',
                'enabled'   => grid_layout_enabled('files', $layout),
                'default'   => true,
            ];
            continue;
        }
        if (str_starts_with($id, 'custom:')) {
            $def = $custom[$id] ?? null;
            if ($def === null) {
                continue;
            }
            $columns[] = [
                'id'        => $id,
                'label'     => (string) $def['label'],
                'label_key' => null,
                'group'     => 'custom',
                'enabled'   => grid_layout_enabled($id, $layout),
                'default'   => (int) $def['show_in_grid'] === 1,
            ];
            continue;
        }
        if (!isset($defs[$id])) {
            continue;
        }
        $columns[] = [
            'id'        => $id,
            'label'     => (string) ($defs[$id]['label'] ?? $id),
            'label_key' => panel_column_label_key($id),
            'group'     => 'builtin',
            'enabled'   => grid_layout_enabled($id, $layout),
            'default'   => !empty($defs[$id]['grid']),
        ];
    }

    return [
        'columns' => $columns,
        'layout'  => [
            'order'   => array_values((array) $layout['order']),
            'enabled' => array_values((array) $layout['enabled']),
            'locked'  => (bool) $layout['locked'],
        ],
    ];
}

/** GET /settings/columns */
function panel_settings_columns_index(array $params = []): array
{
    panel_settings_user();
    return ['data' => panel_settings_columns_payload(db())];
}

/**
 * PUT /settings/columns — body `{"order": […], "enabled": […], "locked": bool}`.
 *
 * Omitted keys keep their stored value, so the tab can save the order without
 * resending the visibility list. `order` may name columns that are disabled:
 * the order is what the grid will use if the admin enables them later.
 */
function panel_settings_columns_update(array $params = []): array
{
    $user = panel_settings_writer();
    $pdo = db();
    $body = panel_settings_body();
    $before = grid_layout_get($pdo);

    $result = grid_layout_save($body, (string) $user['email'], $pdo);
    if (!$result['ok']) {
        throw new ApiError('validation_failed', 'The column layout could not be saved.', 422, $result['errors']);
    }

    $after = $result['layout'];
    $changes = [];
    if ($before['enabled'] !== $after['enabled']) {
        $changes['enabled'] = [
            implode(',', (array) $before['enabled']),
            implode(',', (array) $after['enabled']),
        ];
    }
    if ($before['order'] !== $after['order']) {
        $changes['order'] = [
            implode(',', (array) $before['order']),
            implode(',', (array) $after['order']),
        ];
    }
    if ((bool) $before['locked'] !== (bool) $after['locked']) {
        $changes['locked'] = [$before['locked'] ? '1' : '0', $after['locked'] ? '1' : '0'];
    }
    if ($changes !== []) {
        panel_settings_audit($pdo, $user, 'update', 'grid_layout', 'columns', 'Device grid columns', $changes);
    }

    return [
        'data' => panel_settings_columns_payload($pdo),
        'meta' => ['saved' => array_keys($changes)],
    ];
}

/** DELETE /settings/columns — back to the layout the code ships. */
function panel_settings_columns_delete(array $params = []): array
{
    $user = panel_settings_writer();
    $pdo = db();
    $before = grid_layout_get($pdo);

    settings_forget(GRID_LAYOUT_SETTING);
    $after = grid_layout_get($pdo);

    panel_settings_audit(
        $pdo,
        $user,
        'update',
        'grid_layout',
        'columns',
        'Device grid columns',
        ['layout' => [json_encode($before), json_encode($after)]],
        'Reset to the built-in column layout'
    );

    return ['data' => panel_settings_columns_payload($pdo), 'meta' => ['reset' => true]];
}

