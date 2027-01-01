import { Service, computed, inject, signal } from "@angular/core";
import { MatDialog } from "@angular/material/dialog";
import { MatSnackBar } from "@angular/material/snack-bar";
import { invoke } from "@tauri-apps/api/core";
import { firstValueFrom } from "rxjs";
import { ConnectionService } from "../../connection.service";
import { type Confirm, ConfirmDialog } from "../../mastodon/confirm-dialog";
import { MisskeyServer } from "../misskey-server";
import type { MisskeyNote } from "../notes/note-model";
import { type ReactionEvent, WRITE_REACTIONS, readUnicodeList, replayed } from "./reaction-model";

type DistributiveOmit<T, K extends PropertyKey> = T extends unknown ? Omit<T, K> : never;

/**
 * This account's reactions on the shown Misskey API connection: adding, changing and taking them off as Misskey web
 * does (MkReactionsViewer.reaction.vue, use-note.ts), and applying them to every copy of the note on screen.
 *
 * Reading a note's reactions needs nothing more than reading the note. Writing needs `write:reactions`, one of the
 * permissions a connection asks for by default; a read-only or older connection is offered the permissions update.
 */
@Service()
export class MisskeyReacting {
  private readonly server = inject(MisskeyServer);
  private readonly connections = inject(ConnectionService);
  private readonly dialogs = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly events = signal<readonly ReactionEvent[]>([]);
  private readonly firstShown = new WeakMap<object, number>();
  private seq = 0;
  /** Notes with a request on its way: their buttons wait. */
  readonly busy = signal<ReadonlySet<string>>(new Set());
  /** Misskey's list of Unicode emoji, for which chips can be used; empty until read. */
  readonly unicode = signal<ReadonlySet<string>>(new Set());
  readonly approved = computed(() => this.server.summary()?.me.permissions.includes(WRITE_REACTIONS) ?? false);

  constructor() {
    readUnicodeList().then(list => this.unicode.set(list), () => { /* Unicode chips stay unusable. */ });
  }

  /** The note as this account's reactions since it was first shown left it. */
  view<T extends MisskeyNote>(note: T): T {
    const events = this.events();
    if (!this.firstShown.has(note)) this.firstShown.set(note, this.seq);
    return replayed(note, events, this.firstShown.get(note)!, this.server.connectionId());
  }

  /** The picker or a chip without a reaction of this account's: adds it (reactAreYouSure is off by default). */
  async react(note: MisskeyNote, reaction: string): Promise<void> {
    const connectionId = this.server.connectionId();
    await this.run(connectionId, note, async () => {
      await invoke("misskey_react", {connectionId, noteId: note.id, reaction});
      this.emit(connectionId!, note.id, {kind: "reacted", reaction});
    });
  }

  /** The footer's minus: takes it off without asking, as use-note's undoReact. */
  async unreact(note: MisskeyNote): Promise<void> {
    const current = note.myReaction, connectionId = this.server.connectionId();
    if (!current) return;
    await this.run(connectionId, note, async () => {
      await invoke("misskey_unreact", {connectionId, noteId: note.id});
      this.emit(connectionId!, note.id, {kind: "unreacted", reaction: current});
    });
  }

  /** A chip with this account's reaction on the note: confirms, then takes it off, or changes it to this one. */
  async toggle(note: MisskeyNote, reaction: string): Promise<void> {
    const current = note.myReaction;
    if (!current) return this.react(note, reaction);
    // The connection clicked on, held through the question: another one shown meanwhile is not written to.
    const connectionId = this.server.connectionId();
    const change = current !== reaction;
    if (!await this.confirm({title: change ? "Really change your reaction?" : "Really delete your reaction?", message: "", button: "OK"})) return;
    await this.run(connectionId, note, async () => {
      await invoke("misskey_unreact", {connectionId, noteId: note.id});
      this.emit(connectionId!, note.id, {kind: "unreacted", reaction: current});
      if (change) {
        await invoke("misskey_react", {connectionId, noteId: note.id, reaction});
        this.emit(connectionId!, note.id, {kind: "reacted", reaction});
      }
    });
  }

  /**
   * Writes on the connection clicked on, only while it is still the one shown (after any question or approval).
   * Afterwards, even when a step failed, the note is read again and what the server stored replaces what was
   * assumed; if it cannot be read, what was assumed stays.
   */
  private async run(connectionId: number | null, note: MisskeyNote, write: () => Promise<void>): Promise<void> {
    const shown = () => this.server.connectionId() === connectionId;
    // Still the connection clicked on before asking anything of it (another may be shown after a question).
    if (connectionId === null || this.busy().has(note.id) || !shown()) return;
    if (!await this.allowed(connectionId) || !shown()) return;
    this.busy.update(set => new Set([...set, note.id]));
    try {
      await write();
    } catch (error) {
      this.snackBar.open(String(error), "Dismiss", {duration: 8000});
    } finally {
      try {
        const stored = await invoke<MisskeyNote>("misskey_note", {connectionId, noteId: note.id});
        this.emit(connectionId, note.id, {kind: "read", state: {reactions: stored.reactions, reactionEmojis: stored.reactionEmojis,
          reactionCount: stored.reactionCount, myReaction: stored.myReaction}});
      } catch { /* What was assumed stays until the note is read again. */ }
      this.busy.update(set => new Set([...set].filter(id => id !== note.id)));
    }
  }

  /**
   * A connection made read-only, or before reactions were a default, lacks `write:reactions`: the person is offered
   * the one update that asks for every default it lacks (as Connections does), not a question for this feature.
   */
  private async allowed(connectionId: number): Promise<boolean> {
    if (this.approved()) return true;
    const yes = await this.confirm({
      title: "Update this connection's permissions?",
      message: "Reactions need write:reactions, which this connection was not approved for. Misskey opens in the browser "
        + "to approve the permissions this app asks for by default, with the ones the connection already has. "
        + "If you do not approve, the connection keeps reading as it does now.",
      button: "Open browser",
    });
    if (!yes || this.server.connectionId() !== connectionId) return false;
    // MiAuth has no refusal and no way to withdraw the request: this ends the app's wait, not the browser's page.
    const waiting = this.snackBar.open("Waiting for approval in the browser. If you will not approve, close that tab too.", "Stop waiting");
    waiting.onAction().subscribe(() => this.connections.cancelBrowserSignIn());
    const error = await this.connections.updateMisskeyPermissions(connectionId);
    waiting.dismiss();
    if (error && error !== "cancelled") this.snackBar.open(error, "Dismiss", {duration: 10000});
    return !error && this.approved();
  }

  private emit(connectionId: number, noteId: string, event: DistributiveOmit<ReactionEvent, "seq" | "connectionId" | "noteId">): void {
    this.seq++;
    this.events.update(events => [...events, {...event, seq: this.seq, connectionId, noteId} as ReactionEvent]);
  }

  private confirm(data: Confirm): Promise<boolean> {
    const ref = this.dialogs.open<ConfirmDialog, Confirm, boolean>(ConfirmDialog, {data, width: "28rem", maxWidth: "calc(100vw - 2rem)"});
    return firstValueFrom(ref.afterClosed()).then(yes => yes === true);
  }
}
