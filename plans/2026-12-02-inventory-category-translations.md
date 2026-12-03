# Translatable inventory category defaults + "Re-add default categories"

## Context

The shipped Assets/Systems category vocabulary (`Display`, `Printer`, `Operating
system`, …) is seeded by migrations `2026_11_26_0026` and `2026_11_27_0027` into
`inventory_categories` as plain English text. `inventory_items.category` stores
the same string (no id, no FK), so every screen renders the stored value
verbatim: the item form, the grid filter and column, the detail page and
Settings → Categories. Nothing in the catalogue (`public/lang/*.php`) can
translate those names, and a second language sees English taxonomy inside an
otherwise translated UI.

Two things are needed:

1. the shipped names should follow the reader's locale, without changing what is
   stored on the item (the value travels in URLs, exports, the API and the audit
   log);
2. a way to bring back a default that an admin deleted — and to re-attach the
   translation to a default that still carries its original name — without
   touching any item.

## Goal

- Shipped categories are displayed in the reader's language; admin-created
  categories are displayed exactly as typed.
- `inventory_items.category`, the API, exports and `?category=` URLs keep the
  canonical English name, so nothing migrates and no item moves.
- `POST /settings/categories/defaults` re-adds missing defaults and restores the
  translation of untouched ones; it never deletes, never renames an existing row
  and never rewrites `inventory_items`.
- Every gate stays green: `bin/check-i18n.php`, `bin/test-panel-api.php`,
  `./bin/check-ui.sh --e2e`.

## Steps

1. **Schema** — `2026_12_02_0028_inventory_category_label_keys` in
   `lib/migrate.php`: add `inventory_categories.label_key VARCHAR(64) NULL`
   (guarded by `db_column_exists`), backfill the shipped names with
   `category_<kind>_<snake_name>` (English name only, so a renamed row is left
   alone). Mirror the column, the seed keys and the ledger row in
   `sql/schema.sql`.
2. **Model** — `lib/inventory.php`: carry `label_key` through
   `inventory_categories()` / `inventory_category_get()`; a create leaves it
   `NULL`; a rename clears it (the admin's text is the label now); new
   `inventory_category_defaults()` (the runtime list) and
   `inventory_categories_restore_defaults()` (insert-missing + relabel +
   canonical order, inside one transaction).
3. **API** — `/settings/categories` rows gain `label_key`;
   `POST /settings/categories/defaults` (admin-only, idempotent) answers the
   refreshed payload with `meta {added, relabelled, reordered}` and audits one
   `category` event. `/meta` publishes `{kind, name, label_key}` so the SPA can
   resolve labels without the settings endpoint (managers cannot read it).
4. **Catalogue** — `category_*` keys (20) and the five `set_category_defaults_*`
   strings in `en-US`, `pt-BR`, `es-MX`, `fr-FR`, `zh-CN`, `hi-IN`, `ar-SA`.
   Register `category_` as a dynamic family in `bin/check-i18n.php` and add it to
   the inventory family gate in `ui/src/i18n/coverage.test.ts`.
5. **SPA** — `categoryLabel.ts` helper (map + fallback), `ChoiceField` gains an
   optional `labels` prop (the submitted value stays the stored name), the grid
   filter/cell and the detail page render the label, CategoriesTab shows the
   label with the stored name in muted text, pre-fills the stored name on rename
   and offers the "Re-add default categories" button (confirm → mutate → toast
   with the counts).
6. **Docs** — `docs/inventory.md` (label vs. stored value, rename drops the key,
   restore action), `docs/settings.md` (payload field + endpoint + the two
   `409`s), `docs/frontend.md` (CategoriesTab bullet).
7. **Tests** — panel API assertions (seeded row has a key, created row has none,
   rename clears it, restore is idempotent and never touches items, `403` for a
   non-superadmin), a unit test for the label helper, and a Playwright spec for
   the button.

## Risks

- Pressing the button after renaming a default adds the original name back as an
  extra row (the same additive behaviour `0027` already documents). It never
  deletes or rewrites items, but it is a visible duplicate of the renamed label.
- A default renamed before `0028` keeps its custom name and is not translated;
  that is intended ("my text wins") and documented.
- A fresh `sql/schema.sql` import must seed the keys too, or a reinstall falls
  back to English while a migrated installation does not.
- `label_key` looks unreferenced to `check-i18n` without the dynamic family, and
  the SPA family gate would silently pass; both are step 4.
- A database that has not run `0028` gets `409 schema_outdated` from the restore
  endpoint instead of a half-applied feature; the rest of the tab keeps working.
