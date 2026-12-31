import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync, readdirSync } from "node:fs";
import test from "node:test";
import { UNICODE_GROUPS, groupItems, hasSkinTone, searchUnicode, subgroupLabel, subgroupRuns } from "./unicode-catalogue-model.ts";

const COPY = new URL("../../assets/emoji/unicode/", import.meta.url);
const SOURCE = new URL("../../../../../wordpress/plugins/axismundi-emoji/assets/unicode/catalogue/", import.meta.url);
const sha256 = (url: URL) => createHash("sha256").update(readFileSync(url)).digest("hex");
const group = (file: string) => JSON.parse(readFileSync(new URL(`rgi-18.0/${file}`, COPY), "utf8"));

// The client bundles a copy of the emoji plugin's catalogue. A second copy drifts unless something checks it.
test("the bundled catalogue is the emoji plugin's, file for file and byte for byte", () => {
  const files = readdirSync(new URL("rgi-18.0/", SOURCE)).sort();
  assert.deepEqual(readdirSync(new URL("rgi-18.0/", COPY)).sort(), files);
  for (const file of files) assert.equal(sha256(new URL(`rgi-18.0/${file}`, COPY)), sha256(new URL(`rgi-18.0/${file}`, SOURCE)), file);
  assert.equal(sha256(new URL("rgi-18.0.LICENSE.txt", COPY)), sha256(new URL("rgi-18.0.LICENSE.txt", SOURCE)));
});

test("the groups are the catalogue's, in its order, each file holding its own group", () => {
  assert.deepEqual(UNICODE_GROUPS.map(g => g.file).sort(), readdirSync(new URL("rgi-18.0/", COPY)).sort());
  for (const {name, file} of UNICODE_GROUPS) assert.equal(group(file).group, name);
});

test("a group's items leave out toned variants and keep every other sequence whole", () => {
  const people = groupItems(group("people-and-body.json"));
  assert.ok(people.length > 300 && people.every(item => !hasSkinTone(item.emoji)));
  const family = "\u{1F468}\u200D\u{1F469}\u200D\u{1F467}\u200D\u{1F466}";
  assert.ok(people.some(item => item.emoji === family), "a ZWJ family stays one sequence");
  assert.equal(hasSkinTone("\u{1F468}\u{1F3FB}\u200D\u{1F469}\u{1F3FD}"), true);
  const flags = groupItems(group("flags.json"));
  assert.ok(flags.some(item => item.name === "flag: Scotland"), "subdivision flags are there");
  const smileys = groupItems(group("smileys-and-emotion.json"));
  assert.ok(smileys.some(item => item.name === "cracking face"), "Emoji 18.0 is there");
  assert.ok(!people.some(item => item.name.startsWith("leftwards thumb sign:")), "an 18.0 toned variant is left out too");
  assert.deepEqual(groupItems({items: [{emoji: ""}, {name: "x"}, {emoji: "A", keywords: ["k", 3]}]}), [{emoji: "A", name: "", keywords: ["k"], subgroup: ""}]);
  assert.deepEqual(groupItems(null), []);
});

test("a group's subgroups, as headings, in the catalogue's order", () => {
  const runs = subgroupRuns(groupItems(group("flags.json")));
  assert.deepEqual(runs.map(r => [r.subgroup, r.label, r.items.length]),
    [["flag", "Flags", 8], ["country-flag", "Country and region flags", 259], ["subdivision-flag", "Subdivision flags", 3]]);
  assert.deepEqual(subgroupRuns(groupItems(group("smileys-and-emotion.json"))).slice(0, 2).map(r => r.label), ["Face smiling", "Face affection"]);
  for (const {file} of UNICODE_GROUPS) {
    const names = subgroupRuns(groupItems(group(file))).map(r => r.subgroup);
    assert.equal(new Set(names).size, names.length, `${file}: each subgroup is one run`);
  }
  assert.equal(subgroupLabel("arts & crafts"), "Arts & crafts");
  assert.equal(subgroupLabel("av-symbol"), "Audio and video");
});

test("the search: a name starting with the query, then a word or keyword, then anywhere", () => {
  const items = [{emoji: "1", name: "red heart", keywords: ["love"]}, {emoji: "2", name: "heart on fire", keywords: []},
    {emoji: "3", name: "sweetheart", keywords: []}, {emoji: "4", name: "dog", keywords: ["pet"]}];
  assert.deepEqual(searchUnicode(items, "heart").map(i => i.emoji), ["2", "1", "3"]);
  assert.deepEqual(searchUnicode(items, "LOVE").map(i => i.emoji), ["1"]);
  assert.deepEqual(searchUnicode(items, "x"), []);
  assert.equal(searchUnicode(Array.from({length: 300}, () => items[3]!), "dog").length, 200);
});
