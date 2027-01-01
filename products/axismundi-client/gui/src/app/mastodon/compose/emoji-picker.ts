import { NgComponentOutlet, NgTemplateOutlet } from "@angular/common";
import { Component, ElementRef, computed, effect, inject, output, signal, untracked, viewChild } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { UnicodeCatalogue } from "../../emoji/unicode-catalogue";
import { type SubgroupRun, type UnicodeEmoji, type UnicodeGroupName, UNICODE_GROUPS, searchUnicode, subgroupRuns } from "../../emoji/unicode-catalogue-model";
import { EmojiPickerSource } from "./emoji-picker-source";
import { type MastodonCustomEmoji, RECENT_SHOWN, customGroups, searchEmojis } from "./emoji-picker-model";

/** What a tile is: one of the server's custom emoji, or a Unicode sequence from the bundled catalogue. */
export type PickerEmoji = {kind: "custom"; emoji: MastodonCustomEmoji} | {kind: "unicode"; item: UnicodeEmoji};
/** A pick: the emoji, and whether the picker stays open (Ctrl or Cmd held, as in Mastodon web). */
export type EmojiPick = {pick: PickerEmoji; keepOpen: boolean};

/**
 * The composer's emoji picker, laid out as the Axismundi emoji plugin's (assets/editor/picker.js and picker.css):
 * a search field joined to the top; a strip of fixed jumps, Recent, Custom emoji (a star, as in the editor picker:
 * the reaction picker's `mood` reads as Smileys), then the nine Unicode groups in emoji-test.txt order with the
 * reaction picker's Material Symbols; and one scrolling page. Recent and Custom emoji
 * are open; the server's categories are collapsible groups inside Custom emoji only, so the strip is the same on
 * every server. A Unicode group shows its emoji-test.txt subgroups as plain headings, which neither fold nor get a
 * jump; search results have none. Unicode groups start closed and read their file the first time they open; a jump opens a closed one
 * first. Searching replaces the page with one list, custom first. The arrow keys move between tiles.
 * NON-STANDARD: Mastodon web's picker has its own layout (emoji-mart) and a skin tone choice; neither is here.
 */
@Component({
  selector: "app-mastodon-emoji-picker",
  imports: [NgTemplateOutlet, NgComponentOutlet, MatButton, MatIcon],
  templateUrl: "./emoji-picker.html",
  styleUrl: "./emoji-picker.css",
})
export class EmojiPicker {
  protected readonly emojis = inject(EmojiPickerSource);
  private readonly catalogue = inject(UnicodeCatalogue);
  protected readonly connectionId = computed(() => this.emojis.connection());
  protected readonly groups = UNICODE_GROUPS;
  readonly picked = output<EmojiPick>();
  protected readonly query = signal("");
  protected readonly active = signal("recent");
  /**
   * Open sections: the Unicode groups opened so far, and the custom groups, which are open unless closed or (with a
   * source that folds them) closed unless opened.
   */
  private readonly closed = signal<ReadonlySet<string>>(new Set());
  private readonly opened = signal<ReadonlySet<string>>(new Set());
  /** Each opened Unicode group, cut into its subgroups (headings only: they do not fold and have no jump). */
  protected readonly unicode = signal<Partial<Record<UnicodeGroupName, SubgroupRun[]>>>({});
  protected readonly failure = signal("");
  private readonly everything = signal<UnicodeEmoji[] | null>(null);
  private readonly search = viewChild<ElementRef<HTMLInputElement>>("search");
  private readonly page = viewChild<ElementRef<HTMLElement>>("page");

  protected readonly custom = computed(() => {
    const list = this.emojis.list();
    return list.state === "ready" ? list.emojis : null;
  });
  protected readonly customGroups = computed(() => customGroups(this.custom() ?? []));
  protected readonly recent = computed(() => {
    const byCode = new Map((this.custom() ?? []).map(emoji => [`:${emoji.shortcode}:`, emoji]));
    const tiles: PickerEmoji[] = [];
    for (const value of this.emojis.recent()) {
      // A custom emoji no longer on this server drops out, as in the plugin.
      if (value.startsWith(":")) { const emoji = byCode.get(value); if (emoji) tiles.push({kind: "custom", emoji}); }
      else tiles.push({kind: "unicode", item: {emoji: value, name: "", keywords: [], subgroup: ""}});
    }
    return tiles.slice(0, RECENT_SHOWN);
  });
  protected readonly filtering = computed(() => !!this.query().trim());
  protected readonly searching = computed(() => this.filtering() && this.everything() === null);
  protected readonly results = computed<PickerEmoji[]>(() => [
    ...searchEmojis(this.custom() ?? [], this.query()).slice(0, this.emojis.customSearchLimit ?? undefined)
      .map(emoji => ({kind: "custom" as const, emoji})),
    ...searchUnicode(this.everything() ?? [], this.query()).map(item => ({kind: "unicode" as const, item})),
  ]);

  constructor() {
    // The first search reads every group; until then the custom matches show alone.
    effect(() => {
      if (!this.filtering() || this.everything()) return;
      untracked(() => void this.catalogue.all().then(all => this.everything.set(all),
        () => this.failure.set("Emoji could not be loaded.")));
    });
  }

  protected isOpen(id: string): boolean {
    return id.startsWith("custom:") && !this.emojis.customFolded ? !this.closed().has(id) : this.opened().has(id);
  }

  /** Each opening: the custom emoji read if they are not yet, an empty search, focused, at the top. */
  open(): void {
    this.emojis.load();
    this.query.set("");
    this.failure.set("");
    this.active.set("recent");
    setTimeout(() => {
      this.search()?.nativeElement.focus();
      this.page()?.nativeElement.scrollTo({top: 0});
    });
  }

  protected pick(pick: PickerEmoji, event: MouseEvent | KeyboardEvent): void {
    this.emojis.used(pick.kind === "custom" ? `:${pick.emoji.shortcode}:` : pick.item.emoji);
    this.picked.emit({pick, keepOpen: event.ctrlKey || event.metaKey});
  }

  protected label(pick: PickerEmoji): string {
    return pick.kind === "custom" ? `:${pick.emoji.shortcode}:` : pick.item.name || pick.item.emoji;
  }

  /** Opens a section; a Unicode group reads its file first. */
  private async expand(id: string): Promise<void> {
    if (this.isOpen(id)) return;
    if (id.startsWith("custom:")) {
      if (this.emojis.customFolded) this.opened.update(set => new Set([...set, id]));
      else this.closed.update(set => new Set([...set].filter(other => other !== id)));
      return;
    }
    if (!id.startsWith("uni:")) return;
    const name = id.slice(4) as UnicodeGroupName;
    this.failure.set("");
    try {
      const items = await this.catalogue.group(name);
      this.unicode.update(groups => ({...groups, [name]: subgroupRuns(items)}));
      this.opened.update(set => new Set([...set, id]));
    } catch {
      this.failure.set("Emoji could not be loaded.");
    }
  }

  protected toggle(id: string): void {
    if (!this.isOpen(id)) { void this.expand(id); return; }
    if (id.startsWith("custom:") && !this.emojis.customFolded) this.closed.update(set => new Set([...set, id]));
    else this.opened.update(set => new Set([...set].filter(other => other !== id)));
  }

  /** Navigation, never a filter: moves the page, opening a closed destination first (the plugin's jump). */
  protected async jump(id: string): Promise<void> {
    this.active.set(id);
    await this.expand(id);
    setTimeout(() => {
      const page = this.page()?.nativeElement, target = page?.querySelector<HTMLElement>(`[data-section="${CSS.escape(id)}"]`);
      if (!page || !target) return;
      // Only the page scrolls: scrollIntoView would move the menu panel too.
      page.scrollTop += target.getBoundingClientRect().top - page.getBoundingClientRect().top;
      this.active.set(id);
    });
  }

  /** The top-level heading nearest the top of the page is where the reader is. Scrolling opens nothing. */
  protected scrolled(): void {
    const page = this.page()?.nativeElement;
    if (!page) return;
    const top = page.getBoundingClientRect().top;
    let current = this.active();
    for (const section of page.querySelectorAll<HTMLElement>("[data-jump]")) {
      if (section.getBoundingClientRect().top - top <= 8) current = section.dataset["jump"] ?? current;
    }
    this.active.set(current);
  }

  /**
   * Typing stays in the search (the menu's own keys would take the focus away). Arrow down goes to the first tile;
   * Enter picks the first result. Escape and Tab are left to the menu.
   */
  protected searchKey(event: KeyboardEvent): void {
    if (event.key === "Escape" || event.key === "Tab") return;
    event.stopPropagation();
    if (event.key === "ArrowDown") { event.preventDefault(); this.tiles()[0]?.focus(); }
    if (event.key === "Enter") {
      event.preventDefault();
      const first = this.results()[0];
      if (first) this.pick(first, event);
    }
  }

  /** Arrow keys between tiles: left and right along the page, up and down to the nearest tile in the next row. */
  protected tileKey(event: KeyboardEvent): void {
    if (!(event.target as HTMLElement).classList.contains("tile")) return;
    const keys = ["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown", "Home", "End"];
    if (!keys.includes(event.key)) return;
    event.preventDefault();
    event.stopPropagation();
    const tiles = this.tiles(), current = event.target as HTMLElement, index = tiles.indexOf(current);
    if (index < 0) return;
    const rtl = getComputedStyle(current).direction === "rtl";
    let next: HTMLElement | undefined;
    if (event.key === "Home") next = tiles[0];
    else if (event.key === "End") next = tiles.at(-1);
    else if (event.key === "ArrowLeft" || event.key === "ArrowRight") next = tiles[index + ((event.key === "ArrowRight") !== rtl ? 1 : -1)];
    else {
      const here = current.getBoundingClientRect(), down = event.key === "ArrowDown";
      const rows = tiles.map(tile => ({tile, box: tile.getBoundingClientRect()}))
        .filter(({box}) => down ? box.top > here.top + 1 : box.top < here.top - 1);
      const row = down ? Math.min(...rows.map(r => r.box.top)) : Math.max(...rows.map(r => r.box.top));
      next = rows.filter(r => Math.abs(r.box.top - row) < 1)
        .sort((a, b) => Math.abs(a.box.left - here.left) - Math.abs(b.box.left - here.left))[0]?.tile;
      if (!next && !down) { this.search()?.nativeElement.focus(); return; }
    }
    next?.focus();
    next?.scrollIntoView({block: "nearest"});
  }

  private tiles(): HTMLElement[] {
    return [...this.page()?.nativeElement.querySelectorAll<HTMLElement>(".tile") ?? []];
  }
}
