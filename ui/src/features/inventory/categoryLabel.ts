/**
 * Display label of an inventory category.
 *
 * `inventory_items.category` stores the *name* — the value the API, the exports
 * and `?category=` carry — so the name is what a form submits and what a filter
 * compares. What the reader sees is the catalogue label of a shipped default
 * (`inventory_categories.label_key`, e.g. `category_system_operating_system`) or
 * the name itself when the row has no key (an admin typed or renamed it, and
 * their text wins in every language).
 *
 * `defaultValue` matters: `t()` answers with the key when the catalogue does not
 * know it, which would put `category_asset_printer` on screen.
 */

import type { TFunction } from 'i18next';

import type { InventoryKind } from './api';

/** One entry of `/meta.inventoryCategories`. */
export type CategoryEntry = { kind: InventoryKind; name: string; label_key: string | null };

/**
 * Stored name → label, for the categories of one kind.
 *
 * A name missing from the map (a legacy value on an item, a filter carried in the
 * URL after the row was deleted) is printed as stored.
 */
export function categoryLabelMap(
  entries: readonly CategoryEntry[],
  kind: InventoryKind,
  t: TFunction,
): Map<string, string> {
  const labels = new Map<string, string>();
  for (const entry of entries) {
    if (entry.kind !== kind) {
      continue;
    }
    labels.set(entry.name, entry.label_key === null ? entry.name : t(entry.label_key, { defaultValue: entry.name }));
  }
  return labels;
}

/** Label of one stored name; the stored name itself when it has no label. */
export function categoryLabel(labels: ReadonlyMap<string, string>, name: string): string {
  return labels.get(name) ?? name;
}
