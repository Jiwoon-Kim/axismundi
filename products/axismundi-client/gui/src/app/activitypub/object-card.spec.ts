import assert from "node:assert/strict";
import { test } from "node:test";
import type { ItemView } from "./actor-list.ts";
import { cardKind, clock, contentMedia, coordinates, questionChoices } from "./object-card.ts";

const view = (fields: Partial<ItemView>): ItemView => ({
  id: "https://a.test/x", types: [], name: null, nameLang: null, nameMap: null, summary: null, summaryLang: null, summaryMap: null,
  preferredUsername: null, content: null, contentLang: null, contentMediaType: null, published: null, mediaRefs: [],
  url: null, actor: null, object: null, attributedTo: null, inReplyTo: null, updated: null, to: [], cc: [], audience: [],
  tags: [], ...fields,
});

test("the body follows the standard type; an unknown type keeps the text body", () => {
  const kind = (...types: string[]) => cardKind(view({types}));
  assert.equal(kind("Note"), "note");
  assert.equal(kind("Article"), "article");
  assert.equal(kind("Page"), "article");
  assert.equal(kind("Video"), "media");
  assert.equal(kind("Event"), "event");
  assert.equal(kind("Question"), "question");
  assert.equal(kind("Place"), "place");
  assert.equal(kind("Person"), "actor");
  assert.equal(kind("Relationship"), "note");
});

test("a duration reads as a clock, and anything else as given", () => {
  assert.equal(clock("PT2M30S"), "2:30");
  assert.equal(clock("PT1H2M3S"), "1:02:03");
  assert.equal(clock("P1D"), "P1D");
  assert.equal(clock(null), null);
});

test("a share is shown only when every choice states its count; anyOf is several choices", () => {
  const counted = questionChoices(view({oneOf: [{name: "A", totalItems: 6}, {name: "B", totalItems: 2}]}));
  assert.equal(counted.multiple, false);
  assert.deepEqual(counted.choices.map(choice => choice.percent), [75, 25]);
  const partial = questionChoices(view({anyOf: [{name: "One", totalItems: null}, {name: "Two", totalItems: 1}]}));
  assert.equal(partial.multiple, true);
  assert.deepEqual(partial.choices.map(choice => choice.percent), [null, null]);
});

test("a Place's coordinates, or its first located entry's", () => {
  assert.equal(coordinates(view({latitude: 35.1, longitude: 129.0})), "35.1, 129");
  assert.equal(coordinates(view({location: [{id: null, types: [], name: "x", latitude: 1, longitude: 2}]})), "1, 2");
  assert.equal(coordinates(view({})), null);
});

test("only Image, Video, Audio and Document read their url as media; a Note's url is never media", () => {
  const ref = {role: "url" as const, form: "link" as const, candidates: [
    {href: "https://a.test/p.jpg", mediaType: "image/jpeg", width: 8, height: 6, rel: [], name: null, hreflang: null}]};
  assert.deepEqual(contentMedia(view({types: ["Note"], mediaRefs: [ref]})), []);
  const [image] = contentMedia(view({types: ["Image"], mediaRefs: [ref]}));
  assert.equal(image.kind, "image");
  assert.equal(image.load, "https://a.test/p.jpg");
  const video = contentMedia(view({types: ["Video"], mediaRefs: [{...ref, candidates: [{...ref.candidates[0], href: "https://a.test/v.mp4", mediaType: "video/mp4"}]}]}));
  assert.equal(video[0].kind, "video");
  assert.equal(video[0].load, null);
});
