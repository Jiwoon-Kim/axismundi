/** Where the reader was in a scrolled list of `[data-row]` elements: the row at the top and how far its top sat. */
export type Anchor = {id: string; offset: number};

/** The first row whose bottom is below the view's top, and how far its top is from the view's top. */
export function anchorIn(scroller: HTMLElement): Anchor | null {
  const top = scroller.getBoundingClientRect().top;
  for (const row of scroller.querySelectorAll<HTMLElement>("[data-row]")) {
    const box = row.getBoundingClientRect();
    if (box.bottom > top + 1) return {id: row.dataset["row"]!, offset: box.top - top};
  }
  return null;
}

/** Scrolls so the anchored row sits where it was; nothing when the row is not listed. */
export function restoreIn(scroller: HTMLElement, anchor: Anchor | null): void {
  // A page left before its render finished must not move anything.
  if (!anchor || !scroller.isConnected) return;
  const row = scroller.querySelector<HTMLElement>(`[data-row="${CSS.escape(anchor.id)}"]`);
  if (!row) return;
  scroller.scrollTop += row.getBoundingClientRect().top - scroller.getBoundingClientRect().top - anchor.offset;
}
