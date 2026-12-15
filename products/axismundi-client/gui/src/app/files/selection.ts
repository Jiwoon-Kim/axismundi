/**
 * Selection in the open folder, as desktop file managers (Explorer, Finder) and Drive do it. `ids` is what
 * is selected; `lead` is the item the user last acted on (the details describe it, arrows move from it);
 * `anchor` is where a Shift range starts. `order` is the order the items are on screen.
 */
export type Selection = {ids: ReadonlySet<string>; anchor: string | null; lead: string | null};
export const NOTHING: Selection = {ids: new Set(), anchor: null, lead: null};

/**
 * A click. Plain: that item alone. Ctrl/Cmd (`toggle`): add or remove it, keeping the rest. Shift
 * (`range`): everything from the anchor to it, replacing the rest; with Ctrl/Cmd too, added to the rest.
 */
export function pick(selection: Selection, order: readonly string[], id: string, toggle: boolean, range: boolean): Selection {
  if (range) {
    const anchor = selection.anchor !== null && order.includes(selection.anchor) ? selection.anchor : id;
    const span = between(order, anchor, id);
    return {ids: new Set(toggle ? [...selection.ids, ...span] : span), anchor, lead: id};
  }
  if (toggle) {
    const ids = new Set(selection.ids);
    if (!ids.delete(id)) ids.add(id);
    return {ids, anchor: id, lead: id};
  }
  return {ids: new Set([id]), anchor: id, lead: id};
}

/**
 * An arrow, Home or End key: `by` items on from the lead (clamped to the ends), or to an end with
 * ±Infinity. With nothing to start from, Down starts at the first item and Up at the last. Shift
 * (`extend`) selects from the anchor to the new lead; without it the new lead is selected alone.
 */
export function step(selection: Selection, order: readonly string[], by: number, extend: boolean): Selection {
  if (!order.length) return selection;
  const at = selection.lead === null ? -1 : order.indexOf(selection.lead);
  const from = at < 0 ? (by > 0 ? -1 : order.length) : at;
  const index = Math.max(0, Math.min(order.length - 1, Number.isFinite(by) ? from + by : by > 0 ? order.length - 1 : 0));
  const id = order[index];
  return pick(selection, order, id, false, extend && at >= 0);
}

export function everything(order: readonly string[]): Selection {
  return {ids: new Set(order), anchor: order[0] ?? null, lead: order[0] ?? null};
}

function between(order: readonly string[], a: string, b: string): string[] {
  const i = order.indexOf(a), j = order.indexOf(b);
  if (i < 0 || j < 0) return [b];
  return order.slice(Math.min(i, j), Math.max(i, j) + 1);
}
