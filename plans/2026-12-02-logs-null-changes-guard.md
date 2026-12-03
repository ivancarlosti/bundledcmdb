# Guard the audit-log `changes` map against non-pair values

## Context

`/app/logs` blanked out with `TypeError: Cannot read properties of null (reading '0')`.

The crash is one line of the Logs screen:

```ts
// ui/src/features/logs/LogsPage.tsx:59-64
function rowDetails(row: LogRow): string {
  const parts: string[] = [];
  for (const [field, pair] of Object.entries(row.changes ?? {})) {
    const old = pair[0] ?? '—';   // ← `pair` is null
    const next = pair[1] ?? '—';
```

`row.changes ?? {}` guards the *map*; nothing guards the *values*. Every value is
assumed to be `[old, new]`, so a row whose stored JSON is `{"Status": null}`
(e.g. a hand-written row, an import, an older release) makes `pair` null and
`pair[0]` throws. The throw happens during render, so the route ErrorBoundary
replaces the whole page — one bad historical row hides the entire log.

Where the bad shape comes from: `asset_events.changes` is free-form JSON
(`lib/asset_events.php:185`) and the serializer only validates the top level:

```php
// lib/asset_events.php:269-283
$decoded = json_decode((string) ($row['changes'] ?? ''), true);
'changes' => is_array($decoded) ? $decoded : [],   // map guarded, values not
```

Both TypeScript types (`LogRow.changes`, `DeviceEvent.changes`) declare
`Record<string, [string | null, string | null]>`, but nothing enforces it — not
the writer and not the reader.

The same assumption is duplicated in the device history
(`ui/src/features/devices/DeviceDetailPage.tsx:488-490`): `Object.keys(event.changes)`
throws on a `null` map and the destructuring `([column, [old, new]])` throws on a
non-iterable value.

## Goal

- One malformed field can never blank `/app/logs` (or the device history): the
  row renders, the unusable field is skipped or shown as `— → value`.
- The API publishes what its own types promise: `changes` is an object of
  `field → [old, new]` (strings or null).
- Regression coverage: a vitest unit test for the pure helper, a PHP check for
  the normaliser, and a Playwright spec that renders a `{"Status": null}` row.

## Steps

1. **Reproduce.** Insert one row with `changes = '{"Status":null}'` in the dev
   database, log in with `/auth/dev-login`, load `/app/logs`, capture the console
   `TypeError`. Confirms the diagnosis before any edit.
2. **Backend normalisation** (`lib/asset_events.php`): add
   `asset_events_change_pairs()` + `asset_event_text()` and use them in
   `asset_events_decode_rows()`. A 2-element list becomes a pair, a lone scalar
   becomes `[null, value]`, anything else (nested object, wrong length, both
   sides null) is dropped. Fixes rows already stored, for both screens.
3. **Frontend guard** (`ui/src/lib/changes.ts`, new): `changeEntries(changes:
   unknown)` and `summarizeChanges(changes, note)` that never throw; `LogsPage`
   uses the summary, `DeviceDetailPage` maps the entries.
4. **Tests**: `ui/src/lib/changes.test.ts` (vitest), `asset_events_decode_rows`
   checks in `bin/test-panel-api.php`, `logRows` option + spec in
   `ui/e2e/fixtures.ts` / `ui/e2e/logs.spec.ts`.
5. **Docs**: one line in `docs/frontend.md` (the panel-endpoint table owns
   `GET /panel-api/v1/logs`; `docs/api.md` documents the public v1 API) and a
   note on the two `changes` types pointing at the defensive reader.
6. **Verify**: `php bin/test-panel-api.php`, `cd ui && npx vitest run`,
   `npx playwright test e2e/logs.spec.ts`, `./bin/check-ui.sh`, then
   `docker compose -f docker/docker-compose-bundle.yml up -d --build` (the
   bundle is baked into the image, `Dockerfile:44`) and reload `/app/logs` with
   the injected row still in place.

## Risks

- The normaliser changes the published payload for malformed rows only; a row
  written by `asset_event_diff()` is byte-identical before and after.
- A client-side guard can hide bad data: mitigated by showing a lone scalar as
  the new value (`— → x`, which is what it means) instead of dropping it.
- `public/app/` must be rebuilt for the container to serve the fix — forgetting
  it makes the fix look broken in Docker while the dev server is fine.
- Untouched: retention, purge, filters, page shape.

## Outcome

Reproduced first, on the running bundle: `INSERT` of
`{"Status":null}` → `GET /panel-api/v1/logs?q=repro-null` published
`"changes":{"Status":null}` and `/app/logs` rendered "Something went wrong!"
with `TypeError: Cannot read properties of null (reading '0')` at the minified
`rowDetails`. After the change the same row is published as `"changes":[]`, the
screen renders it (`—` in the details cell) with an empty console, and the device
history of `/app/devices/1` does the same with a `{"Status":null}` event. The
injected rows were deleted; `asset_events` is back to its 18 seed rows.

Gates: `./bin/check-ui.sh --no-install --e2e` → typecheck, lint, format, 163
vitest, build, 69 Playwright passed; `php bin/test-panel-api.php` → 557 passed,
1 failed only on `inventory_items` (table missing from this dev database, not
related to this change); `bin/test-api-users.php` 46/46 and
`bin/test-collector.php` 96/96; `php bin/check-i18n.php` passed; the bundle image
was rebuilt twice and `docker compose ... up -d` serves the verified bundle.

Adjacent: `ui/package-lock.json` bumps `cross-spawn` 7.0.6 → 7.1.2 (dev-only,
via `eslint`), which `npm audit` now reports as 0 vulnerabilities (Dependabot
alert #4, critical).

