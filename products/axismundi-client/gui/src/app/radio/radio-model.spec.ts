import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { DEFAULT_SETTINGS, packetRow, prependPacket, readSettings, validRange,
  type LineEvent, type PacketRow, type Preset, type StatusEvent } from "./radio-model.ts";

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
  assert.equal(row.label, "Position");
  assert.equal(row.summary, "49.0583, -72.0292");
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
