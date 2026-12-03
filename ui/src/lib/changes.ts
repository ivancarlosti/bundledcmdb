/**
 * One audit row's `changes` map, read defensively.
 *
 * The API publishes `{field: [old, new]}` (`lib/asset_events.php`
 * `asset_events_change_pairs()`), but the column is free-form JSON and the SPA
 * is the last stop before the screen: a row written by an older release, an
 * import or a hand-run `UPDATE` can still hold `{"Status": null}`, a bare scalar
 * or a nested object. Reading `pair[0]` off such a value threw
 * `Cannot read properties of null (reading '0')` inside render, which the route
 * ErrorBoundary turns into "Something went wrong!" — one bad field hid the whole
 * log.
 *
 * So the two screens that render a diff (Logs, device history) go through these
 * helpers instead of destructuring the tuple themselves. Nothing here throws:
 *
 *  - `[old, new]` → the pair, each side stringified (`100` → `"100"`, `0` is
 *    kept — it is a value, not an absence), and a list of another length is read
 *    as its first two items (`["only"]` → `only → —`);
 *  - a lone value → `[null, value]`, because recording only the result is what
 *    a one-sided diff means, and it reads as `— → value`;
 *  - a nested object is not a diff and is skipped rather than printed as
 *    `[object Object]`.
 */

/** One side of a change: the stored text, or `null` when it was not recorded. */
export type ChangeSide = string | null;

/** One field of a diff, ready to render. */
export type ChangeEntry = { field: string; old: ChangeSide; next: ChangeSide };

/** Shown where a side was not recorded (`LogsPage` and the device history). */
export const CHANGE_PLACEHOLDER = '—';

/** A stored value as text; `null` when it cannot be printed as one. */
function changeText(value: unknown): ChangeSide {
  if (value === null || value === undefined) {
    return null;
  }
  if (typeof value === 'string') {
    return value;
  }
  if (typeof value === 'number' || typeof value === 'boolean') {
    return String(value);
  }
  return null;
}

/** One stored field value as `[old, new]`, or `null` when it is not a diff. */
function changePair(value: unknown): [ChangeSide, ChangeSide] | null {
  if (Array.isArray(value)) {
    // A list of another length is not a pair; its first two items still are the
    // best reading available (`["only"]` → `only → —`).
    return [changeText(value[0]), changeText(value[1])];
  }
  if (value === null || typeof value !== 'object') {
    return [null, changeText(value)];
  }
  return null;
}

/**
 * The rows of a `changes` map, in the order the server sent them.
 *
 * Accepts `unknown` on purpose: the value comes off the wire, so the type says
 * what is expected while the code has to cope with what arrives.
 */
export function changeEntries(changes: unknown): ChangeEntry[] {
  if (changes === null || typeof changes !== 'object' || Array.isArray(changes)) {
    return [];
  }
  const entries: ChangeEntry[] = [];
  for (const [field, value] of Object.entries(changes as Record<string, unknown>)) {
    const pair = changePair(value);
    if (pair !== null) {
      entries.push({ field, old: pair[0], next: pair[1] });
    }
  }
  return entries;
}

/**
 * One-line summary of an audit row: `field: old → new` per changed field, then
 * the note when the action carries one (a rotation, a purge).
 */
export function summarizeChanges(changes: unknown, note?: string | null): string {
  const parts = changeEntries(changes).map(
    (entry) => `${entry.field}: ${entry.old ?? CHANGE_PLACEHOLDER} → ${entry.next ?? CHANGE_PLACEHOLDER}`,
  );
  if (note !== null && note !== undefined && note !== '') {
    parts.push(note);
  }
  return parts.join(' · ');
}
