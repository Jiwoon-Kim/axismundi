import { Component, computed, DestroyRef, inject, signal } from "@angular/core";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import type { Basemap, MapProjection, MapTone } from "../../map/map-model";
import { MapView } from "../../map/map-view";
import { BASEMAP_KEY, heardAgo, MAP_THEME_KEY, originLabel, PROJECTION_KEY, readBasemap, readMapTheme, readProjection,
  stationPoints, type MapTheme,
  type RadioBasemap } from "../radio-model";
import { RadioSession } from "../radio-session";

/** OpenFreeMap public styles (https://openfreemap.org/quick_start/): no key, attribution comes with the style. */
const OPENFREEMAP = {light: "https://tiles.openfreemap.org/styles/positron", dark: "https://tiles.openfreemap.org/styles/dark"};

@Component({
  imports: [MapView, MatButtonToggle, MatButtonToggleGroup],
  templateUrl: "./radio-map-page.html",
  styleUrl: "./radio-map-page.css",
})
export class RadioMapPage {
  protected readonly radio = inject(RadioSession);
  protected readonly now = signal(Date.now());
  protected readonly choice = signal<RadioBasemap>(readBasemap(this.read(BASEMAP_KEY)));
  /** Kept while there is no basemap, so going back online restores it. */
  protected readonly theme = signal<MapTheme>(readMapTheme(this.read(MAP_THEME_KEY)));
  protected readonly projection = signal<MapProjection>(readProjection(this.read(PROJECTION_KEY)));
  protected readonly selected = signal<string | null>(null);
  protected readonly points = computed(() => stationPoints(this.radio.stations(), this.now()));
  protected readonly layers = computed(() => [{id: "stations", points: this.points()}]);
  protected readonly withoutPosition = computed(() => this.radio.stations().length - this.points().length);
  protected readonly station = computed(() => this.radio.stations().find(station => station.key === this.selected()) ?? null);
  /** With no basemap the blank background follows the app; an online map follows the map theme. */
  protected readonly tone = computed<MapTone>(() => {
    const theme = this.choice() === "none" ? "app" : this.theme();
    return theme === "app" ? (this.dark() ? "dark" : "light") : theme;
  });
  protected readonly basemap = computed<Basemap>(() => this.choice() === "none" ? null
    : {kind: "style", url: OPENFREEMAP[this.tone()], label: "OpenFreeMap"});
  protected readonly ago = heardAgo;
  protected readonly origin = originLabel;
  private readonly dark = signal(false);

  constructor() {
    const media = matchMedia("(prefers-color-scheme: dark)");
    const read = () => {
      const brightness = document.documentElement.dataset["brightness"];
      this.dark.set(brightness === "dark" || (brightness !== "light" && media.matches));
    };
    read();
    media.addEventListener("change", read);
    const observer = new MutationObserver(read);
    observer.observe(document.documentElement, {attributes: true, attributeFilter: ["data-brightness"]});
    const timer = setInterval(() => this.now.set(Date.now()), 15_000);
    inject(DestroyRef).onDestroy(() => { media.removeEventListener("change", read); observer.disconnect(); clearInterval(timer); });
  }

  private read(key: string): string | null {
    try { return localStorage.getItem(key); } catch { return null; }
  }

  private write(key: string, value: string): void {
    try { localStorage.setItem(key, value); } catch { /* The choice still applies to this visit. */ }
  }

  protected choose(value: RadioBasemap): void {
    this.choice.set(value);
    this.write(BASEMAP_KEY, value);
  }

  protected chooseProjection(value: MapProjection): void {
    this.projection.set(value);
    this.write(PROJECTION_KEY, value);
  }

  protected chooseTheme(value: MapTheme): void {
    this.theme.set(value);
    this.write(MAP_THEME_KEY, value);
  }
}
