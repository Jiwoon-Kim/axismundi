import { DOCUMENT } from "@angular/common";
import { Component, inject, signal } from "@angular/core";
import { MatRadioButton, MatRadioGroup } from "@angular/material/radio";
import { MatSlideToggle } from "@angular/material/slide-toggle";
import { NOTO_EMOJI_VERSION } from "../emoji/emoji-font";
import { UNICODE_EMOJI_VERSION } from "../emoji/unicode-catalogue-model";
import { APPEARANCE_KEY, appearanceAttributes, brightnessOptions, contrastOptions, presets, readAppearance, type Appearance } from "./appearance";

@Component({
  imports: [MatRadioButton, MatRadioGroup, MatSlideToggle],
  templateUrl: "./appearance-page.html",
  styleUrl: "./appearance-page.css",
})
export class AppearancePage {
  private readonly document = inject(DOCUMENT);
  protected readonly brightnessOptions = brightnessOptions;
  protected readonly contrastOptions = contrastOptions;
  protected readonly presets = presets;
  protected readonly unicodeVersion = UNICODE_EMOJI_VERSION;
  protected readonly notoVersion = NOTO_EMOJI_VERSION;
  /** Flags (country, subdivision), Emoji 18.0 (cracking face, lighthouse), a keycap and a family, from code points. */
  protected readonly preview = [[0x1F1F0, 0x1F1F7], [0x1F1FA, 0x1F1E6], [0x1F3F4, 0xE0067, 0xE0062, 0xE0073, 0xE0063, 0xE0074, 0xE007F],
    [0x1FAEB], [0x1F6D9], [0x23, 0xFE0F, 0x20E3], [0x1F468, 0x200D, 0x1F469, 0x200D, 0x1F467, 0x200D, 0x1F466], [0x1F600]]
    .map(points => String.fromCodePoint(...points)).join(" ");
  protected readonly appearance = signal(readAppearance(JSON.stringify(this.document.documentElement.dataset)));
  protected readonly storageFailed = signal(false);

  protected change<K extends keyof Appearance>(key: K, value: Appearance[K]): void {
    const next = {...this.appearance(), [key]: value};
    this.appearance.set(next);
    Object.assign(this.document.documentElement.dataset, appearanceAttributes(next));
    try {
      localStorage.setItem(APPEARANCE_KEY, JSON.stringify(next));
      this.storageFailed.set(false);
    } catch {
      this.storageFailed.set(true);
    }
  }
}
