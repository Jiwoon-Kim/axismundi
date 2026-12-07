import { Component, computed, input, linkedSignal, output } from "@angular/core";
import { type KeyTerm, termNote } from "./draft-blocks";

/**
 * The generic block: one key and its JSON value, for any key no dedicated block claims, known or not. The value is
 * edited as JSON text; a valid value is written back at once, an invalid one stays in the box with a note and the
 * document keeps its last valid value. What the writer typed is kept while it still means the same value, so a
 * round trip through the document never reformats it under the cursor.
 */
@Component({
  selector: "app-ap-draft-property-block",
  template: `
    <div class="head"><code class="key">{{ key() }}</code><span class="note" [class.unknown]="term()?.status === 'undefined' || !term()">{{ note() }}</span></div>
    <textarea class="value" spellcheck="false" [attr.aria-label]="'Value of ' + key()" [value]="text()"
      [rows]="rows()" (input)="edit($any($event.target).value)"></textarea>
    @if (invalid()) { <p class="note unknown" role="alert">Not valid JSON. The document keeps the last valid value.</p> }`,
  styles: `
    :host { display: grid; gap: 6px; }
    .head { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
    .key { font: 500 13px/1.4 ui-monospace, "Cascadia Code", Consolas, monospace; }
    .note { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); overflow-wrap: anywhere; margin: 0; }
    .note.unknown { color: var(--mat-sys-tertiary); }
    .value { box-sizing: border-box; inline-size: 100%; resize: vertical; padding: 8px; border: 1px solid var(--mat-sys-outline-variant);
      border-radius: var(--mat-sys-corner-small); background: var(--mat-sys-surface-container-low); color: var(--mat-sys-on-surface);
      font: 13px/1.5 ui-monospace, "Cascadia Code", Consolas, monospace; }
    .value:focus-visible { outline: 2px solid var(--mat-sys-primary); outline-offset: -1px; }`,
})
export class DraftPropertyBlockComponent {
  readonly key = input.required<string>();
  readonly value = input.required<unknown>();
  readonly term = input<KeyTerm | null>(null);
  readonly changed = output<unknown>();

  protected readonly note = computed(() => termNote(this.term()));
  protected readonly text = linkedSignal<unknown, string>({
    source: this.value,
    computation: (value, previous) => {
      if (previous && sameJson(previous.value, value)) return previous.value;
      return JSON.stringify(value, null, 2) ?? "null";
    },
  });
  protected readonly invalid = computed(() => parse(this.text()) === INVALID);
  protected readonly rows = computed(() => Math.min(12, Math.max(1, this.text().split("\n").length)));

  protected edit(text: string): void {
    this.text.set(text);
    const value = parse(text);
    if (value !== INVALID) this.changed.emit(value);
  }
}

const INVALID = Symbol("invalid");
function parse(text: string): unknown {
  try { return JSON.parse(text); } catch { return INVALID; }
}
function sameJson(text: string, value: unknown): boolean {
  const parsed = parse(text);
  return parsed !== INVALID && JSON.stringify(parsed) === JSON.stringify(value);
}
