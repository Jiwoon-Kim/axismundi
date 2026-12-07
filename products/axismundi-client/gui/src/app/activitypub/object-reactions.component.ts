import { Component, computed, input, linkedSignal, output, resource, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MatButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { type CollectionRef, type ItemView } from "./actor-list";
import { type CollectionResource } from "./collection-resource";
import { type LikeState, collectionLabel, likeLabel, likePressed } from "./like-state";
import { cardKind } from "./object-card";

export type CardCollection = {role: "replies" | "likes" | "shares"; ref: CollectionRef};

/**
 * An Object's reactions, the same on a card and on its own page: "12 replies · 20 likes · 3 shares" are text buttons
 * that open those collections (never a write), and "Like / Liked" is the acting Actor's own reaction. They stay apart
 * because they come from different places: the button follows the Actor's server ledger, the count is the Object's
 * `likes.totalItems` as its server says, re-read after this Like or Unlike and never incremented here (a remote server
 * may count it later, or not at all).
 */
@Component({
  selector: "app-ap-object-reactions",
  imports: [MatButton, MatIcon],
  templateUrl: "./object-reactions.component.html",
  styleUrl: "./object-reactions.component.css",
})
export class ObjectReactionsComponent {
  readonly view = input.required<ItemView>();
  /** Null where nothing is read through a connection (a local fixture, a draft preview): no Like button. */
  readonly connectionId = input<number | null>(null);
  /** The acting Actor; null draws no Like button. */
  readonly actorId = input<string | null>(null);
  readonly openCollection = output<CardCollection>();

  /** replies · likes · shares, in that order, for the ones the Object names. */
  protected readonly counters = computed(() => {
    const view = this.view();
    const total = this.likesTotal();
    const entries: [CardCollection["role"], CollectionRef | null | undefined][] = [
      ["replies", view.replies], ["likes", view.likes], ["shares", view.shares]];
    return entries.flatMap(([role, ref]) => {
      if (!ref) return [];
      const shown = role === "likes" && total !== null ? {...ref, totalItems: total} : ref;
      return [{role, ref: shown, label: collectionLabel(role, shown.totalItems ?? null)}];
    });
  });
  /** What a Like names: an Object, not an Activity (one with an `object`) or an Actor. */
  private readonly likeTarget = computed(() => {
    const connectionId = this.connectionId(), actorId = this.actorId(), view = this.view();
    return connectionId !== null && actorId && !view.object && cardKind(view) !== "actor"
      ? {connectionId, actorId, objectId: view.id} : undefined;
  });
  private readonly likeRecord = resource({
    params: () => this.likeTarget(),
    loader: ({params}) => invoke<LikeState>("ap_like_state", params),
  });
  /** The answer of the last Like or Unlike here, until another Object or Actor is shown. */
  private readonly likeAnswer = linkedSignal({source: this.likeTarget, computation: (): LikeState | null => null});
  protected readonly like = computed(() => this.likeTarget()
    ? this.likeAnswer() ?? (this.likeRecord.hasValue() ? this.likeRecord.value() : null) : null);
  protected readonly liking = signal(false);
  protected readonly likeError = linkedSignal({source: this.likeTarget, computation: (): string | null => null});
  /** `likes.totalItems` read again after this Like or Unlike took effect. */
  private readonly likesTotal = linkedSignal({source: this.view, computation: (): number | null => null});
  protected readonly pressed = computed(() => likePressed(this.like()));
  protected readonly likeText = computed(() => likeLabel(this.like()));
  protected readonly likeOffered = computed(() => !!this.likeTarget());
  protected readonly shown = computed(() => this.counters().length > 0 || this.likeOffered());

  protected async toggleLike(): Promise<void> {
    const target = this.likeTarget();
    if (!target || this.liking()) return;
    this.liking.set(true);
    this.likeError.set(null);
    try {
      const state = await invoke<LikeState>("ap_like", {...target, undo: this.pressed()});
      this.likeAnswer.set(state);
      if (state.state === "liked" || state.state === "unliked") await this.rereadLikes(target);
    } catch (error) {
      this.likeError.set(String(error));
    } finally {
      this.liking.set(false);
    }
  }

  /** The server's count replaces the shown one; it is never incremented here. */
  private async rereadLikes(target: {connectionId: number; actorId: string}): Promise<void> {
    const id = this.view().likes?.id;
    if (!id) return;
    try {
      const likes = await invoke<CollectionResource>("collection_resource", {connectionId: target.connectionId, actorId: target.actorId,
        objectId: id, locales: navigator.languages, fresh: true});
      const total = likes.collection?.totalItems ?? null;
      if (total !== null) this.likesTotal.set(total);
    } catch { /* the count stays as it was read */ }
  }
}
