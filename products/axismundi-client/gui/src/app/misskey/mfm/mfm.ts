import { NgTemplateOutlet } from "@angular/common";
import { Component, computed, inject, input } from "@angular/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MisskeyServer } from "../misskey-server";
import { MisskeyCustomEmoji } from "./custom-emoji";
import { MisskeyCustomEmojis } from "./custom-emojis";
import { emojiUrl, fnLabel, httpUrl, type MfmAuthor, type MfmNode, mentionText, parseMfm, urlParts } from "./mfm-model";

/**
 * MkMfm: a Misskey note's text, warning or name, parsed by mfm-js and drawn node by node in the template (never as
 * HTML). Bold, italic, strike, small, centre, quotes, code, links, mentions, hashtags and emoji as Misskey web's
 * renderer draws them; `plain` is a name (text and emoji only, on one line).
 *
 * NON-STANDARD, for now: `$[…]` effects are not drawn (their text is); mentions and hashtags are styled text, not
 * links, until this route has profile and tag pages; a link to this server opens in the system browser like any
 * other; math shows as its source, as Misskey web does without its math renderer; no nyaize for cat accounts.
 */
@Component({
  selector: "app-misskey-mfm",
  imports: [NgTemplateOutlet, MisskeyCustomEmoji],
  templateUrl: "./mfm.html",
  styleUrl: "./mfm.css",
  host: {"[class.plain]": "plain()"},
})
export class MisskeyMfm {
  readonly text = input.required<string>();
  readonly author = input<MfmAuthor | null>(null);
  /** The note's (or name's) own custom emoji, shortcode to URL: a remote author's. */
  readonly emojis = input<Record<string, string>>({});
  readonly plain = input(false);
  protected readonly server = inject(MisskeyServer);
  private readonly custom = inject(MisskeyCustomEmojis);
  protected readonly nodes = computed(() => parseMfm(this.text(), this.plain()));

  constructor() {
    this.custom.need();
  }

  protected emojiSrc(name: string): string | null {
    return emojiUrl(name, this.author(), this.emojis(), this.custom.byName());
  }

  protected mention(node: MfmNode & {type: "mention"}): string {
    return mentionText(node.props, this.author(), this.server.host());
  }

  protected parts(url: string) { return urlParts(url); }
  protected fnLabel = fnLabel;

  protected open(event: Event, value: string): void {
    event.preventDefault();
    const url = httpUrl(value);
    if (url) void openUrl(url.href).catch(() => {});
  }
}
