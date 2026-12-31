import type { MapPoint, MapProjection } from "../map/map-model";

export type Region = "asia" | "europe" | "northAmerica" | "southAmerica" | "oceania" | "worldwide";
export type Preset = {region: Region; label: string; host: string};
export type Range = {lat: number; lon: number; km: number};
export type Settings = Range & {region: Region};

export const SETTINGS_KEY = "axismundi.radio";
export const DEFAULT_SETTINGS: Settings = {region: "asia", lat: 35.18, lon: 129.08, km: 50};
const REGIONS: readonly Region[] = ["asia", "europe", "northAmerica", "southAmerica", "oceania", "worldwide"];
/** Packets kept in memory for the Packets view. */
export const PACKET_LIMIT = 500;
/** Stations kept in memory; the least recently heard is forgotten first. */
export const STATION_LIMIT = 500;

export function validRange(value: {lat?: unknown; lon?: unknown; km?: unknown}): value is Range {
  return typeof value.lat === "number" && value.lat >= -90 && value.lat <= 90
    && typeof value.lon === "number" && value.lon >= -180 && value.lon <= 180
    && typeof value.km === "number" && Number.isInteger(value.km) && value.km >= 1 && value.km <= 500;
}

export function readSettings(raw: string | null): Settings {
  try {
    const value = JSON.parse(raw ?? "null") as Partial<Settings> | null;
    const savedRegion = value?.region;
    if (value && validRange(value)) {
      return {lat: value.lat, lon: value.lon, km: value.km,
        region: REGIONS.find(region => region === savedRegion) ?? DEFAULT_SETTINGS.region};
    }
  } catch { /* Use the initial settings for malformed JSON. */ }
  return {...DEFAULT_SETTINGS};
}

export type Coordinates = {latitude: number; longitude: number};
export type Report = {coords: Coordinates | null; compressed: boolean; ambiguous: boolean;
  symbolTable: string | null; symbol: string | null; comment: string};

type Kind =
  | {type: "position"; messaging: boolean; timestamp: string | null; report: Report}
  | {type: "object"; name: string; live: boolean; timestamp: string; report: Report}
  | {type: "item"; name: string; live: boolean; report: Report}
  | {type: "status"; text: string; timestamp: string | null}
  | {type: "message"; addressee: string; text: string; id: string | null}
  | {type: "ack" | "rej"; addressee: string; id: string}
  | {type: "micE" | "weather" | "rawGps" | "telemetry" | "thirdParty" | "capabilities" | "query" | "unparsed"}
  | {type: "other"; identifier: string | null};

/** Read from the q construct in the path by core (aprs-is.net/q.aspx). */
export type Origin =
  | {type: "radio"; igate: string}
  | {type: "internet"; server: string}
  | {type: "gateway"; via: string}
  | {type: "unknown"};

export type Packet = {raw: string; lossy: boolean; truncated: boolean; source: string; destination: string;
  path: string[]; info: string; kind: Kind; origin: Origin};
export type LineEvent = {sessionId: string; line: {type: "packet"; packet: Packet}
  | {type: "comment"; text: string} | {type: "loginResponse"; call: string; verified: boolean; server: string}};
export type StatusEvent = {sessionId: string; state: "connecting" | "connected" | "loggedIn" | "disconnected" | "refused" | "error";
  server?: string; verified?: boolean; error?: string};

/** What a packet says, in words: `label` names the kind of report, `summary` is its content. */
export type Reading = {label: string; summary: string; coords: Coordinates | null; approximate: boolean};
export type PacketRow = Reading & {id: number; received: number; packet: Packet};

/** APRS 1.2 chapter 13: telemetry parameters are defined by messages addressed to the telemetry station. */
const TELEMETRY_DEFINITION = /^(PARM|UNIT|EQNS|BITS)\./;

export function read(packet: Packet): Reading {
  const kind = packet.kind;
  const place = (report: Report) => report.coords
    ? `${report.coords.latitude.toFixed(4)}, ${report.coords.longitude.toFixed(4)}${report.ambiguous ? " (approx.)" : ""}`
    : report.compressed ? "Compressed position (not decoded)" : "Position not readable";
  const reading = (label: string, summary: string, report?: Report): Reading =>
    ({label, summary, coords: report?.coords ?? null, approximate: report?.ambiguous ?? false});
  switch (kind.type) {
    case "position": return reading("Position report", [place(kind.report), kind.report.comment.trim()].filter(Boolean).join(" · "), kind.report);
    case "object": return reading(kind.live ? "Object" : "Object removed",
      [kind.name, place(kind.report), kind.report.comment.trim()].filter(Boolean).join(" · "), kind.report);
    case "item": return reading(kind.live ? "Item" : "Item removed",
      [kind.name, place(kind.report), kind.report.comment.trim()].filter(Boolean).join(" · "), kind.report);
    case "status": return reading("Status", kind.text);
    case "message":
      return TELEMETRY_DEFINITION.test(kind.text)
        ? reading("Telemetry definition", `For ${kind.addressee}: ${kind.text}`)
        : reading(kind.addressee.startsWith("BLN") ? "Bulletin" : "Message", `To ${kind.addressee}: ${kind.text}`);
    case "ack": return reading("Message acknowledged", `${kind.addressee} · #${kind.id}`);
    case "rej": return reading("Message rejected", `${kind.addressee} · #${kind.id}`);
    case "telemetry": return reading("Telemetry values", packet.info.slice(1));
    // Mic-E packs the position into the destination field; until it is decoded the bytes mean nothing to a reader.
    case "micE": return reading("Position report (Mic-E)", "Not decoded yet");
    case "weather": return reading("Weather report", packet.info);
    case "rawGps": return reading("Raw GPS data", packet.info);
    case "thirdParty": return reading("Relayed packet", packet.info.slice(1));
    case "capabilities": return reading("Station capabilities", packet.info.slice(1));
    case "query": return reading("Query", packet.info);
    case "other": return reading("Other", packet.info);
    case "unparsed": return reading("Not readable", packet.raw);
  }
}

export function packetRow(packet: Packet, id: number, received: number): PacketRow {
  const reading = read(packet);
  return {...reading, summary: reading.summary.slice(0, 200), id, received, packet};
}

export function prependPacket(rows: readonly PacketRow[], row: PacketRow): PacketRow[] {
  return [row, ...rows.slice(0, PACKET_LIMIT - 1)];
}

/** How a station's packets have been reaching APRS-IS, newest first. */
export function originLabel(origin: Origin): string | null {
  switch (origin.type) {
    case "radio": return `Heard on radio · ${origin.igate}`;
    case "internet": return "Sent over the internet";
    case "gateway": return `Via ${origin.via}`;
    case "unknown": return null;
  }
}

/**
 * One sender, or one Object/Item named by its sender. Objects are their own entries because they describe a
 * thing (a repeater, an event) at its own place, not the station that announces them.
 */
export type Station = {
  key: string; name: string; kind: "station" | "object"; by: string | null;
  heard: number; count: number; last: PacketRow;
  position: {coords: Coordinates; approximate: boolean; at: number} | null;
  status: {text: string; at: number} | null;
};

export function stationKey(packet: Packet): {key: string; name: string; kind: Station["kind"]; by: string | null} {
  const kind = packet.kind;
  if (kind.type === "object" || kind.type === "item") return {key: `object:${kind.name}`, name: kind.name, kind: "object", by: packet.source};
  return {key: `station:${packet.source}`, name: packet.source, kind: "station", by: null};
}

/**
 * Folds a received row into the station list (a new Map, so a signal sees the change). A killed Object or Item
 * (APRS 1.2 chapter 11, `_`) leaves the list, so its last position is not shown as current; the packet itself
 * stays in the Packets view.
 */
export function addToStations(stations: ReadonlyMap<string, Station>, row: PacketRow): Map<string, Station> {
  const next = new Map(stations);
  if (!row.packet.source) return next;
  const id = stationKey(row.packet);
  const kind = row.packet.kind;
  if ((kind.type === "object" || kind.type === "item") && !kind.live) {
    next.delete(id.key);
    return next;
  }
  const before = next.get(id.key);
  const status = row.packet.kind.type === "status" ? {text: row.packet.kind.text, at: row.received} : before?.status ?? null;
  const position = row.coords ? {coords: row.coords, approximate: row.approximate, at: row.received} : before?.position ?? null;
  next.delete(id.key);
  next.set(id.key, {...id, heard: row.received, count: (before?.count ?? 0) + 1, last: row, position, status});
  // Insertion order is recency: the first key is the least recently heard.
  while (next.size > STATION_LIMIT) next.delete(next.keys().next().value!);
  return next;
}

export function stationsByRecency(stations: ReadonlyMap<string, Station>): Station[] {
  return [...stations.values()].reverse();
}

export function heardAgo(at: number, now: number): string {
  const seconds = Math.max(0, Math.round((now - at) / 1000));
  if (seconds < 60) return "just now";
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return `${minutes} min ago`;
  return `${Math.round(minutes / 60)} h ago`;
}

/** Where the Map tab draws its points. The online basemap is this route's choice, not the shared viewer's default. */
export type RadioBasemap = "openfreemap" | "none";
export const BASEMAP_KEY = "axismundi.radio.basemap";
export function readBasemap(raw: string | null): RadioBasemap {
  return raw === "none" ? "none" : "openfreemap";
}

/** Light or dark map, separate from the app theme: a dark app may still want a light map. */
export type MapTheme = "app" | "light" | "dark";
export const MAP_THEME_KEY = "axismundi.radio.mapTheme";
export function readMapTheme(raw: string | null): MapTheme {
  return raw === "light" || raw === "dark" ? raw : "app";
}

export const PROJECTION_KEY = "axismundi.radio.projection";
/** Flat by default: reading the stations of one region is easier on a flat map. */
export function readProjection(raw: string | null): MapProjection {
  return raw === "globe" ? "globe" : "mercator";
}

/** Stations with a position, as points for the shared map viewer. */
export function stationPoints(stations: readonly Station[], now: number): MapPoint[] {
  return stations.flatMap(station => station.position ? [{
    id: station.key,
    latitude: station.position.coords.latitude,
    longitude: station.position.coords.longitude,
    label: station.kind === "object" ? `${station.name} (object by ${station.by})` : station.name,
    detail: `${station.last.label} · ${heardAgo(station.heard, now)}`,
    approximate: station.position.approximate,
  }] : []);
}
