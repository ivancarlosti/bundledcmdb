import { describe, expect, it } from 'vitest';

import { categoryLabel, categoryLabelMap, type CategoryEntry } from './categoryLabel';

/** A `t` that only knows the keys in `known`, like i18next without a fallback. */
function translator(known: Record<string, string>) {
  return ((key: string, options?: { defaultValue?: string }) =>
    known[key] ?? options?.defaultValue ?? key) as unknown as Parameters<typeof categoryLabelMap>[2];
}

const entries: CategoryEntry[] = [
  { kind: 'asset', name: 'Printer', label_key: 'category_asset_printer' },
  { kind: 'asset', name: 'Mi impresora', label_key: null },
  { kind: 'system', name: 'Operating system', label_key: 'category_system_operating_system' },
];

describe('categoryLabelMap', () => {
  it('translates a shipped default and keeps its stored name as the key', () => {
    const labels = categoryLabelMap(entries, 'asset', translator({ category_asset_printer: 'Impresora' }));

    expect(labels.get('Printer')).toBe('Impresora');
    expect([...labels.keys()]).toEqual(['Printer', 'Mi impresora']);
  });

  it('shows a category without a key exactly as typed', () => {
    const labels = categoryLabelMap(entries, 'asset', translator({ category_asset_printer: 'Impresora' }));

    expect(labels.get('Mi impresora')).toBe('Mi impresora');
  });

  it('never offers the categories of the other kind', () => {
    const labels = categoryLabelMap(entries, 'asset', translator({}));

    expect(labels.has('Operating system')).toBe(false);
  });

  it('falls back to the stored name when the catalogue lacks the key', () => {
    // A locale that only falls back is fine; a key that leaked to the screen is
    // not, so `defaultValue` wins over i18next's key echo.
    const labels = categoryLabelMap(entries, 'system', translator({}));

    expect(labels.get('Operating system')).toBe('Operating system');
  });
});

describe('categoryLabel', () => {
  it('prints a value the registry does not offer as stored', () => {
    const labels = new Map([['Printer', 'Impresora']]);

    expect(categoryLabel(labels, 'Printer')).toBe('Impresora');
    expect(categoryLabel(labels, 'Legacy name')).toBe('Legacy name');
  });
});
