import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { addToStations, readBasemap, readMapTheme, readProjection, stationPoints, DEFAULT_SETTINGS, heardAgo, originLabel, packetRow, prependPacket, readSettings, stationsByRecency, STATION_LIMIT, validRange,
  type LineEvent, type Packet, type PacketRow, type Preset, type Station, type StatusEvent } from "./radio-model.ts";

const fixture = JSON.parse(readFileSync(new URL("./radio-line.fixture.json", import.meta.url), "utf8")) as {
  regions: Preset[]; status: StatusEvent; line: LineEvent;
};

test("Rust presets and login status keep their IPC names", () => {
  assert.deepEqual(fixture.regions.map(region => region.region), ["asia", "europe", "northAmerica", "southAmerica", "oceania", "worldwide"]);
  assert.equal(fixture.regions.at(-1)?.host, "rotate.aprs2.net");
  assert.deepEqual(fixture.status, {sessionId: "test", state: "loggedIn", server: "T2TEST", verified: false});
});

test("a received Rust packet keeps its details and the newest 500 rows win", () => {
  assert.equal(fixture.line.sessionId, "test");
  const line = fixture.line.line;
  assert.equal(line.type, "packet");
  if (line.type !== "packet") assert.fail();
  const row = packetRow(line.packet, 0, 0);
  assert.equal(row.label, "Position report");
  assert.equal(row.summary, "49.0583, -72.0292 · Test");
  assert.equal(originLabel(row.packet.origin), "Sent over the internet");
  assert.deepEqual(row.packet.path, ["TCPIP*", "qAC", "T2TEST"]);
  assert.match(row.packet.raw, /^TEST1>/);
  let rows: PacketRow[] = [];
  for (let id = 0; id <= 500; id++) rows = prependPacket(rows, {...row, id});
  assert.equal(rows.length, 500);
  assert.equal(rows[0]?.id, 500);
  assert.equal(rows.at(-1)?.id, 1);
});

test("range and stored settings reject invalid numbers and unknown presets", () => {
  assert.deepEqual(readSettings("{"), DEFAULT_SETTINGS);
  assert.deepEqual(readSettings('{"lat":12,"lon":-34,"km":2,"region":"worldwide"}'), {lat: 12, lon: -34, km: 2, region: "worldwide"});
  assert.equal(readSettings('{"lat":12,"lon":-34,"km":2,"region":"custom"}').region, "asia");
  for (const input of [{lat: Infinity, lon: 0, km: 1}, {lat: 0, lon: 181, km: 1},
    {lat: 0, lon: 0, km: 1.5}, {lat: 0, lon: 0, km: 501}, {lat: null, lon: 0, km: 1}]) {
    assert.equal(validRange(input), false);
  }
});

const base = (): Packet => {
  const line = fixture.line.line;
  if (line.type !== "packet") assert.fail();
  return line.packet;
};
const at = (packet: Packet, id: number, received = id) => packetRow(packet, id, received);

test("packets read as words: telemetry definitions, objects and q constructs", () => {
  const message = {...base(), kind: {type: "message" as const, addressee: "ER-DS5NFO", text: "UNIT.RX Erlang,TX Erlang", id: null}};
  assert.equal(at(message, 1).label, "Telemetry definition");
  assert.equal(at({...message, kind: {...message.kind, addressee: "BLN3", text: "Snow expected"}}, 2).label, "Bulletin");
  assert.equal(at({...message, kind: {...message.kind, text: "Hello"}}, 3).summary, "To ER-DS5NFO: Hello");
  const report = {coords: {latitude: 35.2263, longitude: 128.5725}, compressed: false, ambiguous: false, symbolTable: "1", symbol: "0", comment: "438.980MHz"};
  const object = at({...base(), kind: {type: "object", name: "ER-DS5NFO", live: true, timestamp: "111111z", report}}, 4);
  assert.equal(object.label, "Object");
  assert.equal(object.summary, "ER-DS5NFO · 35.2263, 128.5725 · 438.980MHz");
  assert.equal(originLabel({type: "radio", igate: "HL5ABC-10"}), "Heard on radio · HL5ABC-10");
  assert.equal(originLabel({type: "unknown"}), null);
});

test("stations fold packets by sender, keep the last position and status, and objects stand alone", () => {
  const position = base();
  const status = {...base(), info: ">On the air", kind: {type: "status" as const, text: "On the air", timestamp: null}};
  const report = {coords: {latitude: 35.2263, longitude: 128.5725}, compressed: false, ambiguous: false, symbolTable: "1", symbol: "0", comment: ""};
  const object = {...base(), kind: {type: "object" as const, name: "ER-REPEAT", live: true, timestamp: "111111z", report}};
  let stations: ReadonlyMap<string, Station> = new Map();
  for (const [id, packet] of [position, status, object].entries()) stations = addToStations(stations, at(packet, id, id * 1000));
  const list = stationsByRecency(stations);
  assert.deepEqual(list.map(s => s.name), ["ER-REPEAT", "TEST1"]);
  const test1 = list[1]!;
  assert.equal(test1.count, 2);
  assert.equal(test1.status?.text, "On the air");
  assert.equal(test1.position?.coords.latitude.toFixed(4), "49.0583");
  assert.equal(list[0]!.by, "TEST1");
  for (let id = 0; id <= STATION_LIMIT; id++) stations = addToStations(stations, at({...position, source: `S${id}`}, 10 + id));
  assert.equal(stations.size, STATION_LIMIT);
  // Two earlier entries plus 501 new ones: TEST1, ER-REPEAT and S0 are the three least recently heard.
  assert.equal(stationsByRecency(stations).at(-1)?.name, "S1");
  assert.equal(stations.has("station:TEST1"), false);
  assert.equal(heardAgo(0, 30_000), "just now");
  assert.equal(heardAgo(0, 5 * 60_000), "5 min ago");
});

test("a removed Object or Item leaves Stations but its packet stays in Packets", () => {
  const report = {coords: {latitude: 35.2263, longitude: 128.5725}, compressed: false, ambiguous: false, symbolTable: "/", symbol: "-", comment: ""};
  const live = {...base(), kind: {type: "object" as const, name: "LEADER", live: true, timestamp: "092345z", report}};
  const killed = {...live, kind: {...live.kind, live: false}};
  const item = {...base(), kind: {type: "item" as const, name: "AID#2", live: false, report}};
  let stations: ReadonlyMap<string, Station> = new Map();
  let rows: PacketRow[] = [];
  for (const [id, packet] of [live, killed, item].entries()) {
    const row = at(packet, id);
    rows = prependPacket(rows, row);
    stations = addToStations(stations, row);
    if (id === 0) assert.equal(stations.has("object:LEADER"), true);
  }
  assert.equal(stations.has("object:LEADER"), false);
  assert.equal(stations.has("object:AID#2"), false);
  assert.deepEqual(rows.map(row => row.label), ["Item removed", "Object removed", "Object"]);
});

test("only stations with a position become map points, and the basemap choice defaults to OpenFreeMap", () => {
  const status = {...base(), source: "NOPOS", info: ">hi", kind: {type: "status" as const, text: "hi", timestamp: null}};
  let stations: ReadonlyMap<string, Station> = new Map();
  stations = addToStations(stations, at(base(), 1, 0));
  stations = addToStations(stations, at(status, 2, 0));
  const points = stationPoints(stationsByRecency(stations), 0);
  assert.deepEqual(points.map(p => [p.id, p.latitude.toFixed(4), p.approximate]), [["station:TEST1", "49.0583", false]]);
  assert.equal(readBasemap(null), "openfreemap");
  assert.equal(readBasemap("none"), "none");
  assert.equal(readBasemap("osm"), "openfreemap");
  assert.equal(readMapTheme(null), "app");
  assert.equal(readMapTheme("light"), "light");
  assert.equal(readMapTheme("night"), "app");
});

test("the map is flat unless the globe was chosen", () => {
  assert.equal(readProjection(null), "mercator");
  assert.equal(readProjection("globe"), "globe");
  assert.equal(readProjection("vertical-perspective"), "mercator");
});
