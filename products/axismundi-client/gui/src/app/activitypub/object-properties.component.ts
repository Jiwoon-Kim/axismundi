import { Component, computed, input, output } from "@angular/core";
import { DatePipe } from "@angular/common";
import { type ItemView } from "./actor-list";
import { PUBLIC } from "./object-list";
import { cardKind, clock, coordinates, questionChoices } from "./object-card";

/*
 * Property presentations shared by the card (a collection member) and the single document. Each draws one group of
 * standard properties when present; where it sits and how large is the caller's layout. The type changes meaning
 * only: a Question's endTime is when voting ends, so it leaves "When" for the choices' status line.
 */

/** preferredUsername, then When / Length / Where / Coordinates. */
@Component({
  selector: "app-ap-object-facts",
  imports: [DatePipe],
  template: `
    @let view = this.view();
    @if (view.preferredUsername) { <p class="meta">&#64;{{ view.preferredUsername }}</p> }
    @if (view.startTime || end() || view.duration || view.location?.length || coords()) {
      <dl class="facts-list">
        @if (view.startTime || end()) {
          <dt>When</dt>
          <dd>@if (view.startTime; as start) {<time [attr.datetime]="start">{{ start | date:'medium' }}</time>}@if (end(); as end) { – <time [attr.datetime]="end">{{ end | date:'medium' }}</time>}</dd>
        }
        @if (length(); as length) { <dt>Length</dt><dd>{{ length }}</dd> }
        @if (view.location?.length) {
          <dt>Where</dt>
          <dd>@for (place of view.location; track $index) { @if (place.name || place.id) { <span>{{ place.name || place.id }}</span> } }</dd>
        }
        @if (coords(); as at) { <dt>Coordinates</dt><dd>{{ at }}</dd> }
      </dl>
    }`,
  styles: `
    :host { display: contents; }
    .meta { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); margin: 0; }
    .facts-list { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 2px 12px; margin: 0; font: var(--mat-sys-body-medium); }
    .facts-list dt { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-label-medium); }
    .facts-list dd { margin: 0; display: flex; flex-wrap: wrap; gap: 0 8px; }`,
})
export class ObjectFactsComponent {
  readonly view = input.required<ItemView>();
  protected readonly end = computed(() => cardKind(this.view()) === "question" ? null : this.view().endTime ?? null);
  protected readonly length = computed(() => clock(this.view().duration));
  protected readonly coords = computed(() => coordinates(this.view()));
}

/** oneOf / anyOf with the server's counts, and a Question's open or closed state. Voting is not offered. */
@Component({
  selector: "app-ap-object-choices",
  imports: [DatePipe],
  template: `
    @let view = this.view();
    @let poll = choices();
    @if (poll.choices.length) {
      <ul class="choices" [attr.aria-label]="poll.multiple ? 'Choices (several allowed)' : 'Choices'">
        @for (choice of poll.choices; track $index) {
          <li>
            <span class="choice-name" dir="auto">{{ choice.name }}</span>
            @if (choice.count !== null) { <span class="choice-count">{{ choice.count }}{{ choice.percent !== null ? " · " + choice.percent + "%" : "" }}</span> }
            @if (choice.percent !== null) { <span class="choice-bar" aria-hidden="true"><span [style.inline-size.%]="choice.percent"></span></span> }
          </li>
        }
      </ul>
    }
    <!-- Open/Closed and "ends" are a Question's claims; on another type endTime stays in When. -->
    @if (question()) {
      <p class="meta">
        {{ view.closed ? "Closed" : "Open" }}{{ view.closedAt ? " · " : "" }}@if (view.closedAt; as closedAt) {<time [attr.datetime]="closedAt">{{ closedAt | date:'medium' }}</time>}
        @if (!view.closed && view.endTime; as end) { · ends <time [attr.datetime]="end">{{ end | date:'medium' }}</time> }
        @if (poll.multiple) { · several choices allowed }
      </p>
    } @else if (poll.multiple) {
      <p class="meta">Several choices allowed</p>
    }`,
  styles: `
    :host { display: contents; }
    .meta { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); margin: 0; }
    .choices { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
    .choices li { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 12px; font: var(--mat-sys-body-medium); }
    .choice-count { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-label-medium); }
    .choice-bar { grid-column: 1 / -1; block-size: 6px; border-radius: 3px; background: var(--mat-sys-surface-container-highest); overflow: hidden; }
    .choice-bar > span { display: block; block-size: 100%; background: var(--mat-sys-primary); }`,
})
export class ObjectChoicesComponent {
  readonly view = input.required<ItemView>();
  protected readonly question = computed(() => cardKind(this.view()) === "question");
  protected readonly choices = computed(() => questionChoices(this.view()));
}

/**
 * to, cc, bto, bcc, audience as received. bto/bcc arrive only when the reader is entitled to them (the server strips
 * them otherwise), so they are drawn, never filtered here. Addresses are links for now; chips later.
 */
@Component({
  selector: "app-ap-object-addressing",
  template: `
    @if (fields().length) {
      <dl class="addressing">
        @for (field of fields(); track field[0]) {
          <dt>{{ field[0] }}</dt>
          <dd>
            @for (address of field[1]; track address) {
              @if (address === public) { <span>Public</span> }
              @else { <a [href]="address" (click)="$event.preventDefault(); openAddress.emit(address)">{{ address }}</a> }
            }
          </dd>
        }
      </dl>
    }`,
  styles: `
    :host { display: contents; }
    .addressing { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 2px 8px; margin: 0; font: var(--mat-sys-body-small);
      color: var(--mat-sys-on-surface-variant); }
    .addressing dt { font-weight: 500; }
    .addressing dd { margin: 0; display: flex; flex-wrap: wrap; gap: 0 8px; }
    a { color: var(--mat-sys-primary); overflow-wrap: anywhere; }`,
})
export class ObjectAddressingComponent {
  readonly view = input.required<ItemView>();
  readonly openAddress = output<string>();
  protected readonly public = PUBLIC;
  /** `?? []` keeps it drawable against an older backend. */
  protected readonly fields = computed((): [string, string[]][] => {
    const view = this.view();
    return ([["To", view.to], ["Cc", view.cc], ["Bto", view.bto], ["Bcc", view.bcc], ["Audience", view.audience]] as [string, string[] | undefined][])
      .filter((field): field is [string, string[]] => !!field[1]?.length);
  });
}
