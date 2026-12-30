import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { type MastodonRelationship, followCountChange } from "./account-list-model";

/**
 * The signed-in account's relationships to other accounts on the shown Mastodon connection, one per account id, for
 * every screen at once (Mastodon web's `state.relationships`): what the profile header, the account lists and the
 * notification rows show and what their follow buttons change. Another connection starts over.
 *
 * Reads are gathered: ids asked for in the same turn go in one request, and an id already read or on its way is not
 * asked again. A failed read is forgotten, so the next screen that wants it asks again; the screens show without it.
 * A follow or unfollow is one write per account at a time, and its answer, the server's relationship, replaces
 * what was there.
 */
@Service()
export class RelationshipStore {
  private readonly server = inject(MastodonServer);
  private readonly snackBar = inject(MatSnackBar);
  private readonly known = signal<ReadonlyMap<string, MastodonRelationship>>(new Map());
  /** Accounts with a follow or unfollow on its way. */
  readonly writing = signal<ReadonlySet<string>>(new Set());
  private readonly asked = new Set<string>();
  private queue: string[] = [];
  private loadedFor: number | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => this.settle(id));
    });
  }

  private settle(id: number | null): void {
    if (id === this.loadedFor) return;
    this.loadedFor = id;
    this.generation++;
    this.known.set(new Map());
    this.writing.set(new Set());
    this.asked.clear();
    this.answered.clear();
    this.queue = [];
  }

  /** The relationship as last read or answered; null until then. Reading it in a computed follows its changes. */
  get(accountId: string): MastodonRelationship | null {
    return this.known().get(accountId) ?? null;
  }

  /** Reads these accounts' relationships unless they are here or on their way, together with others asked this turn. */
  want(ids: readonly string[]): void {
    this.settle(this.server.connectionId());
    const fresh = ids.filter(id => !this.asked.has(id));
    if (!fresh.length) return;
    for (const id of fresh) this.asked.add(id);
    if (!this.queue.length) queueMicrotask(() => this.flush());
    this.queue.push(...fresh);
  }

  private flush(): void {
    const connectionId = this.server.connectionId(), ids = this.queue, generation = this.generation;
    this.queue = [];
    if (connectionId === null || !ids.length) return;
    void invoke<MastodonRelationship[]>("mastodon_relationships", {connectionId, ids}).then(found => {
      if (generation !== this.generation) return;
      // An account whose write answered meanwhile keeps that answer: it is newer than this read.
      this.put(found.filter(row => !this.writing().has(row.id) && !this.answered.has(row.id)));
    }, () => {
      if (generation === this.generation) for (const id of ids) this.asked.delete(id);
    });
  }

  private readonly listeners: ((accountId: string, change: 1 | -1) => void)[] = [];

  /** Told when a write's answer makes the signed-in account a follower of the account (1) or no longer one (-1). */
  onFollowChange(listener: (accountId: string, change: 1 | -1) => void): void {
    this.listeners.push(listener);
  }

  /** Accounts whose relationship came from a write since the last connection change. */
  private readonly answered = new Set<string>();

  private put(rows: readonly MastodonRelationship[]): void {
    if (!rows.length) return;
    this.known.update(known => new Map([...known, ...rows.map(row => [row.id, row] as const)]));
  }

  /** Follows the account (or asks to). Nothing is sent while another write for it is on its way. */
  follow(accountId: string, acct: string): void {
    this.write("mastodon_follow", accountId, `follow @${acct}`);
  }

  /** Unfollows the account, or withdraws the request it has not accepted. */
  unfollow(accountId: string, acct: string): void {
    this.write("mastodon_unfollow", accountId, `unfollow @${acct}`);
  }

  private write(command: "mastodon_follow" | "mastodon_unfollow", accountId: string, what: string): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || this.writing().has(accountId)) return;
    const generation = this.generation;
    this.writing.update(ids => new Set([...ids, accountId]));
    void invoke<MastodonRelationship>(command, {connectionId, id: accountId}).then(answer => {
      if (generation !== this.generation) return;
      const change = followCountChange(this.get(answer.id), answer);
      this.answered.add(answer.id);
      this.asked.add(answer.id);
      this.put([answer]);
      if (change !== 0) for (const listener of this.listeners) listener(answer.id, change);
    }, error => {
      if (generation !== this.generation) return;
      // Mastodon web's alert for a failed action; the button keeps the relationship it had.
      this.snackBar.open(`Could not ${what}. ${errorText(error, "this action")}`, "Dismiss", {duration: 8000});
    }).finally(() => {
      if (generation === this.generation) this.writing.update(ids => new Set([...ids].filter(id => id !== accountId)));
    });
  }
}
