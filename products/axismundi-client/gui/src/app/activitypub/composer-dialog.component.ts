import { Component, computed, inject, resource, signal } from "@angular/core";
import { JsonPipe } from "@angular/common";
import { FormField, form } from "@angular/forms/signals";
import { MatButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialogActions, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { invoke } from "@tauri-apps/api/core";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { displayImages, readStatus, type CollectionResource, type Mention } from "./collection-resource";
import { appendMember, editMember, insertMention, isHtmlBody, parseDocument, publicAudience, setRecipients, treeRows } from "./composer-model";

type Target = {connectionId: number; actorId: string};
export type ComposerInput = {target?: Target; actorIds: string[]; key?: string; raw?: string};
type Outcome = {state: "draft" | "submitting" | "unknown"} | {state: "failed"; status: number}
  | {state: "accepted"; location: string | null};
type Submission = {actorId: string | null; outcome: Outcome};
type Mode = "write" | "json" | "tree" | "preview";
const newNote = '{\n  "@context": "https://www.w3.org/ns/activitystreams",\n  "type": "Note",\n  "mediaType": "text/plain",\n  "content": ""\n}';

@Component({
  selector: "app-ap-composer",
  imports: [FormField, JsonPipe, MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, ActivitypubBodyComponent],
  templateUrl: "./composer-dialog.component.html",
  styleUrl: "./composer-dialog.component.css",
})
export class ComposerDialogComponent {
  protected readonly data: ComposerInput = inject(MAT_DIALOG_DATA);
  protected readonly dialog = inject<MatDialogRef<ComposerDialogComponent, string | undefined>>(MatDialogRef);
  protected readonly mode = signal<Mode>(parseDocument(this.data.raw ?? newNote) ? "write" : "json");
  private readonly model = signal({raw: this.data.raw ?? newNote});
  protected readonly fields = form(this.model);
  protected readonly key = signal(this.data.key);
  protected readonly document = computed(() => parseDocument(this.model().raw));
  protected readonly rows = computed(() => this.document() ? treeRows(this.document()) : []);
  protected readonly body = computed(() => {
    const content = this.document()?.["content"];
    return typeof content === "string" ? content : "";
  });
  protected readonly canEditBody = computed(() => {
    const doc = this.document();
    return doc?.["type"] === "Note" && !this.htmlBody() && (!Object.hasOwn(doc, "content") || typeof doc["content"] === "string");
  });
  protected readonly htmlBody = computed(() => isHtmlBody(this.document()));
  protected readonly canPublish = computed(() => {
    const doc = this.document();
    return doc?.["type"] === "Note" || doc?.["type"] === "Create" &&
      typeof doc["object"] === "object" && doc["object"] !== null && "type" in doc["object"] && doc["object"].type === "Note";
  });
  private readonly status = signal<Submission | null>(this.data.key ? null : {actorId: null, outcome: {state: "draft"}});
  private readonly resolvedMention = signal<Mention | null>(null);
  protected readonly busy = signal<"saving" | "submitting" | null>(null);
  protected readonly error = signal("");
  protected readonly outcome = computed<Outcome | null>(() => this.busy() === "submitting"
    ? {state: "submitting"} : this.status()?.outcome ?? null);
  protected readonly locked = computed(() => !["draft", "failed"].includes(this.status()?.outcome.state ?? ""));
  protected readonly targetMatches = computed(() => !!this.data.target &&
    (!this.status()?.actorId || this.status()?.actorId === this.data.target.actorId));
  protected readonly recipients = computed(() => (["to", "cc"] as const).map(property => ({property, value: this.document()?.[property]})));
  protected readonly hasOtherAddressing = computed(() => ["audience", "bto", "bcc"].some(key => {
    const value = this.document()?.[key];
    return value != null && (!Array.isArray(value) || value.length > 0);
  }));
  protected readonly recipientActor = resource({
    params: () => this.data.target,
    loader: ({params}) => invoke<CollectionResource>("collection_resource", params),
  });
  protected readonly followers = computed(() => this.recipientActor.hasValue() ? this.recipientActor.value().view.followers : null);
  protected readonly preview = resource({
    params: () => this.mode() === "preview" && this.document() ? this.model().raw : undefined,
    loader: ({params: raw}) => invoke<CollectionResource>("preview_ap_draft", {raw, locales: navigator.languages}),
  });
  protected readonly readback = signal<CollectionResource | null>(null);
  protected readonly readError = signal("");
  protected readonly reading = signal(false);
  protected readonly displayImages = displayImages;
  protected readonly readStatus = readStatus;
  protected readonly blockImage = () => false;
  protected readonly mentionSearch = signal<{start: number; end: number; query: string} | null>(null);
  protected readonly actorOptions = resource({
    params: () => this.mentionSearch() && this.data.target ? this.data.target : undefined,
    loader: async ({params}) => (await Promise.all(this.data.actorIds.map(async actorId => {
      try {
        const {view} = await invoke<CollectionResource>("collection_resource", {
          connectionId: params.connectionId, actorId, locales: navigator.languages,
        });
        const label = view.preferredUsername || view.name;
        return label ? {href: actorId, name: "@" + label} : null;
      } catch { return null; }
    }))).filter(option => option !== null),
  });
  protected readonly options = computed(() => {
    const query = this.mentionSearch()?.query.toLowerCase();
    const resolved = this.resolvedMention();
    if (resolved && this.mentionSearch()?.query === resolved.href) return [resolved];
    return query === undefined || !this.actorOptions.hasValue() ? []
      : this.actorOptions.value().filter(option => option.name.slice(1).toLowerCase().includes(query)).slice(0, 8);
  });
  protected readonly mentionUri = computed(() => {
    const query = this.mentionSearch()?.query;
    const uri = query ? URL.parse(query) : null;
    return uri && ["https:", "http:"].includes(uri.protocol) && !uri.username && !uri.password ? query : undefined;
  });

  constructor() {
    if (this.data.key) void this.loadStatus(this.data.key);
  }

  private async loadStatus(key: string): Promise<void> {
    try { this.status.set(await invoke<Submission>("ap_draft_submission", {key})); }
    catch (error) { this.error.set(readStatus(error)); }
  }

  protected updateBody(input: HTMLTextAreaElement): void {
    if (!this.canEditBody() || this.locked() || this.busy()) return;
    this.model.update(({raw}) => ({raw: editMember(raw, "content", input.value)}));
    this.findMention(input);
  }

  protected findMention(input: HTMLTextAreaElement): void {
    const end = input.selectionStart;
    const match = /(?:^|\s)@([^\s@]*)$/u.exec(input.value.slice(0, end));
    this.mentionSearch.set(match ? {start: end - match[1].length - 1, end, query: match[1]} : null);
  }

  protected chooseMention(mention: Mention, input: HTMLTextAreaElement): void {
    const cursor = this.mentionSearch();
    if (!cursor || !this.canEditBody() || this.locked() || this.busy()) return;
    this.model.update(({raw}) => ({raw: insertMention(raw, this.body(), cursor.start, cursor.end, mention)}));
    this.mentionSearch.set(null);
    input.value = this.body();
    input.focus();
    input.setSelectionRange(cursor.start + mention.name.length + 1, cursor.start + mention.name.length + 1);
  }

  protected async resolveMention(objectId: string): Promise<void> {
    const target = this.data.target;
    if (!target || this.locked() || this.busy()) return;
    this.error.set("");
    try {
      const {view} = await invoke<CollectionResource>("collection_resource", {...target, objectId, locales: navigator.languages});
      const host = new URL(objectId).host;
      const own = this.data.actorIds.some(id => URL.parse(id)?.origin === URL.parse(objectId)?.origin);
      const name = view.preferredUsername
        ? "@" + view.preferredUsername + (own ? "" : "@" + host)
        : view.name && "@" + view.name;
      if (!view.isActor || !name) throw Error("The resource did not provide an Actor label.");
      this.resolvedMention.set({href: objectId, name});
    } catch (error) { this.error.set(readStatus(error)); }
  }

  protected addRecipient(property: "to" | "cc", input: HTMLInputElement): void {
    const value = input.value.trim();
    const uri = URL.parse(value);
    if (!uri || !["http:", "https:"].includes(uri.protocol) || uri.username || uri.password) {
      this.error.set("Enter an absolute HTTP(S) recipient URI.");
      return;
    }
    this.model.update(({raw}) => ({raw: appendMember(raw, property, value)}));
    this.error.set("");
    input.value = "";
  }

  protected applyRecipients(preset: "public" | "followers" | "none"): void {
    if (!this.document() || this.locked() || this.busy()) return;
    const recipient = preset === "public" ? publicAudience : preset === "followers" ? this.followers() : null;
    if (preset === "followers" && !recipient) return;
    this.model.update(({raw}) => ({raw: setRecipients(raw, recipient)}));
  }

  private async persist(): Promise<string> {
    const row = await invoke<{key: string}>("save_ap_draft", {key: this.key() ?? null, raw: this.model().raw});
    this.key.set(row.key);
    return row.key;
  }

  protected async save(): Promise<void> {
    if (this.busy() || this.locked()) return;
    this.busy.set("saving");
    this.error.set("");
    try { await this.persist(); }
    catch (error) { this.error.set(readStatus(error)); }
    finally { this.busy.set(null); }
  }

  protected async submit(): Promise<void> {
    const target = this.data.target;
    if (!target || !this.targetMatches() || this.locked() || this.busy() || !this.canPublish()) return;
    this.busy.set("submitting");
    this.error.set("");
    let key: string | undefined;
    try {
      key = await this.persist();
      const outcome = await invoke<Outcome>("submit_ap_draft", {...target, key});
      this.status.set({actorId: target.actorId, outcome});
      if (outcome.state === "accepted" && outcome.location) await this.read(outcome.location);
    } catch (error) {
      if (key) {
        this.status.set(null);
        await this.loadStatus(key);
      }
      this.error.set(readStatus(error));
    } finally { this.busy.set(null); }
  }

  protected async read(objectId: string): Promise<void> {
    if (!this.data.target || !this.targetMatches() || this.reading()) return;
    this.reading.set(true);
    this.readError.set("");
    try {
      this.readback.set(await invoke<CollectionResource>("collection_resource", {
        ...this.data.target, objectId, locales: navigator.languages,
      }));
    } catch (error) { this.readError.set(readStatus(error)); }
    finally { this.reading.set(false); }
  }

  protected async checkOutbox(): Promise<void> {
    if (!this.data.target || !this.targetMatches()) return;
    try {
      const {view} = await invoke<CollectionResource>("collection_resource", this.data.target);
      const id = view.collections.find(([kind]) => kind === "outbox")?.[1];
      if (!id) throw Error("The Actor did not advertise an outbox.");
      await this.read(id);
    } catch (error) { this.readError.set(readStatus(error)); }
  }
}
