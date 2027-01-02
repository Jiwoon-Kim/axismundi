import { type Signal, effect, signal } from "@angular/core";
import { nextExpiry } from "./filter-model";
import type { MastodonStatus } from "./timeline-model";

/** setTimeout's longest wait (2^31 - 1 ms); a later expiry is waited for in steps. */
const LONGEST = 2_147_483_647;

/**
 * The time a card judges its filters at: read once, then moved on when one of the status's filters expires, so a
 * warning or a blur lifts on an open screen (nextExpiry). Call in an injection context.
 */
export function filterClock(row: () => MastodonStatus | null): Signal<number> {
  const now = signal(Date.now());
  effect(onCleanup => {
    const shown = row(), next = shown && nextExpiry(shown, now());
    if (next === null) return;
    const timer = setTimeout(() => now.set(Date.now()), Math.min(next - now() + 1, LONGEST));
    onCleanup(() => clearTimeout(timer));
  });
  return now.asReadonly();
}
