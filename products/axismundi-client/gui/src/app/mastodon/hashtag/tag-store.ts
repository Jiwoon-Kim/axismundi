import { Service, effect, inject, signal, untracked } from "@angular/core";
import { MatSnackBar } from "@angular/material/snack-bar";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { type MastodonHashtag, type MastodonHashtagPage, afterFollow, tagKey } from "./hashtag-model";

/** What is known of one tag: the server's answer, or that reading it failed. */
export type TagState = {tag: MastodonHashtag | null; failed: boolean};

/**
 * Hashtags on the shown Mastodon connection, as Mastodon web's tag state and followed-tags list hold them: each tag
 * as the server last answered it (read when a menu or a hashtag column opens), the tags the account follows, and
 * the follows and unfollows on their way. Another connection starts over. Nothing is changed before the server
 * answers: a button shows the tag as it was until then, and a failed write leaves it so.
 */
@Service()
export class TagStore {
  private readonly server = inject(MastodonServer);
  private readonly snackBar = inject(MatSnackBar);
  private readonly states = signal<ReadonlyMap<string, TagState>>(new Map());
  /** The followed tags, the first page as Mastodon web's navigation reads it. */
  readonly followed = signal<MastodonHashtag[]>([]);
  readonly writing = signal<ReadonlySet<string>>(new Set());
  private followedFor: number | null = null;
  private stale = true;
  /** Counts list reads; an answer is used only if no later read or unfollow came after it was asked. */
  private listSeq = 0;
  private listInFlight = false;
  /** Per tag, counts reads and writes; a read answer is used only if nothing was asked for the tag after it. */
  private readonly seq = new Map<string, number>();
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
    this.states.set(new Map());
    this.followed.set([]);
    this.writing.set(new Set());
    this.followedFor = null;
    this.stale = true;
    this.listSeq++;
    this.listInFlight = false;
    this.seq.clear();
  }

  private bump(key: string): number {
    const next = (this.seq.get(key) ?? 0) + 1;
    this.seq.set(key, next);
    return next;
  }

  state(name: string): TagState | null {
    return this.states().get(tagKey(name)) ?? null;
  }

  isWriting(name: string): boolean {
    return this.writing().has(tagKey(name));
  }

  /** Reads the tag again; what was known shows meanwhile. */
  read(name: string): void {
    const connectionId = this.server.connectionId(), key = tagKey(name);
    if (connectionId === null || !key) return;
    const generation = this.generation, asked = this.bump(key);
    // A follow or unfollow started after this read was asked makes its answer old.
    const current = () => generation === this.generation && this.seq.get(key) === asked;
    void invoke<MastodonHashtag>("mastodon_tag", {connectionId, name}).then(tag => {
      if (current()) this.put(key, {tag, failed: false});
    }, () => {
      if (current() && !this.state(name)?.tag) this.put(key, {tag: null, failed: true});
    });
  }

  /** The followed tags, when they are not here or a follow has made them stale. */
  loadFollowed(): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || (!this.stale && this.followedFor === connectionId)) return;
    this.stale = false;
    this.followedFor = connectionId;
    const generation = this.generation, asked = ++this.listSeq;
    const current = () => generation === this.generation && this.listSeq === asked;
    this.listInFlight = true;
    void invoke<MastodonHashtagPage>("mastodon_followed_tags", {connectionId, maxId: null}).then(page => {
      if (current()) this.followed.set(page.items);
    }, () => {
      // Mastodon web leaves the section out until a read succeeds; the next follow or reopen asks again.
      if (current()) this.stale = true;
    }).finally(() => { if (current()) this.listInFlight = false; });
  }

  follow(name: string, follow: boolean): void {
    const connectionId = this.server.connectionId(), key = tagKey(name);
    if (connectionId === null || !key || this.writing().has(key)) return;
    const generation = this.generation;
    this.bump(key);
    this.writing.update(keys => new Set([...keys, key]));
    void invoke<MastodonHashtag>("mastodon_tag_follow", {connectionId, name, follow}).then(tag => {
      if (generation !== this.generation) return;
      this.bump(key);
      this.put(key, {tag, failed: false});
      this.followed.update(list => afterFollow(list, tag));
      // A follow reads the list again, as Mastodon web does. An unfollow during a read makes that read's answer
      // old (it may still hold the tag): it is dropped and the list read again.
      if (tag.following || this.listInFlight) { this.stale = true; this.listSeq++; this.loadFollowed(); }
    }, error => {
      if (generation !== this.generation) return;
      this.snackBar.open(`Could not ${follow ? "follow" : "unfollow"} #${name}. ${errorText(error, "this action")}`, "Dismiss", {duration: 8000});
    }).finally(() => {
      if (generation === this.generation) this.writing.update(keys => new Set([...keys].filter(k => k !== key)));
    });
  }

  private put(key: string, state: TagState): void {
    this.states.update(states => new Map(states).set(key, state));
  }
}
