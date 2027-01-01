import { MatTooltip } from "@angular/material/tooltip";
import { Component, computed, inject, input } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MisskeyCustomEmoji } from "../mfm/custom-emoji";
import { MisskeyCustomEmojis } from "../mfm/custom-emojis";
import { MisskeyServer } from "../misskey-server";
import type { MisskeyNote } from "../notes/note-model";
import { MisskeyReacting } from "./reacting";
import { canUseChip, chipOrder, isCustomReaction, reactionImage, reactionName } from "./reaction-model";

/**
 * MkReactionsViewer with its chips (MkReactionsViewer.reaction.vue): each reaction with its count; this account's
 * own marked; a click on one it can use adds it, or changes or removes its own after asking.
 * NON-STANDARD: no tooltip of who reacted (MkReactionsViewer.details), no chip animation, and "More" opens the note
 * (which shows every chip) instead of Misskey's reactions page.
 */
@Component({
  selector: "app-misskey-reactions",
  imports: [RouterLink, MisskeyCustomEmoji, MatTooltip],
  templateUrl: "./reactions-viewer.html",
  styleUrl: "./reactions-viewer.css",
})
export class MisskeyReactionsViewer {
  /** The note as shown, with this account's reactions applied. */
  readonly note = input.required<MisskeyNote>();
  /** The note as listed (a renote's own author counts for local-only emoji); the shown note when not given. */
  readonly listed = input<MisskeyNote | null>(null);
  readonly max = input(Infinity);
  protected readonly server = inject(MisskeyServer);
  protected readonly reacting = inject(MisskeyReacting);
  private readonly custom = inject(MisskeyCustomEmojis);
  private shown: string[] = [];
  protected readonly list = computed(() => {
    const note = this.note();
    const order = chipOrder(this.shown, note.reactions, note.myReaction, this.max());
    this.shown = order.chips.map(([reaction]) => reaction);
    return order;
  });
  protected readonly busy = computed(() => this.reacting.busy().has(this.note().id));
  protected readonly isCustom = isCustomReaction;
  protected readonly nameOf = reactionName;

  constructor() {
    this.custom.need();
  }

  protected image(reaction: string): string | null {
    return reactionImage(reaction, this.note().reactionEmojis, this.custom.byName());
  }

  private readonly emojis = computed(() => { const state = this.custom.state(); return state.state === "ready" ? state.emojis : []; });
  private readonly roles = computed(() => this.server.summary()?.me.roles.map(role => role.id) ?? []);

  protected usable(reaction: string): boolean {
    return this.reacting.approved() && canUseChip(reaction, this.emojis(), this.listed() ?? this.note(), this.roles(), this.reacting.unicode());
  }

  protected label(reaction: string, count: number): string {
    const name = isCustomReaction(reaction) ? `:${reactionName(reaction)}:` : reaction;
    const blocked = this.reacting.blocked();
    return blocked ? `${name} ${count} · ${blocked}` : `${name} ${count}`;
  }

  protected toggle(reaction: string): void {
    if (!this.usable(reaction) || this.busy()) return;
    void this.reacting.toggle(this.note(), reaction);
  }
}
