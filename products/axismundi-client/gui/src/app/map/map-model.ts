/**
 * Input of the shared map viewer. The viewer knows nothing about where points come from: each route turns its own
 * data (APRS stations, event locations, OGC features) into layers of points.
 */

/**
 * What the map is drawn on. `null` draws no basemap and makes no network request. An online style is requested only
 * when the calling screen passes one: the viewer has no default, because a basemap request discloses the area shown.
 */
export type Basemap = {kind: "style"; url: string; label: string} | null;

/**
 * How the earth is laid out. `globe` draws a sphere that turns, so points on the far side are hidden; the same zoom
 * number does not show the same area in both.
 */
export type MapProjection = "mercator" | "globe";

/** Whether the map drawn is light or dark, which decides the colors drawn over it. */
export type MapTone = "light" | "dark";

export type MapPoint = {
  id: string;
  latitude: number;
  longitude: number;
  label: string;
  /** Shown under the label in the selection popup. */
  detail?: string;
  /** Position given to less precision than its digits suggest (APRS ambiguity, a city-level place). */
  approximate?: boolean;
};

export type MapLayer = {id: string; points: readonly MapPoint[]};

export type MapPointFeature = {
  type: "Feature";
  id: number;
  geometry: {type: "Point"; coordinates: [number, number]};
  properties: {key: string; label: string; approximate: boolean; selected: boolean};
};

function drawable(point: MapPoint): boolean {
  return Number.isFinite(point.latitude) && Number.isFinite(point.longitude)
    && Math.abs(point.latitude) <= 90 && Math.abs(point.longitude) <= 180;
}

/** GeoJSON for one layer. Feature ids are indexes: MapLibre needs numeric ids for feature state. */
export function layerFeatures(layer: MapLayer, selected: string | null): {type: "FeatureCollection"; features: MapPointFeature[]} {
  return {
    type: "FeatureCollection",
    features: layer.points
      .filter(drawable)
      .map((point, index) => ({
        type: "Feature", id: index,
        geometry: {type: "Point", coordinates: [point.longitude, point.latitude]},
        properties: {key: point.id, label: point.label, approximate: point.approximate ?? false, selected: point.id === selected},
      })),
  };
}

/** [[west, south], [east, north]] around every point, or null when there is none. */
export function pointBounds(layers: readonly MapLayer[]): [[number, number], [number, number]] | null {
  let south = Infinity, north = -Infinity;
  const longitudes: number[] = [];
  for (const layer of layers) {
    for (const point of layer.points) {
      if (!drawable(point)) continue;
      longitudes.push(point.longitude);
      south = Math.min(south, point.latitude); north = Math.max(north, point.latitude);
    }
  }
  if (!longitudes.length) return null;
  // The narrowest span that holds every longitude leaves out the widest gap between neighbours, which may be the
  // one across the antimeridian or any other. Points at +179.9 and -179.9 are 0.2 degrees apart, not 359.8.
  longitudes.sort((a, b) => a - b);
  let gap = longitudes[0] + 360 - longitudes[longitudes.length - 1], start = 0;
  for (let i = 1; i < longitudes.length; i++) {
    if (longitudes[i] - longitudes[i - 1] > gap) { gap = longitudes[i] - longitudes[i - 1]; start = i; }
  }
  const west = longitudes[start];
  const east = longitudes[(start + longitudes.length - 1) % longitudes.length];
  // East past 180 crosses the antimeridian; MapLibre bounds take a longitude beyond 180 for that.
  return [[west, south], [east < west ? east + 360 : east, north]];
}

/** Which layers to add to the map and which to take off, from the ids on it and the layers wanted now. */
export function layerChanges(shown: ReadonlySet<string>, wanted: readonly MapLayer[]): {add: MapLayer[]; remove: string[]} {
  const ids = new Set(wanted.map(layer => layer.id));
  return {add: wanted.filter(layer => !shown.has(layer.id)), remove: [...shown].filter(id => !ids.has(id))};
}
