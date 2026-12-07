import { Component, computed, input, linkedSignal, output } from "@angular/core";
import { DatePipe } from "@angular/common";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { ApImageComponent } from "./ap-image.component";
import { ObjectAddressingComponent, ObjectChoicesComponent, ObjectFactsComponent } from "./object-properties.component";
import { displayImages, imageRequestAllowed } from "./collection-resource";
import { type CardCollection, ObjectReactionsComponent } from "./object-reactions.component";
import { CLAMP_AT, type ObjectRow, attachmentsOf, objectKind, tagGroups, textMode } from "./object-list";
import { cardKind, contentMedia } from "./object-card";

export type AuthorLabel = {name: string; handle: string | null; icon: string | null; initial: string};
export type { CardCollection } from "./object-reactions.component";

/**
 * One Object as a card. A card is a list row, not the Object: long bodies clamp, an omitted body says so, and Open reads
 * the Object by id. The body follows the Object's standard AS2 type (Note, Article, Event, Question, Place, Image,
 * Video, Audio, Document, an Actor); an unknown type keeps the text body and its type chip. Its reactions (counts and,
 * with an acting Actor, the Like button) are the same component as on the Object's own page. Nothing is hidden behind a content warning yet: how `summary` and `sensitive` gate a card is undecided, and
 * extension terms (`sensitive`, `votersCount`) wait for their context to be supported.
 */
@Component({
  selector: "app-ap-object-card",
  imports: [MatButton, MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, ActivitypubBodyComponent, ApImageComponent, DatePipe,
    ObjectFactsComponent, ObjectChoicesComponent, ObjectAddressingComponent, ObjectReactionsComponent],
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
