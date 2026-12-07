import { Component, computed, input, linkedSignal, output, resource, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { DatePipe } from "@angular/common";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { ApImageComponent } from "./ap-image.component";
import { ObjectAddressingComponent, ObjectChoicesComponent, ObjectFactsComponent } from "./object-properties.component";
import { type CollectionRef } from "./actor-list";
import { type CollectionResource, displayImages, imageRequestAllowed } from "./collection-resource";
import { type LikeState, likeLabel, likePressed } from "./like-state";
import { CLAMP_AT, type ObjectRow, attachmentsOf, objectKind, tagGroups, textMode } from "./object-list";
import { cardKind, contentMedia } from "./object-card";

export type AuthorLabel = {name: string; handle: string | null; icon: string | null; initial: string};
export type CardCollection = {role: "replies" | "likes" | "shares"; ref: CollectionRef};

/**
 * One Object as a card. A card is a list row, not the Object: long bodies clamp, an omitted body says so, and Open reads
 * the Object by id. The body follows the Object's standard AS2 type (Note, Article, Event, Question, Place, Image,
 * Video, Audio, Document, an Actor); an unknown type keeps the text body and its type chip. With an acting Actor it
 * carries a Like button (no vote yet), kept apart from the Likes count: the button is this client's record of its own
 * Like, the count is the Object's `likes.totalItems` as the server last said. Nothing is hidden behind a content warning yet: how `summary` and `sensitive` gate a card is undecided, and
 * extension terms (`sensitive`, `votersCount`) wait for their context to be supported.
 */
@Component({
  selector: "app-ap-object-card",
  imports: [MatButton, MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, ActivitypubBodyComponent, ApImageComponent, DatePipe,
    ObjectFactsComponent, ObjectChoicesComponent, ObjectAddressingComponent],
  templateUrl: "./object-card.component.html",
  styleUrl: "./object-card.component.css",
})
export class ObjectCardComponent {
  readonly row = input.required<ObjectRow>();
  /** Null for a card drawn from a local fixture: nothing is loaded through a connection. */
  readonly connectionId = input<number | null>(null);
  /** The acting Actor, for the Like button; null draws no button. */
  readonly actorId = input<string | null>(null);
  readonly authorLabel = input<(id: string) => AuthorLabel>(id => ({name: id, handle: null, icon: null, initial: "?"}));
  readonly open = output<{id: string; raw: boolean}>();
  readonly openActor = output<string>();
  readonly openCollection = output<CardCollection>();

  protected readonly objectKind = objectKind;
  protected readonly textMode = textMode;
  protected readonly kind = computed(() => { const view = this.row().view; return view ? cardKind(view) : "note"; });
  protected readonly attachments = computed(() => attachmentsOf(this.row().view));
  protected readonly media = computed(() => contentMedia(this.row().view));
  protected readonly tags = computed(() => tagGroups(this.row().view));
  /** `image` on any Object; `icon` stays with the author line (an Actor's) and is not drawn here. */
  protected readonly pictures = computed(() => displayImages(this.row().view?.mediaRefs ?? []).filter(image => image.role === "image")
    .filter(image => this.allowImage(image.url, true)));
  protected readonly expanded = linkedSignal({source: this.row, computation: () => false});
  /** Clamp by the text a reader sees, not by markup: a few hashtag links must not make a short post "long". */
  protected readonly long = computed(() => {
    const view = this.row().view;
    if (!view) return false;
    const text = view.contentMediaType === "text/html"
      ? new DOMParser().parseFromString(view.content ?? "", "text/html").body.textContent ?? ""
      : view.content ?? "";
    return text.length > CLAMP_AT;
  });
  /** replies · likes · shares, in that order, for the ones the Object names. */
  protected readonly counters = computed(() => {
    const view = this.row().view;
    const entries: [CardCollection["role"], string, string, CollectionRef | null | undefined][] = [
      ["replies", "Replies", "chat_bubble", view?.replies], ["likes", "Likes", "favorite", view?.likes],
      ["shares", "Shares", "repeat", view?.shares]];
    const total = this.likesTotal();
    return entries.flatMap(([role, label, icon, ref]) => ref
      ? [{role, label, icon, ref: role === "likes" && total !== null ? {...ref, totalItems: total} : ref}] : []);
  });
  /** What a Like names: an Object, not an Activity (one with an `object`), an Actor or a deleted card. */
  private readonly likeTarget = computed(() => {
    const connectionId = this.connectionId(), actorId = this.actorId(), row = this.row(), view = row.view;
    return connectionId !== null && actorId && view && row.state === "ready" && !view.object && this.kind() !== "actor"
      ? {connectionId, actorId, objectId: view.id} : undefined;
  });
  private readonly likeRecord = resource({
    params: () => this.likeTarget(),
    loader: ({params}) => invoke<LikeState>("ap_like_state", params),
  });
  /** The answer of this card's last Like or Unlike, until the card shows another Object or Actor. */
  private readonly likeAnswer = linkedSignal({source: this.likeTarget, computation: (): LikeState | null => null});
  protected readonly like = computed(() => this.likeTarget()
    ? this.likeAnswer() ?? (this.likeRecord.hasValue() ? this.likeRecord.value() : null) : null);
  protected readonly liking = signal(false);
  protected readonly likeError = linkedSignal({source: this.likeTarget, computation: (): string | null => null});
  /** `likes.totalItems` read again after this card's own Like or Unlike took effect. */
  private readonly likesTotal = linkedSignal({source: this.row, computation: (): number | null => null});
  protected readonly pressed = computed(() => likePressed(this.like()));
  protected readonly likeText = computed(() => likeLabel(this.like()));
  protected readonly likeOffered = computed(() => !!this.likeTarget());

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
    const id = this.row().view?.likes?.id;
    if (!id) return;
    try {
      const likes = await invoke<CollectionResource>("collection_resource", {connectionId: target.connectionId, actorId: target.actorId,
        objectId: id, locales: navigator.languages});
      const total = likes.collection?.totalItems ?? null;
      if (total !== null) this.likesTotal.set(total);
    } catch { /* the count stays as it was read */ }
  }

  protected readonly allowImage = (url: string, declared: boolean) => imageRequestAllowed(url, "declared", () => declared);

  protected readonly cardDate = computed((): {value: string; label: string} | null => {
    const row = this.row();
    if (row.deleted) return {value: row.deleted, label: "Deleted"};
    if (row.view?.updated) return {value: row.view.updated, label: "Updated"};
    return row.view?.published ? {value: row.view.published, label: "Published"} : null;
  });
  /** Width / height as CSS aspect-ratio, so the placeholder already has the image's shape. */
  protected ratio(item: {width: number | null; height: number | null}): string | null {
    return item.width && item.height ? `${item.width} / ${item.height}` : null;
  }
  /** Hashtag and other web links open in the system browser, as body links do. */
  protected external(href: string | null): void {
    const url = href ? URL.parse(href) : null;
    if (url && (url.protocol === "https:" || url.protocol === "http:")) void openUrl(url.href).catch(() => {});
  }
}
