import { Component, computed, input, output } from "@angular/core";
import { DatePipe } from "@angular/common";
import { MatButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ApImageComponent } from "./ap-image.component";
import { type CollectionRef, type ItemView } from "./actor-list";
import { displayImages } from "./collection-resource";
import { attachmentsOf, tagGroups } from "./object-list";
import { cardKind, contentMedia } from "./object-card";
import { type CardCollection } from "./object-card.component";
import { ObjectAddressingComponent, ObjectChoicesComponent, ObjectFactsComponent } from "./object-properties.component";

/**
 * One Object opened on its own: the base (type: Object) layout. Like a block theme's index template it is the
 * fallback every type starts from; a type gets its own arrangement later without dropping any property this one draws.
 * Unlike a card nothing is clamped or omitted, an Article's attachments included, and a non-media Object's `url`
 * is a list of links, never media. The body is projected by the caller, which owns the image policy and mentions.
 */
@Component({
  selector: "app-ap-object-detail",
  imports: [DatePipe, MatButton, MatIcon, ApImageComponent, ObjectFactsComponent, ObjectChoicesComponent, ObjectAddressingComponent],
  templateUrl: "./object-detail.component.html",
  styleUrl: "./object-detail.component.css",
})
export class ObjectDetailComponent {
  readonly view = input.required<ItemView>();
  readonly connectionId = input<number | null>(null);
  readonly allowImage = input<(url: string, declared: boolean) => boolean>(() => false);
  readonly openDocument = output<string>();
  readonly openActor = output<string>();
  readonly openCollection = output<CardCollection>();

  protected readonly media = computed(() => contentMedia(this.view()));
  /** `url` is content on a media type (drawn as media above); on any other type it is where the Object lives. */
  protected readonly links = computed(() => cardKind(this.view()) === "media" ? [] : this.view().urls ?? []);
  protected readonly pictures = computed(() => displayImages(this.view().mediaRefs ?? []).filter(image => image.role === "image"));
  protected readonly attachments = computed(() => attachmentsOf(this.view()));
  protected readonly tags = computed(() => tagGroups(this.view()));
  protected readonly counters = computed(() => {
    const view = this.view();
    const entries: [CardCollection["role"], string, string, CollectionRef | null | undefined][] = [
      ["replies", "Replies", "chat_bubble", view.replies], ["likes", "Likes", "favorite", view.likes],
      ["shares", "Shares", "repeat", view.shares]];
    return entries.flatMap(([role, label, icon, ref]) => ref ? [{role, label, icon, ref}] : []);
  });

  protected ratio(item: {width: number | null; height: number | null}): string | null {
    return item.width && item.height ? `${item.width} / ${item.height}` : null;
  }
  protected external(href: string | null): void {
    const url = href ? URL.parse(href) : null;
    if (url && (url.protocol === "https:" || url.protocol === "http:")) void openUrl(url.href).catch(() => {});
  }
}
