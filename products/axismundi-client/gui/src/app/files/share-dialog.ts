import { Component, computed, inject, signal } from "@angular/core";
import { FormField, form } from "@angular/forms/signals";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialogActions, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { type FileNode, type Owner, type People, type Person, readers, setFailure, sharePlan } from "./files-model";

export interface ShareDialogInput { connectionId: number; accountId: string; node: FileNode }

/**
 * Who can view a folder (RFC 9670 shareWith, draft-ietf-jmap-filenode-22 §6). Read access for
 * selected people only: no link sharing and no groups yet. Searching finds people; nothing changes
 * until Save, which sends one grant or withdrawal per person. Closes with true when anything changed.
 */
@Component({
  selector: "app-share-dialog",
  imports: [FormField, MatButton, MatIconButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatFormField, MatLabel,
    MatIcon, MatInput, MatProgressBar, MatTooltip],
  templateUrl: "./share-dialog.html",
  styleUrl: "./share-dialog.css",
})
export class ShareDialogComponent {
  protected readonly data: ShareDialogInput = inject(MAT_DIALOG_DATA);
  private readonly ref = inject(MatDialogRef<ShareDialogComponent, boolean>);

  private readonly current = readers(this.data.node);
  /** The people who will be able to view the folder after Save, in the order they were listed or added. */
  protected readonly wanted = signal<string[]>(this.current);
  /** Names by Principal id, from the folder's list and from searches. An id the directory does not return shows as itself. */
  protected readonly names = signal(new Map<string, string>());
  private readonly model = signal({text: ""});
  protected readonly fields = form(this.model);
  protected readonly found = signal<People | null>(null);
  protected readonly searching = signal(false);
  protected readonly saving = signal(false);
  protected readonly problems = signal<string[]>([]);
  protected readonly plan = computed(() => sharePlan(this.current, this.wanted()));
  protected readonly changed = computed(() => !!(this.plan().add.length || this.plan().remove.length));
  protected readonly name = (id: string) => this.names().get(id) ?? id;
  /**
   * Whose folder this is (principals:owner). Listed first as "Owner" and never added: the Principal that
   * owns the Account cannot be on its own access list (RFC 9670 shareWith), as Drive shows its owner.
   */
  protected readonly owner = signal<Owner | null>(null);

  constructor() {
    void invoke<Owner[]>("files_owners", {connectionId: this.data.connectionId}).then(owners => {
      const owner = owners.find(item => item.accountId === this.data.accountId) ?? null;
      this.owner.set(owner);
      if (owner?.name) this.remember([{id: owner.principalId, name: owner.name, type: "individual"}]);
    }, () => undefined);
    if (this.current.length) {
      void invoke<Person[]>("files_principals", {connectionId: this.data.connectionId, ids: this.current})
        .then(people => this.remember(people), () => undefined);
    }
  }

  private remember(people: readonly Person[]): void {
    this.names.update(names => new Map([...names, ...people.map(person => [person.id, person.name] as const)]));
  }

  protected async search(event: Event): Promise<void> {
    event.preventDefault();
    const text = this.model().text.trim();
    if (!text || this.searching()) return;
    this.searching.set(true);
    try {
      const found = await invoke<People>("files_people", {connectionId: this.data.connectionId, text});
      if (found.kind === "found") this.remember(found.people);
      this.found.set(found);
    } catch (error) {
      this.problems.set([String(error)]);
    } finally {
      this.searching.set(false);
    }
  }

  protected add(person: Person): void {
    this.wanted.update(ids => ids.includes(person.id) ? ids : [...ids, person.id]);
  }
  protected remove(id: string): void { this.wanted.update(ids => ids.filter(other => other !== id)); }

  /** One request per change, so each can fail alone; the dialog stays open on failure and says which. */
  protected async save(): Promise<void> {
    if (!this.changed() || this.saving()) return;
    this.saving.set(true);
    const {add, remove} = this.plan(), problems: string[] = [];
    for (const [principalId, read] of [...add.map(id => [id, true] as const), ...remove.map(id => [id, false] as const)]) {
      try {
        const response = await invoke<Record<string, unknown>>("files_mutate", {connectionId: this.data.connectionId, accountId: this.data.accountId,
          mutation: {kind: "share", nodeId: this.data.node.id, principalId, read}});
        const failed = (response["notUpdated"] as Record<string, {description?: string}> | undefined)?.[this.data.node.id];
        if (failed) problems.push(`${this.name(principalId)}: ${failed.description ?? setFailure(response, "notUpdated", this.data.node.id)}`);
      } catch (error) {
        problems.push(`${this.name(principalId)}: ${String(error)}`);
      }
    }
    this.saving.set(false);
    if (problems.length) { this.problems.set(problems); return; }
    this.ref.close(true);
  }

  protected cancel(): void { this.ref.close(false); }
}
