import { Component, computed, input, output } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import type { LanguageChoice, Languages } from "./collection-resource";

type Property = Languages["fallback"][number];
const LABELS: Record<Property, string> = {name: "Name", summary: "Summary", content: "Content"};

/**
 * A language tag named in the app's own UI language ("ja" → "Japanese"), so the name reads with the labels around it;
 * the menu also shows the tag itself. The tag when the runtime has no name for it.
 */
export function languageName(tag: string): string {
  try { return new Intl.DisplayNames([document.documentElement.lang || "en"], {type: "language"}).of(tag) ?? tag; } catch { return tag; }
}

/**
 * The language switch of one shown document (an Object on its own, or an Actor's profile). It offers Automatic (the
 * reader's locales), Default (the value without a map, when there is one: the publisher's default, not "original")
 * and every language the maps hold, and appears only when there are at least two of those to choose between. The
 * choice applies to this view only; each property that lacks it falls back on its own, and the note under the menu
 * says which did and what they show instead.
 */
@Component({
  selector: "app-ap-language-menu",
  imports: [MatButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger],
  template: `
    @if (offered()) {
      <button matButton type="button" class="trigger" [matMenuTriggerFor]="menu" [attr.aria-label]="'Language: ' + current()">
        <mat-icon>translate</mat-icon>{{ current() }}
      </button>
      <mat-menu #menu="matMenu">
        <button mat-menu-item type="button" role="menuitemradio" [attr.aria-checked]="value() === 'auto'" (click)="changed.emit('auto')">Automatic</button>
        @if (languages().default) {
          <button mat-menu-item type="button" role="menuitemradio" [attr.aria-checked]="value() === 'default'" (click)="changed.emit('default')">Default</button>
        }
        @for (tag of languages().tags; track tag) {
          <button mat-menu-item type="button" role="menuitemradio" [attr.aria-checked]="value() === tag" [attr.lang]="tag"
            (click)="changed.emit(tag)">{{ name(tag) }} <span class="tag">{{ tag }}</span></button>
        }
      </mat-menu>
      @if (notes().length) {
        <p class="notes" role="status">
          Not in {{ current() }}:
          @for (note of notes(); track note.property) {
            <span>{{ note.label }} shown in {{ note.language }}</span>@if (!$last) {; }
          }
        </p>
      }
    }`,
  styles: `
    :host { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; }
    .tag { margin-inline-start: 8px; color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-label-small); }
    .notes { margin: 0; color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); }`,
})
export class LanguageMenuComponent {
  readonly languages = input.required<Languages>();
  readonly value = input.required<LanguageChoice>();
  /** The language each property is shown in now (null = not given), for the fallback note. */
  readonly shown = input.required<Record<Property, string | null>>();
  readonly changed = output<LanguageChoice>();

  protected readonly name = languageName;
  protected readonly offered = computed(() => this.languages().tags.length + (this.languages().default ? 1 : 0) >= 2);
  protected readonly current = computed(() => {
    const value = this.value();
    return value === "auto" ? "Automatic" : value === "default" ? "Default" : languageName(value);
  });
  protected readonly notes = computed(() => this.value() === "auto" ? [] : this.languages().fallback.map(property => {
    const tag = this.shown()[property];
    return {property, label: LABELS[property], language: tag ? languageName(tag) : "a language not given"};
  }));
}
