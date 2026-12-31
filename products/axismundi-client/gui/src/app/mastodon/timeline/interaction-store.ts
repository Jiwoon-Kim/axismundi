import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { type Answered, type Asked, interacted, withAnswer } from "./interaction-model";
import type { MastodonStatus } from "./timeline-model";

/** When each status object (and those inside it: a boost's post, a quote) was asked for. */
const readAt = new WeakMap<object, number>();

/**
 * Dates the statuses a read brings by when it was asked for, so that an answer of a like or boost can tell an older
 * copy from a newer one. Wraps every read of statuses on this route.
 */
export function readStatuses<T>(read: Promise<T>): Promise<T> {
  const started = performance.now();
  return read.then(value => { date(value, started, 0); return value; });
}

function date(value: unknown, at: number, depth: number): void {
  if (depth > 8 || value === null || typeof value !== "object") return;
  if (Array.isArray(value)) { for (const item of value) date(item, at, depth + 1); return; }
  if ("favouritesCount" in value && "reblogsCount" in value) readAt.set(value, at);
  for (const inner of Object.values(value)) if (inner !== null && typeof inner === "object") date(inner, at, depth + 1);
}

/**
 * The signed-in account's likes and boosts on the shown Mastodon connection, one entry per status id, for every screen
 * at once (Mastodon web keeps one `state.statuses`): the same post in Home, a thread, a profile, Liked Posts or a
 * notification shows the same state, and a change made on one shows on the others. Another connection starts over.
 *
 * As Mastodon web: pressing turns the flag at once and sends; the server's answer, the status as it now is, replaces
 * that action's flag and count (a like's answer touches only the like, a boost's only the boost); a refusal turns
 * the flag back and says why. As Mastodon web, whose every read replaces its copy, a read of the post begun after an
 * answer came shows as read (a refresh brings what changed elsewhere), while a copy read earlier, even one that
 * arrives late, keeps the answer. Reads are dated by `readStatuses`. NON-STANDARD: while one like (or boost) of a
 * post is on its way, another press of the same button waits for it instead of sending a second write.
 */
@Service()
export class InteractionStore {
  private readonly server = inject(MastodonServer);
  private readonly snackBar = inject(MatSnackBar);
  private readonly answered = signal<ReadonlyMap<string, Answered>>(new Map());
  private readonly asked = signal<ReadonlyMap<string, Asked>>(new Map());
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
    this.answered.set(new Map());
    this.asked.set(new Map());
  }

  /** The status with this account's likes and boosts as last answered or asked. Reading it in a computed follows them. */
  apply(status: MastodonStatus): MastodonStatus {
    return interacted(status, this.answered().get(status.id), this.asked().get(status.id), readAt.get(status));
  }

  /** A like or unlike of this status is on its way. */
  liking(id: string): boolean {
    return this.asked().get(id)?.favourited !== undefined;
  }

  /** A boost or unboost of this status is on its way. */
  boosting(id: string): boolean {
    return this.asked().get(id)?.reblogged !== undefined;
  }

  /** Likes the status, or takes the like back, from what it shows now. */
  toggleLike(status: MastodonStatus): void {
    const on = !this.apply(status).favourited;
    this.write(status.id, "favourited", on, "mastodon_favourite", {}, on ? "like this post" : "remove the like");
  }

  /** Boosts the status with its own visibility, or takes the boost back, from what it shows now. */
  toggleBoost(status: MastodonStatus): void {
    const on = !this.apply(status).reblogged;
    this.write(status.id, "reblogged", on, "mastodon_reblog", on ? {visibility: status.visibility} : {},
      on ? "boost this post" : "remove the boost");
  }

  private write(id: string, flag: "favourited" | "reblogged", on: boolean, command: string, extra: Record<string, unknown>,
    what: string): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || this.asked().get(id)?.[flag] !== undefined) return;
    const generation = this.generation;
    this.ask(id, flag, on);
    void invoke<MastodonStatus>(command, {connectionId, id, on, ...extra}).then(answer => {
      if (generation !== this.generation) return;
      const at = performance.now();
      this.answered.update(map => new Map([...map, [id, withAnswer(map.get(id), flag, answer, at)]]));
    }, error => {
      if (generation !== this.generation) return;
      // Mastodon web's alert for a failed action; the flag turns back to what it was.
      this.snackBar.open(`Could not ${what}. ${errorText(error, "this action")}`, "Dismiss", {duration: 8000});
    }).finally(() => {
      if (generation === this.generation) this.ask(id, flag, undefined);
    });
  }

  private ask(id: string, flag: "favourited" | "reblogged", value: boolean | undefined): void {
    this.asked.update(map => {
      const next = new Map(map);
      const entry: Asked = {...next.get(id)};
      if (value === undefined) delete entry[flag];
      else entry[flag] = value;
      if (Object.keys(entry).length) next.set(id, entry);
      else next.delete(id);
      return next;
    });
  }
}
