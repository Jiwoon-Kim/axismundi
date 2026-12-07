import { Component, computed, input, linkedSignal, output } from "@angular/core";
import { DatePipe } from "@angular/common";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { ApImageComponent } from "./ap-image.component";
import { type CollectionRef, type ItemView } from "./actor-list";
import { displayImages, imageRequestAllowed } from "./collection-resource";
import { CLAMP_AT, PUBLIC, type ObjectRow, attachmentsOf, objectKind, tagGroups, textMode } from "./object-list";
import { cardKind, clock, contentMedia, coordinates, questionChoices } from "./object-card";

export type AuthorLabel = {name: string; handle: string | null; icon: string | null; initial: string};
export type CardCollection = {role: "replies" | "likes" | "shares"; ref: CollectionRef};

/**
 * One Object as a card. A card is a list row, not the Object: long bodies clamp, an omitted body says so, and Open reads
 * the Object by id. The body follows the Object's standard AS2 type (Note, Article, Event, Question, Place, Image,
 * Video, Audio, Document, an Actor); an unknown type keeps the text body and its type chip. Read only: no Like, no
 * vote. Nothing is hidden behind a content warning yet: how `summary` and `sensitive` gate a card is undecided, and
 * extension terms (`sensitive`, `votersCount`) wait for their context to be supported.
 */
@Component({
  selector: "app-ap-object-card",
  imports: [MatButton, MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, ActivitypubBodyComponent, ApImageComponent, DatePipe],
  templateUrl: "./object-card.component.html",
  styleUrl: "./object-card.component.css",
})
export class ObjectCardComponent {
  readonly row = input.required<ObjectRow>();
  /** Null for a card drawn from a local fixture: nothing is loaded through a connection. */
  readonly connectionId = input<number | null>(null);
  readonly authorLabel = input<(id: string) => AuthorLabel>(id => ({name: id, handle: null, icon: null, initial: "?"}));
  readonly open = output<{id: string; raw: boolean}>();
  readonly openActor = output<string>();
  readonly openCollection = output<CardCollection>();

  protected readonly public = PUBLIC;
  protected readonly objectKind = objectKind;
  protected readonly textMode = textMode;
  protected readonly kind = computed(() => { const view = this.row().view; return view ? cardKind(view) : "note"; });
  protected readonly attachments = computed(() => attachmentsOf(this.row().view));
  protected readonly media = computed(() => contentMedia(this.row().view));
  protected readonly tags = computed(() => tagGroups(this.row().view));
  protected readonly choices = computed(() => { const view = this.row().view; return view ? questionChoices(view) : {multiple: false, choices: []}; });
  protected readonly coords = computed(() => { const view = this.row().view; return view ? coordinates(view) : null; });
  protected readonly length = computed(() => clock(this.row().view?.duration));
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
  /**
   * Addressing fields that have values. bto/bcc arrive only when the reader is entitled to them (the server strips
   * them otherwise), so they are drawn as received. `?? []` keeps a card drawable against an older backend.
   */
  protected readonly addressing = computed((): [string, string[]][] => {
    const view = this.row().view as ItemView | null;
    if (!view) return [];
    return ([["To", view.to], ["Cc", view.cc], ["Bto", view.bto], ["Bcc", view.bcc], ["Audience", view.audience]] as [string, string[] | undefined][])
      .filter((field): field is [string, string[]] => !!field[1]?.length);
  });
  /** replies · likes · shares, in that order, for the ones the Object names. */
  protected readonly counters = computed(() => {
    const view = this.row().view;
    const entries: [CardCollection["role"], string, string, CollectionRef | null | undefined][] = [
      ["replies", "Replies", "chat_bubble", view?.replies], ["likes", "Likes", "favorite", view?.likes],
      ["shares", "Shares", "repeat", view?.shares]];
    return entries.flatMap(([role, label, icon, ref]) => ref ? [{role, label, icon, ref}] : []);
  });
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
