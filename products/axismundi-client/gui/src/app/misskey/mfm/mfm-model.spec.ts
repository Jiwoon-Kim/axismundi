import { test } from "node:test";
import assert from "node:assert/strict";
import { emojiObjectUrl, emojiUrl, sharedRead, httpUrl, mentionText, parseMfm, urlParts, urlsOf } from "./mfm-model.ts";

test("mfm-js reads bold, links, mentions, tags, emoji and functions", () => {
  const nodes = parseMfm("A **bold** word, @alice and @carol@other.test, #tag :blobcat: $[spin turning] [site](https://example.org) https://m.test/notes/1");
  const types = JSON.stringify(nodes.map(node => node.type));
  for (const type of ["bold", "mention", "hashtag", "emojiCode", "fn", "link", "url"]) assert.ok(types.includes(`"${type}"`), type);
  const fn = nodes.find(node => node.type === "fn")!;
  assert.deepEqual(fn.children?.map(child => child.type === "text" ? child.props.text : child.type), ["turning"], "a function keeps its text");
});

test("a name reads only text and emoji", () => {
  assert.deepEqual(parseMfm("Bob **B** :blobcat:", true).map(node => node.type), ["text", "emojiCode"]);
});

test("links open only over http and https without credentials", () => {
  assert.equal(httpUrl("https://example.org/a")?.host, "example.org");
  assert.equal(httpUrl("javascript:alert(1)"), null);
  assert.equal(httpUrl("https://user:pass@example.org/"), null);
  assert.equal(httpUrl("file:///C:/x"), null);
  assert.deepEqual(urlParts("https://example.org:8443/a%20b?q=1#h"), {schema: "https:", hostname: "example.org", port: "8443", rest: "/a b?q=1#h"});
  assert.deepEqual(urlParts("https://example.org/"), {schema: "https:", hostname: "example.org", port: "", rest: ""});
});

test("a mention without a host is on the author's server", () => {
  assert.equal(mentionText({username: "alice", host: null}, {host: null}, "m.test"), "@alice");
  assert.equal(mentionText({username: "alice", host: null}, {host: "other.test"}, "m.test"), "@alice@other.test");
  assert.equal(mentionText({username: "alice", host: "m.test"}, {host: null}, "m.test"), "@alice", "this server's host is left out");
});

test("custom emoji: the local list for a local author, the note's own for a remote one", () => {
  const local = new Map([["blobcat", "https://m.test/files/blobcat"]]);
  assert.equal(emojiUrl("blobcat", {host: null}, {}, local), "https://m.test/files/blobcat");
  assert.equal(emojiUrl("blobcat", {host: "other.test"}, {}, local), null, "a remote author's emoji is not looked up locally");
  assert.equal(emojiUrl("party", {host: "other.test"}, {party: "https://other.test/e/party.png"}, local), "https://other.test/e/party.png");
  assert.equal(emojiUrl("bad", {host: "other.test"}, {bad: "javascript:x"}, local), null);
  assert.equal(emojiUrl("none", {host: null}, {}, local), null);
});

test("URLs counted once each, a fragment apart; silent links not at all", () => {
  assert.deepEqual(urlsOf(parseMfm("https://a.test/x https://a.test/x#y [b](https://b.test) ?[c](https://c.test)")), ["https://a.test/x", "https://b.test"]);
});

test("an emoji image read after its view closed makes no object URL", async () => {
  const made: string[] = [], create = URL.createObjectURL;
  URL.createObjectURL = (blob: Blob) => { const url = `blob:test/${made.length}`; made.push(url); return url; };
  try {
    let answer!: (bytes: ArrayBuffer) => void;
    const closing = new AbortController();
    const pending = emojiObjectUrl(() => new Promise(done => { answer = done; }), closing.signal);
    closing.abort();
    answer(new ArrayBuffer(4));
    assert.equal(await pending, null);
    assert.deepEqual(made, [], "nothing to revoke later");
    assert.equal(await emojiObjectUrl(async () => new ArrayBuffer(4), new AbortController().signal), "blob:test/0");
  } finally { URL.createObjectURL = create; }
});

test("the same image is read once while it is being read, and again after", async () => {
  const pending = new Map<string, Promise<number>>();
  let reads = 0, answer!: (value: number) => void;
  const start = () => { reads++; return new Promise<number>(done => { answer = done; }); };
  const a = sharedRead(pending, "1 https://m.test/e", start), b = sharedRead(pending, "1 https://m.test/e", start);
  assert.equal(reads, 1);
  sharedRead(pending, "2 https://m.test/e", async () => { reads++; return 0; });
  assert.equal(reads, 2, "another connection reads for itself");
  answer(7);
  assert.deepEqual(await Promise.all([a, b]), [7, 7]);
  assert.equal(pending.has("1 https://m.test/e"), false);
  await sharedRead(pending, "1 https://m.test/e", async () => { reads++; return 8; });
  assert.equal(reads, 3);
});
