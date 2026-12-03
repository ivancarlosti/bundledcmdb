import { describe, expect, it } from 'vitest';

import { changeEntries, summarizeChanges } from './changes';

/**
 * The audit `changes` map is free-form JSON: one row with `{"Status": null}`
 * made `/app/logs` throw `Cannot read properties of null (reading '0')` while
 * React rendered, and the ErrorBoundary replaced the whole page. These cases are
 * the shapes that used to throw or print `undefined`.
 */
describe('changeEntries', () => {
  it('reads the pair the API publishes', () => {
    expect(changeEntries({ Status: ['In Use', 'In Stock'] })).toEqual([
      { field: 'Status', old: 'In Use', next: 'In Stock' },
    ]);
  });

  it('keeps a null side as "not recorded"', () => {
    expect(changeEntries({ SN: [null, 'SN-0007'] })).toEqual([{ field: 'SN', old: null, next: 'SN-0007' }]);
  });

  it('does not throw on a null map or a missing one', () => {
    expect(changeEntries(null)).toEqual([]);
    expect(changeEntries(undefined)).toEqual([]);
    expect(changeEntries('garbage')).toEqual([]);
    expect(changeEntries([])).toEqual([]);
  });

  it('does not throw on a field that is null', () => {
    expect(changeEntries({ Status: null })).toEqual([{ field: 'Status', old: null, next: null }]);
  });

  it('reads a lone value as the new side of the diff', () => {
    expect(changeEntries({ 'general.default_theme': 'dark' })).toEqual([
      { field: 'general.default_theme', old: null, next: 'dark' },
    ]);
  });

  it('stringifies numbers and keeps a falsy one', () => {
    // `0` is a value, not an absence: `?? '—'` used to be the only guard.
    expect(changeEntries({ HDsSpacesGB: [0, 512] })).toEqual([{ field: 'HDsSpacesGB', old: '0', next: '512' }]);
  });

  it('reads a list of another length as its first two items', () => {
    expect(changeEntries({ SN: ['only'] })).toEqual([{ field: 'SN', old: 'only', next: null }]);
  });

  it('skips a field that is not a diff at all', () => {
    expect(changeEntries({ PhysicalDisks: { number: 0 } })).toEqual([]);
  });

  it('keeps the server order of the fields', () => {
    expect(changeEntries({ email: [null, 'qa@example.com'], role: ['user', 'manager'] }).map((e) => e.field)).toEqual([
      'email',
      'role',
    ]);
  });
});

describe('summarizeChanges', () => {
  it('renders "field: old → new" like the column always showed', () => {
    expect(summarizeChanges({ Status: ['In Use', 'In Stock'] })).toBe('Status: In Use → In Stock');
  });

  it('marks a side that was not recorded', () => {
    expect(summarizeChanges({ Status: null })).toBe('Status: — → —');
    expect(summarizeChanges({ SN: [null, 'SN-0007'] })).toBe('SN: — → SN-0007');
  });

  it('joins several fields with a middle dot', () => {
    expect(summarizeChanges({ role: ['user', 'manager'], company: [null, 'Acme'] })).toBe(
      'role: user → manager · company: — → Acme',
    );
  });

  it('appends the note the action carries', () => {
    expect(summarizeChanges({}, 'Removed 2 event(s).')).toBe('Removed 2 event(s).');
    expect(summarizeChanges(null, 'Rotated the key')).toBe('Rotated the key');
  });

  it('has nothing to say about an empty row', () => {
    expect(summarizeChanges({}, null)).toBe('');
    expect(summarizeChanges(undefined, '')).toBe('');
  });
});
