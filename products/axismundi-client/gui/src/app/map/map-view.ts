import { afterNextRender, Component, DestroyRef, effect, ElementRef, inject, input, model, signal, viewChild,
  ViewEncapsulation } from "@angular/core";
import type { GeoJSONSource, Map as MapLibreMap, MapLayerMouseEvent, Popup, StyleSpecification } from "maplibre-gl";
import { layerChanges, layerFeatures, pointBounds, type Basemap, type MapLayer, type MapProjection, type MapTone } from "./map-model";

type MapLibre = typeof import("maplibre-gl");

let sheet: Promise<void> | null = null;
/** MapLibre's stylesheet is built as its own file (angular.json, `inject: false`) and linked with the first map. */
function stylesheet(): Promise<void> {
  return sheet ??= new Promise((resolve, reject) => {
    const link = document.createElement("link");
    link.rel = "stylesheet";
    link.href = "maplibre-gl.css";
    link.onload = () => resolve();
    link.onerror = () => { sheet = null; link.remove(); reject(new Error("maplibre-gl.css did not load")); };
    document.head.appendChild(link);
  });
}

/**
 * MapLibre 6 loads its worker from a URL of its own, which a bundler cannot guess (v5-to-v6 migration guide):
 * angular.json copies `maplibre-gl-worker.mjs` to the app root, and it is resolved against the document so the
 * packaged app loads it from its own origin.
 */
function workerUrl(): string {
  return new URL("maplibre-gl-worker.mjs", document.baseURI).href;
}

/** How long the overlay's own sources may stay unloaded before the worker is taken to be missing. */
const WORKER_TIMEOUT = 15_000;
/**
 * Whether an error is the style request itself failing. An AJAXError names the URL it fetched; other errors raised
 * while a style loads are not the basemap's.
 */
function styleRequestFailed(error: {message: string}, styleUrl: string): boolean {
  const url = (error as {url?: unknown}).url;
  return typeof url === "string" ? url.startsWith(styleUrl) : error.message.includes(styleUrl);
}

/** How long a basemap style may take to load before the points are drawn without it. */
const STYLE_TIMEOUT = 12_000;

/**
 * Colors for points and popups. They follow the tone of the map they are drawn on, not the app theme: a light map
 * in a dark app needs dark points.
 */
const PALETTE: Record<MapTone, {background: string; point: string; outline: string; selected: string}> = {
  light: {background: "#eef0f4", point: "#1b4fd8", outline: "#ffffff", selected: "#c2410c"},
  dark: {background: "#1d1f24", point: "#8fb4ff", outline: "#11131a", selected: "#ffb37a"},
};

/**
 * Shared 2D map viewer (MapLibre GL JS, loaded with the first map shown). It draws a basemap and layers of points
 * and reports which point is selected. Callers own their data and decide whether a basemap may be requested.
 */
@Component({
  selector: "ax-map-view",
  templateUrl: "./map-view.html",
  styleUrl: "./map-view.css",
  // MapLibre builds its own DOM (controls, popups) outside Angular's view, so its stylesheet cannot be scoped.
  encapsulation: ViewEncapsulation.None,
})
export class MapView {
  readonly basemap = input.required<Basemap>();
  readonly layers = input.required<readonly MapLayer[]>();
  readonly selected = model<string | null>(null);
  /** Tone of the map drawn: an online style's own tone, or the blank background's when there is no basemap. */
  readonly tone = input.required<MapTone>();
  /** Flat unless the calling screen asks for a globe. */
  readonly projection = input<MapProjection>("mercator");
  /** Read by assistive technology in place of the canvas. */
  readonly label = input.required<string>();

  protected readonly loading = signal(true);
  protected readonly failure = signal("");
  protected readonly basemapProblem = signal("");
  /** Cleared as soon as a point source loads: a slow worker is not a dead one. */
  protected readonly workerProblem = signal("");
  private readonly container = viewChild.required<ElementRef<HTMLElement>>("canvas");
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private lib: MapLibre | null = null;
  private map: MapLibreMap | null = null;
  private popup: Popup | null = null;
  private overlayReady = signal(false);
  private fitted = false;
  private watchdog: ReturnType<typeof setTimeout> | undefined;
  private styleTimer: ReturnType<typeof setTimeout> | undefined;
  private styleLoaded = false;
  /** A point source finished loading at least once on the current style: the worker answers. */
  private pointsLoaded = false;
  private readonly bound = new Set<string>();
  /** Layer ids whose source and circle layers are on the current style. */
  private readonly shown = new Set<string>();
  private shownBasemap: Basemap | undefined;
  private shownTone: MapTone | undefined;
  /** The selection the last draw showed, so only a change of it moves the camera. */
  private drawnSelection: string | null = null;

  constructor() {
    const destroyRef = inject(DestroyRef);
    afterNextRender(() => { void this.start(destroyRef); });
    destroyRef.onDestroy(() => { clearTimeout(this.watchdog); clearTimeout(this.styleTimer); this.map?.remove(); this.map = null; });

    effect(() => {
      const basemap = this.basemap();
      const tone = this.tone();
      if (this.map && (basemap?.url !== this.shownBasemap?.url || tone !== this.shownTone)) this.show(basemap);
    });
    effect(() => {
      // A style load also applies it (setStyle replaces the projection), so only a loaded style is changed here.
      const projection = this.projection();
      this.host.nativeElement.dataset["projection"] = projection;
      if (this.map && this.styleLoaded) this.map.setProjection({type: projection});
    });
    effect(() => {
      const layers = this.layers();
      const selected = this.selected();
      if (this.overlayReady()) this.draw(layers, selected);
    });
  }

  private async start(destroyRef: DestroyRef): Promise<void> {
    try {
      [this.lib] = await Promise.all([import("maplibre-gl"), stylesheet()]);
    } catch (error) {
      if (!destroyRef.destroyed) { this.failure.set(`The map viewer could not be loaded: ${String(error)}`); this.loading.set(false); }
      return;
    }
    if (destroyRef.destroyed) return;
    const basemap = this.basemap();
    this.shownBasemap = basemap;
    this.shownTone = this.tone();
    this.lib.setWorkerUrl(workerUrl());
    let map: MapLibreMap;
    try {
      map = new this.lib.Map({
        container: this.container().nativeElement,
        style: this.styleFor(basemap),
        center: [0, 20], zoom: 1,
        attributionControl: {compact: true},
      });
    } catch (error) {
      this.fail(error);
      return;
    }
    this.map = map;
    map.addControl(new this.lib.NavigationControl({showCompass: false}), "top-right");
    this.awaitStyle();
    map.on("style.load", () => { this.styleLoaded = true; clearTimeout(this.styleTimer); this.addOverlay(); });
    map.on("sourcedata", event => {
      if (!event.sourceId?.startsWith("ax-") || !map.getSource(event.sourceId) || !map.isSourceLoaded(event.sourceId)) return;
      this.pointsLoaded = true;
      this.workerProblem.set("");
    });
    map.on("error", event => this.onError(event.error, (event as {sourceId?: string}).sourceId));
    map.on("click", event => {
      if (!map.queryRenderedFeatures(event.point, {layers: this.pointLayers()}).length) this.selected.set(null);
    });
  }

  /** The map itself cannot run (no WebGL2, no worker): say so; the screen around it keeps working. */
  private fail(error: unknown): void {
    const message = typeof (error as {message?: unknown})?.message === "string" ? (error as {message: string}).message : String(error);
    this.loading.set(false);
    this.failure.set(`The map cannot be shown on this device: ${message}`);
    this.map?.remove();
    this.map = null;
  }

  /** Switching the style keeps the camera and the selection: only the basemap and the point colors change. */
  private show(basemap: Basemap): void {
    this.shownBasemap = basemap;
    this.shownTone = this.tone();
    this.basemapProblem.set("");
    this.overlayReady.set(false);
    this.map?.setStyle(this.styleFor(basemap), {diff: false});
    this.awaitStyle();
  }

  /**
   * A style request can stall without an error, and until a style loads there is nowhere to draw the points. Past
   * the limit the basemap is dropped, as if it had failed.
   */
  private awaitStyle(): void {
    this.styleLoaded = false;
    clearTimeout(this.styleTimer);
    if (!this.shownBasemap) return;
    this.styleTimer = setTimeout(() => {
      if (!this.styleLoaded && this.shownBasemap) this.dropBasemap(`${this.shownBasemap.label} did not respond`);
    }, STYLE_TIMEOUT);
  }

  private dropBasemap(reason: string): void {
    this.basemapProblem.set(`${reason}, so the map is shown without a basemap.`);
    this.shownBasemap = null;
    this.overlayReady.set(false);
    this.map?.setStyle(this.styleFor(null), {diff: false});
    this.awaitStyle();
  }

  /**
   * The basemap failing must not take the points with it: a style that never loads falls back to no basemap, and
   * a failing basemap source only says so. Other errors (the overlay's own) are not the basemap's.
   */
  private onError(error: {message: string}, sourceId: string | undefined): void {
    const message = error?.message ?? "";
    // Without a worker nothing is drawn, the points included, so it is never a basemap problem.
    if (/worker/i.test(message) || (/webgl/i.test(message) && !this.overlayReady())) { this.fail(error); return; }
    const basemap = this.shownBasemap;
    if (!basemap) { console.error(error); return; }
    if (!this.styleLoaded && styleRequestFailed(error, basemap.url)) {
      this.dropBasemap(`${basemap.label} could not be loaded (${error.message})`);
    } else if (!this.styleLoaded) {
      // Not the style itself (an overlay call made while the style loads): the style time limit still applies.
      console.error(error);
    } else if (sourceId && !sourceId.startsWith("ax-")) {
      if (!this.basemapProblem()) this.basemapProblem.set(`Some ${basemap.label} tiles could not be loaded.`);
    } else {
      console.error(error);
    }
  }

  private styleFor(basemap: Basemap): string | StyleSpecification {
    if (basemap) return basemap.url;
    return {version: 8, sources: {}, layers: [
      {id: "background", type: "background", paint: {"background-color": PALETTE[this.tone()].background}},
    ]};
  }

  private pointLayers(): string[] {
    return this.layers().flatMap(layer => [`ax-${layer.id}-points`, `ax-${layer.id}-approximate`])
      .filter(id => this.map?.getLayer(id));
  }

  /** Runs on every style load: a new style starts with none of the overlay. */
  private addOverlay(): void {
    if (!this.map) return;
    this.loading.set(false);
    this.map.setProjection({type: this.projection()});
    this.host.nativeElement.dataset["tone"] = this.shownTone ?? this.tone();
    this.shown.clear();
    this.pointsLoaded = false;
    this.sync(this.layers());
    this.overlayReady.set(true);
    this.watch();
  }

  /** Adds the layers the caller now passes and removes the ones it no longer does. */
  private sync(layers: readonly MapLayer[]): void {
    const map = this.map;
    if (!map) return;
    const {add, remove} = layerChanges(this.shown, layers);
    for (const id of remove) {
      for (const layer of [`ax-${id}-points`, `ax-${id}-approximate`]) if (map.getLayer(layer)) map.removeLayer(layer);
      if (map.getSource(`ax-${id}`)) map.removeSource(`ax-${id}`);
      this.shown.delete(id);
    }
    for (const layer of add) this.addLayer(layer);
  }

  private addLayer(layer: MapLayer): void {
    const map = this.map;
    if (!map) return;
    const {point: primary, outline, selected} = PALETTE[this.shownTone ?? this.tone()];
    const source = `ax-${layer.id}`;
    map.addSource(source, {type: "geojson", data: layerFeatures(layer, this.selected())});
    this.shown.add(layer.id);
    const color = ["case", ["get", "selected"], selected, primary] as unknown as string;
    // An ambiguous position is a ring: the station is somewhere around here, not on this spot.
    map.addLayer({id: `ax-${layer.id}-approximate`, type: "circle", source, filter: ["==", ["get", "approximate"], true],
      paint: {"circle-radius": ["case", ["get", "selected"], 11, 8] as unknown as number, "circle-color": "rgba(0,0,0,0)",
        "circle-stroke-color": color, "circle-stroke-width": 2.5}});
    map.addLayer({id: `ax-${layer.id}-points`, type: "circle", source, filter: ["!=", ["get", "approximate"], true],
      paint: {"circle-radius": ["case", ["get", "selected"], 8, 5.5] as unknown as number, "circle-color": color,
        "circle-stroke-color": outline, "circle-stroke-width": 1.5}});
    for (const id of [`ax-${layer.id}-points`, `ax-${layer.id}-approximate`]) {
      // Layer handlers outlive setStyle, so a basemap switch must not bind them again.
      if (this.bound.has(id)) continue;
      this.bound.add(id);
      map.on("click", id, (event: MapLayerMouseEvent) => {
        const key = event.features?.[0]?.properties?.["key"];
        if (typeof key === "string") this.selected.set(key);
      });
      map.on("mouseenter", id, () => { map.getCanvas().style.cursor = "pointer"; });
      map.on("mouseleave", id, () => { map.getCanvas().style.cursor = ""; });
    }
  }

  /**
   * A worker that never loads (a missing file, a refused module) may raise no error at all: the points just never
   * appear. Our own sources need nothing from the network, so none of them having loaded once after a while means
   * the worker. Loading in progress is not checked: a slow `setData()` is not a failure.
   */
  private watch(): void {
    clearTimeout(this.watchdog);
    this.watchdog = setTimeout(() => {
      const map = this.map;
      if (!map || this.failure() || this.pointsLoaded || !this.shown.size) return;
      this.workerProblem.set("The map has not drawn the points yet: its worker is not responding. The lists still work.");
    }, WORKER_TIMEOUT);
  }

  private draw(layers: readonly MapLayer[], selected: string | null): void {
    const map = this.map;
    const lib = this.lib;
    if (!map || !lib) return;
    this.sync(layers);
    for (const layer of layers) {
      (map.getSource(`ax-${layer.id}`) as GeoJSONSource | undefined)?.setData(layerFeatures(layer, selected));
    }
    if (!this.fitted) {
      const bounds = pointBounds(layers);
      if (bounds) {
        this.fitted = true;
        map.fitBounds(bounds, {padding: 48, maxZoom: 10, duration: 0});
      }
    }
    const point = layers.flatMap(layer => layer.points).find(candidate => candidate.id === selected);
    if (!point) this.drawnSelection = selected;
    this.popup?.remove();
    this.popup = null;
    if (!point) return;
    // Text nodes only: labels come from received data.
    const content = document.createElement("div");
    const title = content.appendChild(document.createElement("strong"));
    title.textContent = point.label;
    if (point.detail) content.appendChild(document.createElement("div")).textContent = point.detail;
    this.popup = new lib.Popup({closeButton: false, closeOnClick: false, offset: 12,
      className: `ax-map-popup ax-map-popup-${this.shownTone ?? this.tone()}`})
      .setLngLat([point.longitude, point.latitude]).setDOMContent(content).addTo(map);
    // Only a new selection moves the camera: new data or a clock tick must not pull back a view the user turned away.
    const chosen = selected !== this.drawnSelection;
    this.drawnSelection = selected;
    if (chosen && !map.getBounds().contains([point.longitude, point.latitude])) map.easeTo({center: [point.longitude, point.latitude]});
  }
}
