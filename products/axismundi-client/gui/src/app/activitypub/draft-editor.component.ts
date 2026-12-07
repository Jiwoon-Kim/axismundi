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
import { parseDocument } from "./composer-model";
import { ObjectCardComponent } from "./object-card.component";
import { ObjectDetailComponent } from "./object-detail.component";
import { type ObjectRow } from "./object-list";

const NEW_NOTE = `{
  "@context": "https://www.w3.org/ns/activitystreams",
  "type": "Note",
  "content": ""
}`;

/**
 * The full AS2 editor: one local Draft in its own route, opened from the Drafts list (the Quick Composer dialog opens
 * the same Draft). The JSON text is the document; every other mode is a projection of it, and Visual reuses the
 * browsing renderers (single document and collection card) rather than a preview-only layout. Local work: no Actor
 * or connection is needed, nothing is submitted from here, and a preview never rewrites the text.
 *
 * First slice: Raw and Visual. Tree and Block editing join later and must keep properties they do not know.
 */
@Component({
  selector: "app-ap-draft-editor",
  imports: [RouterLink, MatButton, MatIconButton, MatButtonToggleGroup, MatButtonToggle, MatIcon, MatProgressBar,
    ActivitypubBodyComponent, ObjectCardComponent, ObjectDetailComponent],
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
  /** Null while the text is not a JSON object: the text stays as typed; preview and save wait. */
  protected readonly valid = computed(() => { const text = this.text(); return text !== null && parseDocument(text) ? text : null; });

  protected readonly preview = resource({
    params: () => this.valid() ?? undefined,
    loader: async ({params: raw, abortSignal}) => {
      // Typing settles before the document is read again.
      await new Promise(resolve => setTimeout(resolve, 250));
      if (abortSignal.aborted) throw new DOMException("Superseded", "AbortError");
      return invoke<CollectionResource>("preview_ap_draft", {raw, locales: navigator.languages});
    },
  });
  /** The last preview that read, kept while the text is broken so the Visual side does not go blank. */
  protected readonly shown = linkedSignal<CollectionResource | undefined, CollectionResource | undefined>({
    source: () => this.preview.hasValue() ? this.preview.value() : undefined,
    computation: (value, previous) => value ?? previous?.value,
  });
  protected readonly visual = signal<"single" | "card">("single");
  protected readonly row = computed((): ObjectRow | null => {
    const item = this.shown()?.item;
    return item ? {id: item.id ?? "", host: hostOf(item.id ?? ""), view: item, state: "ready", status: null, deleted: null} : null;
  });
  protected readonly saving = signal(false);
  protected readonly saveError = signal<unknown>(null);
  protected readonly readStatus = readStatus;
  /** A Draft is not fetched through any connection: declared images only, loaded without credentials. */
  protected readonly allowImage = (url: string, declared: boolean) => imageRequestAllowed(url, "declared", () => declared);

  protected edit(value: string): void {
    this.text.set(value);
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
