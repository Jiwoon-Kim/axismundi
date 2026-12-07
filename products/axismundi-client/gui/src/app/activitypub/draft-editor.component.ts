import { Component, computed, inject, input, linkedSignal, resource, signal } from "@angular/core";
import { Router, RouterLink } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { hostOf } from "./actor-list";
import { type CollectionResource, imageRequestAllowed, readStatus } from "./collection-resource";
import { editMember, parseDocument } from "./composer-model";
import { type ContentKeys, type DraftBlock, type KeyTerm, draftBlocks, termNote } from "./draft-blocks";
import { DraftPropertyBlockComponent } from "./draft-property-block.component";
import { ObjectCardComponent } from "./object-card.component";
import { ObjectDetailComponent } from "./object-detail.component";
import { type ObjectRow } from "./object-list";

const NEW_NOTE = `{
  "@context": "https://www.w3.org/ns/activitystreams",
  "type": "Note",
  "content": ""
}`;

/** Typing settles before the document is read again in Rust. */
const settle = async (abortSignal: AbortSignal) => {
  await new Promise(resolve => setTimeout(resolve, 250));
  if (abortSignal.aborted) throw new DOMException("Superseded", "AbortError");
};

/**
 * The full AS2 editor: one local Draft in its own route, opened from the Drafts list (the Quick Composer dialog opens
 * the same Draft). The JSON text is the document; everything else is a view of it.
 *
 * - List View: the editing blocks. A block is a screen unit that claims keys by meaning; Tree (later) shows the
 *   document's real structure.
 * - Visual: an editing form, not what a reader sees. It may show keys no browsing screen draws.
 * - Raw: the text itself, kept exactly as typed.
 * - Preview: the browsing renderers (single document, collection card), so what is previewed is what a reader gets.
 *
 * Every edit is made in place on the text (only that key changes; a new key is appended), so keys the client does
 * not know keep their value and position. Local work: no Actor or connection, nothing submitted from here.
 */
@Component({
  selector: "app-ap-draft-editor",
  imports: [RouterLink, MatButton, MatIconButton, MatButtonToggleGroup, MatButtonToggle, MatIcon, MatProgressBar,
    ActivitypubBodyComponent, ObjectCardComponent, ObjectDetailComponent, DraftPropertyBlockComponent],
  templateUrl: "./draft-editor.component.html",
  styleUrl: "./draft-editor.component.css",
})
export class DraftEditorComponent {
  /** The Draft's local key, from the route; "new" until the first save. */
  readonly key = input.required<string>();
  private readonly router = inject(Router);

  protected readonly stored = resource({
    params: () => this.key() === "new" ? undefined : this.key(),
    loader: ({params: key}) => invoke<CollectionResource>("read_ap_draft", {key, locales: navigator.languages}),
  });
  /** The stored text (a blank Note for a new Draft); null while it is read. */
  private readonly initial = computed(() => this.key() === "new" ? NEW_NOTE : this.stored.hasValue() ? this.stored.value().raw ?? "" : null);
  /** The text being edited. Starts from the stored Draft and is never rewritten by a preview. */
  protected readonly text = linkedSignal(() => this.initial());
  /** The text as last stored, to tell unsaved changes. */
  protected readonly saved = linkedSignal(() => this.initial());
  protected readonly dirty = computed(() => this.text() !== null && this.text() !== this.saved());
  /** Null while the text is not a JSON object: the text stays as typed; blocks, preview and save wait. */
  protected readonly valid = computed(() => { const text = this.text(); return text !== null && parseDocument(text) ? text : null; });
  protected readonly doc = computed(() => { const text = this.valid(); return text ? parseDocument(text) : null; });

  protected readonly canvas = signal<"visual" | "raw" | "preview">("visual");
  protected readonly presentation = signal<"single" | "card">("single");

  /** What each key means, read in Rust through the bundled contexts; the last answer stays while the text is broken. */
  private readonly termRequest = resource({
    params: () => this.valid() ?? undefined,
    loader: async ({params: raw, abortSignal}) => { await settle(abortSignal); return invoke<KeyTerm[]>("ap_draft_terms", {raw}); },
  });
  private readonly terms = linkedSignal<KeyTerm[] | undefined, KeyTerm[]>({
    source: () => this.termRequest.hasValue() ? this.termRequest.value() : undefined,
    computation: (value, previous) => value ?? previous?.value ?? [],
  });
  private readonly lastDoc = linkedSignal<Record<string, unknown> | null, Record<string, unknown> | null>({
    source: this.doc,
    computation: (doc, previous) => doc ?? previous?.value ?? null,
  });
  protected readonly blocks = computed(() => { const doc = this.lastDoc(); return doc ? draftBlocks(doc, this.terms()) : []; });
  protected readonly selectedId = signal<string | null>(null);
  protected readonly selected = computed(() => this.blocks().find(block => block.id === this.selectedId()) ?? null);
  protected readonly termNote = termNote;

  protected readonly preview = resource({
    params: () => this.canvas() === "preview" ? this.valid() ?? undefined : undefined,
    loader: async ({params: raw, abortSignal}) => {
      await settle(abortSignal);
      return invoke<CollectionResource>("preview_ap_draft", {raw, locales: navigator.languages});
    },
  });
  /** The last preview that read, kept while the text is broken so the preview does not go blank. */
  protected readonly shown = linkedSignal<CollectionResource | undefined, CollectionResource | undefined>({
    source: () => this.preview.hasValue() ? this.preview.value() : undefined,
    computation: (value, previous) => value ?? previous?.value,
  });
  protected readonly row = computed((): ObjectRow | null => {
    const item = this.shown()?.item;
    return item ? {id: item.id ?? "", host: hostOf(item.id ?? ""), view: item, state: "ready", status: null, deleted: null} : null;
  });
  protected readonly title = computed(() => {
    const name = this.doc()?.["name"];
    return typeof name === "string" && name ? name : this.key() === "new" ? "New draft" : `Draft ${this.key()}`;
  });
  protected readonly saving = signal(false);
  protected readonly saveError = signal<unknown>(null);
  protected readonly addError = signal("");
  protected readonly readStatus = readStatus;
  /** A Draft is not fetched through any connection: declared images only, loaded without credentials. */
  protected readonly allowImage = (url: string, declared: boolean) => imageRequestAllowed(url, "declared", () => declared);

  protected editRaw(value: string): void {
    this.text.set(value);
  }
  /** One key, in place. `undefined` removes it. */
  protected setKey(key: string, value: unknown): void {
    const text = this.valid();
    if (text !== null) this.text.set(editMember(text, key, value));
  }
  /** A Content field: its existing key, or the plain AS2 term when the document has none yet. */
  protected setContent(keys: ContentKeys, role: keyof ContentKeys, value: string): void {
    this.setKey(keys[role] ?? role, value);
  }
  protected contentValue(keys: ContentKeys, role: keyof ContentKeys): string {
    const key = keys[role];
    const value = key ? this.doc()?.[key] : null;
    return typeof value === "string" ? value : "";
  }
  protected valueOf(key: string): unknown {
    return this.lastDoc()?.[key];
  }
  protected addProperty(input: HTMLInputElement): void {
    const key = input.value.trim();
    if (!key || this.valid() === null) return;
    if (this.doc() && key in this.doc()!) { this.addError.set(`${key} is already in the document.`); return; }
    this.addError.set("");
    this.setKey(key, "");
    this.selectedId.set(`property:${key}`);
    input.value = "";
  }
  protected remove(block: DraftBlock): void {
    const keys = block.kind === "content" ? Object.values(block.keys).filter((key): key is string => !!key) : block.keys;
    for (const key of keys) this.setKey(key, undefined);
    this.selectedId.set(null);
  }
  protected async save(): Promise<void> {
    const raw = this.valid();
    if (!raw || this.saving()) return;
    this.saving.set(true);
    this.saveError.set(null);
    try {
      const row = await invoke<{key: string}>("save_ap_draft", {key: this.key() === "new" ? null : this.key(), raw});
      this.saved.set(raw);
      if (this.key() === "new") void this.router.navigate(["/activitypub/editor", row.key], {replaceUrl: true});
    } catch (error) {
      this.saveError.set(error);
    } finally {
      this.saving.set(false);
    }
  }
}
