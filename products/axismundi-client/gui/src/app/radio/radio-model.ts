export type Region = "asia" | "europe" | "northAmerica" | "southAmerica" | "oceania" | "worldwide";
export type Preset = {region: Region; label: string; host: string};
export type Range = {lat: number; lon: number; km: number};
export type Settings = Range & {region: Region};

export const SETTINGS_KEY = "axismundi.radio";
export const DEFAULT_SETTINGS: Settings = {region: "asia", lat: 35.18, lon: 129.08, km: 50};
const REGIONS: readonly Region[] = ["asia", "europe", "northAmerica", "southAmerica", "oceania", "worldwide"];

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

type Kind =
  | {type: "position"; messaging: boolean; timestamp: string | null; compressed: boolean; ambiguous: boolean;
      coords: {latitude: number; longitude: number} | null; symbolTable: string | null; symbol: string | null; comment: string}
  | {type: "status"; text: string; timestamp: string | null}
  | {type: "message"; addressee: string; text: string; id: string | null}
  | {type: "ack" | "rej"; addressee: string; id: string}
  | {type: "micE" | "object" | "item" | "weather" | "rawGps" | "telemetry" | "thirdParty" | "capabilities" | "query" | "other" | "unparsed"};

export type Packet = {raw: string; lossy: boolean; truncated: boolean; source: string; destination: string;
  path: string[]; info: string; kind: Kind};
export type LineEvent = {sessionId: string; line: {type: "packet"; packet: Packet}
  | {type: "comment"; text: string} | {type: "loginResponse"; call: string; verified: boolean; server: string}};
export type StatusEvent = {sessionId: string; state: "connecting" | "connected" | "loggedIn" | "disconnected" | "refused" | "error";
  server?: string; verified?: boolean; error?: string};
export type PacketRow = {id: number; received: number; packet: Packet; label: string; summary: string};

const LABELS: Record<Kind["type"], string> = {
  position: "Position", status: "Status", message: "Message", ack: "Acknowledgment", rej: "Rejection",
  micE: "Mic-E", object: "Object", item: "Item", weather: "Weather", rawGps: "Raw GPS", telemetry: "Telemetry",
  thirdParty: "Third party", capabilities: "Capabilities", query: "Query", other: "Other", unparsed: "Unparsed",
};

export function packetRow(packet: Packet, id: number, received: number): PacketRow {
  const kind = packet.kind;
  let summary = packet.info || packet.raw;
  if (kind.type === "position" && kind.coords) {
    summary = `${kind.coords.latitude.toFixed(4)}, ${kind.coords.longitude.toFixed(4)}${kind.ambiguous ? " (approx.)" : ""}`;
  } else if (kind.type === "message") summary = `${kind.addressee}: ${kind.text}`;
  else if (kind.type === "ack" || kind.type === "rej") summary = `${kind.addressee}: ${kind.id}`;
  else if (kind.type === "status") summary = kind.text;
  return {id, received, packet, label: LABELS[kind.type], summary: summary.slice(0, 160)};
}

export function prependPacket(rows: readonly PacketRow[], row: PacketRow): PacketRow[] {
  return [row, ...rows.slice(0, 499)];
}
