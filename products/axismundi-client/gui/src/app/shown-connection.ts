// Which connection the app shows after a reload (F5) or a restart. The connections live in Rust and survive a reload
// of the window; the choice of which one is shown lived only in the page, so a reload showed the first one (owner,
// 2026-11-30: kimjiwoon96 became the Stalwart admin on F5). Angular-free so `node --test` checks it.

export const SHOWN_KEY = "axismundi.connection.shown";

/**
 * What is remembered: the saved sign-in's key, stable across restarts; and the run's connection id, which only
 * names the same connection while the app process lives — kept for a sign-in that is not saved, gone on restart.
 */
export interface ShownConnection {key: string | null; id: number}

interface Candidate {id: number; saved_key: string | null}

export function readShown(raw: string | null): ShownConnection | null {
  try {
    const value = JSON.parse(raw ?? "null") as Partial<ShownConnection> | null;
    if (!value || !Number.isInteger(value.id)) return null;
    return {key: typeof value.key === "string" ? value.key : null, id: value.id!};
  } catch { return null; }
}

export function shownFor(connection: Candidate): ShownConnection {
  return {key: connection.saved_key, id: connection.id};
}

/**
 * The remembered connection among those signed in, or null. A saved one is found by its key only; an unsaved one by
 * id only, and only when that connection is unsaved too — after a restart the same id names another connection.
 */
export function findShown<T extends Candidate>(connections: readonly T[], shown: ShownConnection | null): T | null {
  if (!shown) return null;
  if (shown.key) return connections.find(item => item.saved_key === shown.key) ?? null;
  return connections.find(item => item.id === shown.id && item.saved_key === null) ?? null;
}
