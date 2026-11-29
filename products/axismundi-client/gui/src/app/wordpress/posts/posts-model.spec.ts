import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type FeaturedMedia, type PostItem, type PostPage, type WpType, LIST_FIELDS, authorIds, featuredIds, postAuthor,
  pageTermIds, readableTypes, rowTerms, statusChoices, statusLabel, termFields, termGroups, webLink } from "./posts-model.ts";

const fixture: {types: WpType[]; list: PostPage; portfolioList: PostPage; portfolioGet: PostItem; featuredMedia: FeaturedMedia[];
  authors: {id: number; name: string}[]} =
  JSON.parse(readFileSync(new URL("posts.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.deepEqual(fixture.types.map(type => [type.slug, type.rest_base]), [["jetpack-portfolio", "jetpack-portfolio"], ["post", "posts"]]);
  assert.equal(fixture.portfolioList.items[0].type, "jetpack-portfolio");
  assert.equal(fixture.portfolioGet.content?.rendered, "<p>Project</p>");
  assert.equal(fixture.featuredMedia[0].id, 8);
});

test("navigation is advertised and readable here, in the app's order", () => {
  assert.deepEqual(readableTypes(fixture.types).map(type => type.label), ["Posts", "Portfolio"]);
  // A site without Jetpack Portfolio (wp-env): no Portfolio entry. Pages are advertised but not read here.
  const plain = fixture.types.filter(type => type.slug === "post").concat({...fixture.types[1], slug: "page", rest_base: "pages"});
  assert.deepEqual(readableTypes(plain).map(type => type.slug), ["post"]);
  assert.deepEqual(readableTypes([]), []);
});

test("a row asks for its fields only; the body comes with the post", () => {
  assert.ok(!LIST_FIELDS.split(",").includes("content"));
  for (const field of ["title", "excerpt", "featured_media", "status", "date", "link"]) assert.ok(LIST_FIELDS.includes(field));
});

test("featured ids are unique and positive, for one request", () => {
  assert.deepEqual(featuredIds([{id: 1, featured_media: 8}, {id: 2, featured_media: 0}, {id: 3, featured_media: 8}, {id: 4}, {id: 5, featured_media: 9}]),
    [8, 9]);
});

test("only an explicit false narrows the status chips", () => {
  assert.equal(statusChoices(false).length, 1);
  assert.equal(statusChoices(null).length, 6);
  assert.equal(statusChoices(true).length, 6);
  assert.equal(statusLabel("draft"), "Draft");
  assert.equal(statusLabel("future"), "Scheduled");
  assert.equal(statusLabel("custom"), "custom");
});

test("only http(s) links leave the app", () => {
  assert.equal(webLink("https://designbusan.ai.kr/portfolio/diptyque-ppt/"), "https://designbusan.ai.kr/portfolio/diptyque-ppt/");
  assert.equal(webLink("javascript:alert(1)"), null);
  assert.equal(webLink(undefined), null);
});

test("the author and the terms come from the post's embeds; a missing author is no name, not an error", () => {
  assert.equal(postAuthor(fixture.portfolioGet)?.name, "Editor");
  assert.equal(postAuthor({id: 1, _embedded: {author: [null]}}), null);
  assert.equal(postAuthor(null), null);
  assert.deepEqual(fixture.authors, [{id: 7, name: "Editor"}]);
  assert.deepEqual(authorIds([{id: 1, author: 7}, {id: 2, author: 7}, {id: 3, author: 0}, {id: 4}]), [7]);
  assert.ok(LIST_FIELDS.split(",").includes("author"));
});

test("terms are grouped by taxonomy and named by wp_taxonomies, the slug until it answers", () => {
  const post: PostItem = {id: 1, _embedded: {"wp:term": [
    [{id: 3, name: "Bing", taxonomy: "jetpack-portfolio-type"}],
    [],
    [{id: 5, name: "AI", taxonomy: "jetpack-portfolio-tag"}, {id: 6, name: "Art", taxonomy: "jetpack-portfolio-tag"}],
  ]}};
  assert.deepEqual(termGroups(post, null).map(group => [group.label, group.terms.map(term => term.name)]),
    [["jetpack-portfolio-type", ["Bing"]], ["jetpack-portfolio-tag", ["AI", "Art"]]]);
  assert.deepEqual(termGroups(post, {"jetpack-portfolio-type": {name: "프로젝트 형식"}}).map(group => group.label),
    ["프로젝트 형식", "jetpack-portfolio-tag"]);
  assert.deepEqual(termGroups(fixture.portfolioGet, null).map(group => group.taxonomy), ["jetpack-portfolio-type"]);
  assert.deepEqual(termGroups(null, null), []);
});

test("list rows: term fields from rest_base, ids per taxonomy for one lookup each, one line of named terms", () => {
  const taxonomies = {category: {name: "Categories", rest_base: "categories"}, post_tag: {name: "Tags", rest_base: "tags"},
    odd: {name: "Odd", rest_base: "bad/base"}};
  assert.deepEqual(termFields(taxonomies), ["categories", "tags"]);
  assert.deepEqual(termFields(null), []);
  const items = [{id: 1, categories: [3, 4], tags: [9]}, {id: 2, categories: [3], tags: []}, {id: 3}] as PostItem[];
  assert.deepEqual([...pageTermIds(items, taxonomies)], [["category", [3, 4]], ["post_tag", [9]]]);
  const names = new Map([["category 3", "docs"], ["post_tag 9", "ai"]]);
  // Category 4 has no name yet: not shown, but counted, so the row says there is more.
  assert.deepEqual(rowTerms(items[0], taxonomies, names), {shown: [{taxonomy: "category", id: 3, name: "docs"},
    {taxonomy: "post_tag", id: 9, name: "ai"}], more: 1});
  assert.deepEqual(rowTerms(items[0], taxonomies, names, 1).more, 2);
  assert.deepEqual(rowTerms(items[2], taxonomies, names), {shown: [], more: 0});
});
