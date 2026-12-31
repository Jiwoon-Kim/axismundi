import { DatePipe } from "@angular/common";
import { Component, DestroyRef, inject, signal } from "@angular/core";
import { heardAgo, originLabel, stationKey, type PacketRow, type Station } from "../radio-model";
import { RadioSession } from "../radio-session";

@Component({
  imports: [DatePipe],
  templateUrl: "./stations-page.html",
  styleUrl: "../radio-list.css",
})
export class StationsPage {
  protected readonly radio = inject(RadioSession);
  /** "2 min ago" moves on its own; a coarse clock is enough. */
  protected readonly now = signal(Date.now());
  protected readonly ago = heardAgo;
  protected readonly origin = originLabel;

  constructor() {
    const timer = setInterval(() => this.now.set(Date.now()), 15_000);
    inject(DestroyRef).onDestroy(() => clearInterval(timer));
  }

  protected recent(station: Station): PacketRow[] {
    return this.radio.rows().filter(row => stationKey(row.packet).key === station.key).slice(0, 5);
  }
}
