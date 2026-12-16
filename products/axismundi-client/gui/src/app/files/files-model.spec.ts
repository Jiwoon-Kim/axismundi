import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { ROOT, shortWhen, accessLabel, batchReport, mayPreview, previewNote, type Preview, fileKind, folderTrail, moveBlocked, usageError, usageSummary, type Usage, endsFolder, folderSort, folderTree, holdsAllFolders, formatBytes, quotaLines, setFailure, uploadError, uploadOutcome, type Listing, type Quotas, type UploadResult } from "./files-model.ts";
import { copyBlocked, saveUploaded, type CopyResult, type FileNode, confirmedShares, sharedTrail, sharedCount, sharedLabel, ownerName, sharePlan, readers, type Owner, type People } from "./files-model.ts";
import { clearFinished, enqueue, settle, summary } from "../shell/upload-queue.ts";

const fixture: {listing: Listing; copy: Record<string, CopyResult>; upload: Record<string, UploadResult>; quota: Record<string, Quotas>; usage: Usage; preview: Record<string, Preview>; owners: Owner[]; people: Record<string, People>} =
  JSON.parse(readFileSync(new URL("files.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.equal(fixture.listing.nodes[0]["@type"], "File");
  assert.equal(fixture.listing.nodes[0].blobId, "stored");
  const rejected = fixture.upload.exists;
  assert.equal(rejected.kind, "rejected");
  assert.deepEqual(rejected.uploaded, {accountId: "a", parentId: null, name: "example.txt", blobId: "uploaded", mediaType: "text/plain", size: 8});
});

test("copy distinguishes success from a collision and compares ancestors only within an account", () => {
  assert.deepEqual(fixture.copy.copied, {kind: "copied", id: "copy"});
  assert.deepEqual(fixture.copy.exists, {kind: "rejected", error: {type: "alreadyExists", existingId: "file"}});
  const nodes = [{"@type":"Directory", id: "from", parentId: null, name: "Folder"}];
  assert.match(copyBlocked("child", [ROOT, "from", "child"], nodes, true)!, /inside itself/);
  assert.equal(copyBlocked("child", [ROOT, "from", "child"], nodes, false), null);
  assert.equal(copyBlocked(ROOT, [ROOT], nodes, true), null);
});

test("a resumed save only uploads again on explicit blobNotFound", async () => {
  let uploads = 0;
  const reupload = async () => { ++uploads; return fixture.upload.saved; };
  for (const original of [fixture.upload.saved, fixture.upload.unknown, fixture.upload.exists, fixture.upload.overQuota]) {
    assert.equal(await saveUploaded(async () => original, reupload), original);
  }
  await assert.rejects(saveUploaded(async () => { throw Error("transport"); }, reupload));
  assert.equal(uploads, 0);
  assert.equal(await saveUploaded(async () => ({kind: "rejected", error: {type: "blobNotFound"}}), reupload), fixture.upload.saved);
  assert.equal(uploads, 1);
});
test("an upload is done only when the server read it back; a lost answer is not a failure to resend", () => {
  assert.equal(uploadOutcome(fixture.upload.saved).state, "done");
  assert.equal(uploadOutcome(fixture.upload.exists).state, "conflict");
  assert.match(uploadOutcome(fixture.upload.overQuota).message!, /quota/);
  assert.equal(uploadOutcome(fixture.upload.unknown).state, "unknown");
  assert.match(uploadOutcome(fixture.upload.unknown).message!, /check the folder/);
  assert.equal(uploadOutcome(fixture.upload.needsRefresh).state, "unconfirmed");
});

test("the per-upload size limit and a full quota read differently", () => {
  assert.match(uploadError("This file is larger than the server accepts."), /per-file limit, not your storage/);
  assert.equal(uploadError("Attachment upload: HTTP 415."), "This server does not accept this type of file.");
  assert.doesNotMatch(uploadOutcome(fixture.upload.overQuota).message!, /per-file/);
});

test("storage shows only quotas that count files, says when one is shared, and every state reads", () => {
  assert.deepEqual(quotaLines(fixture.quota.available).map(line => line.text), ["8 B of 4.1 KB used — shared with Email"]);
  assert.match(quotaLines(fixture.quota.notApplicable)[0].text, /no storage quota/);
  assert.match(quotaLines(fixture.quota.failed)[0].text, /could not be read/);
});

test("folders sort first when the server can, and nothing is invented when it cannot", () => {
  assert.deepEqual(folderSort(["name", "nodeType", "tree"]).map(s => s.property), ["nodeType", "name"]);
  assert.deepEqual(folderSort(["name"]).map(s => s.property), ["name"]);
  assert.deepEqual(folderSort(["size"]), []);
});

test("set failures read as sentences", () => {
  assert.equal(setFailure({notDestroyed: {d: {type: "nodeHasChildren"}}}, "notDestroyed", "d"), "The folder is not empty.");
  assert.equal(setFailure({updated: {d: null}}, "notUpdated", "d"), null);
  assert.equal(formatBytes(50000000), "50.0 MB");
});

test("the upload queue keeps states apart and clears only what is finished", () => {
  let n = 0;
  let items = enqueue([], [{handle: "h1", name: "a", size: 1, type: "t"}, {handle: "h2", name: "b", size: 1, type: "t"}], () => `k${++n}`);
  items = settle(items, "k1", "done");
  items = settle(items, "k2", "unknown", "check");
  assert.deepEqual(summary(items), {active: 0, attention: 1, done: 1});
  assert.deepEqual(clearFinished(items).map(item => item.key), ["k2"]);
});

test("folder access reads as words, and a missing myRights says nothing", () => {
  const all = {mayRead: true, mayAddChildren: true, mayModifyContent: true, mayRename: true, mayDelete: true, maySetMetadata: true, mayShare: true};
  assert.equal(accessLabel(all), "Full access");
  assert.equal(accessLabel({mayRead: true}), "View only");
  assert.equal(accessLabel({mayRead: true, mayAddChildren: true}), "View, Add items");
  assert.equal(accessLabel({}), "No access");
  assert.equal(accessLabel(undefined), null);
});

test("a folder is marked shared only by its own grants that give something", () => {
  const dir = (shareWith?: Record<string, Record<string, boolean>> | null) => ({"@type": "Directory", id: "d", parentId: null, name: "d", shareWith});
  assert.equal(sharedCount(dir()), 0);
  assert.equal(sharedCount(dir(null)), 0);
  assert.equal(sharedCount(dir({})), 0);
  assert.equal(sharedCount(dir({P1: {mayRead: false}})), 0);
  assert.equal(sharedCount(dir({P1: {mayRead: true}, P2: {mayRead: true, mayShare: false}})), 2);
  assert.equal(sharedLabel(1), "Shared with 1 person");
  assert.equal(sharedLabel(2), "Shared with 2 people");
});

test("share shapes from the IPC fixture read as owners, people and a plan", () => {
  assert.equal(ownerName(fixture.owners, "b", "Account b"), "admin@example.org");
  assert.equal(ownerName(fixture.owners, "c", "Account c"), "Account c");
  assert.equal(ownerName(fixture.owners, "x", "Account x"), "Account x");
  const found = fixture.people["found"];
  assert.deepEqual(found.kind === "found" ? found.people.map(p => p.name) : null, ["me@example.org", "bob@example.org"]);
  assert.equal(fixture.people["refused"].kind, "refused");
  assert.equal(fixture.people["noDirectory"].kind, "noDirectory");
  assert.deepEqual(sharePlan(["P1", "P2"], ["P2", "P3"]), {add: ["P3"], remove: ["P1"]});
  assert.deepEqual(readers({"@type": "Directory", id: "d", parentId: null, name: "d", shareWith: {P1: {mayRead: true}, P2: {mayRead: false}}}), ["P1"]);
});

test("the folder tree shows only folders, unlisted ones as unknown, and stops at a cycle", () => {
  const dir = (id: string, parentId: string | null) => ({"@type": "Directory", id, parentId, name: id});
  const file = {"@type": "File", id: "f", parentId: null, name: "f"};
  const tree = folderTree(new Map([[ROOT, [dir("a", null), file, dir("b", null)]], ["a", [dir("c", "a")]], ["c", [dir("a", "c")]]]));
  assert.deepEqual(tree.children?.map(node => node.id), ["a", "b"]);
  assert.equal(tree.children?.[1].children, null);
  assert.deepEqual(tree.children?.[0].children?.[0].children, []);
  assert.equal(folderTree(new Map()).children, null);
  const cut = folderTree(new Map([[ROOT, [dir("a", null)]]]), new Set([ROOT]));
  assert.deepEqual(cut.children?.map(node => node.more ?? node.id), ["a", ROOT], "a tree read only in part says so");
});

test("a folder's subfolders are known once a file follows them in a folders-first sort", () => {
  const dir = {"@type": "Directory", id: "d", parentId: null, name: "d"};
  const file = {"@type": "File", id: "f", parentId: null, name: "f"};
  const byKind = [{property: "nodeType"}, {property: "name"}];
  assert.equal(holdsAllFolders([dir], true, []), true);
  assert.equal(holdsAllFolders([dir, file], false, byKind), true);
  assert.equal(holdsAllFolders([dir], false, byKind), false);
  assert.equal(holdsAllFolders([dir, file], false, [{property: "name"}]), false);
});

test("a short page ends the folder even when the server does not count", () => {
  assert.equal(endsFolder({nodes: [], position: 0, total: null, limit: 200}), true);
  assert.equal(endsFolder({nodes: Array(200), position: 0, total: null, limit: 200}), false);
  assert.equal(endsFolder({nodes: Array(100), position: 0, total: null, limit: 100}), false, "a server cap of 100 is not the end");
  assert.equal(endsFolder({nodes: Array(200), position: 200, total: 400, limit: 200}), true);
});

test("a file's icon and kind come from its media type, else from its extension", () => {
  const file = (name: string, mediaType?: string) => ({"@type": "File", id: "f", parentId: null, name, mediaType});
  assert.deepEqual(fileKind(file("a.mp4", "video/mp4")), {icon: "video_file", label: "Video"});
  assert.deepEqual(fileKind(file("x", "application/pdf")), {icon: "picture_as_pdf", label: "PDF"});
  assert.deepEqual(fileKind(file("x", "text/plain; charset=utf-8")), {icon: "description", label: "Text"});
  assert.deepEqual(fileKind(file("x", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet")).label, "Spreadsheet");
  assert.equal(fileKind(file("song.FLAC", "application/octet-stream")).icon, "audio_file", "octet-stream falls back to the extension");
  assert.equal(fileKind(file("photo.webp")).icon, "image");
  assert.deepEqual(fileKind(file("blob.bin")), {icon: "draft", label: "File"});
  assert.deepEqual(fileKind(file(".hidden")), {icon: "draft", label: "File"});
  assert.deepEqual(fileKind({"@type": "Directory", id: "d", parentId: null, name: "d"}), {icon: "folder", label: "Folder"});
  assert.equal(fileKind(file("x", "image/png")).label, "Image", "the declared type wins over the extension");
});

test("where a file is used says only what was checked, and leaves the file itself out", () => {
  const usage = fixture.usage;
  assert.deepEqual(usageSummary(usage, "file"), {
    lines: ["No other file shares its stored content", "Not attached to any email"], checked: "Checked: Files, Mail"});
  assert.deepEqual(usageSummary({blobId: "b", types: ["Email"], references: {Email: ["m1", "m2"]}}, "x"),
    {lines: ["Attached to 2 emails"], checked: "Checked: Mail"});
  assert.equal(usageSummary({blobId: "b", types: ["FileNode"], references: {FileNode: ["x", "y"]}}, "x").lines[0], "Also stored as 1 other file");
  assert.equal(usageError("Blob lookup is unavailable."), "This server does not say where files are used.");
  assert.equal(usageError("timed out"), "Could not check where this file is used.");
});

test("a move is blocked into the same folder or into a folder being moved", () => {
  const dir = (id: string, parentId: string | null) => ({"@type": "Directory", id, parentId, name: id});
  const file = {"@type": "File", id: "f", parentId: "a", name: "f"};
  const tree = folderTree(new Map([[ROOT, [dir("a", null), dir("b", null)]], ["a", [dir("c", "a")]]]), new Set(["a"]));
  assert.deepEqual(folderTrail(tree, "c"), [ROOT, "a", "c"]);
  assert.equal(folderTrail(tree, "zzz"), null);
  assert.equal(moveBlocked("a", [ROOT, "a"], [file], "a"), "The items are already in this folder.");
  assert.equal(moveBlocked("c", folderTrail(tree, "c"), [dir("a", null)], ROOT), "A folder cannot go inside itself.");
  assert.equal(moveBlocked("a", folderTrail(tree, "a"), [dir("a", null)], ROOT), "A folder cannot go inside itself.");
  assert.equal(moveBlocked("b", folderTrail(tree, "b"), [dir("a", null), file], ROOT), null);
});

test("a batch reports what succeeded and the first failure", () => {
  assert.equal(batchReport("Deleted", 3, []), "Deleted 3 items");
  assert.equal(batchReport("Moved", 1, []), "Moved 1 item");
  assert.equal(batchReport("Moved", 3, ["An item with this name is already here."]),
    "Moved 2 of 3 items. 1 failed: An item with this name is already here.");
});

test("previews are asked for images only, and every other answer reads as a sentence", () => {
  const file = (name: string, mediaType?: string) => ({"@type": "File", id: "f", parentId: null, name, mediaType, blobId: "b"});
  assert.equal(mayPreview(file("a.png")), true);
  assert.equal(mayPreview(file("a.mp4", "video/mp4")), false);
  assert.equal(mayPreview({...file("a.png"), blobId: undefined}), false);
  const notes = Object.fromEntries(Object.entries(fixture.preview).map(([key, preview]) => [key, previewNote(preview)]));
  assert.deepEqual(notes, {
    ready: null,
    unsupported: "No preview for this file type.",
    bytes: "No preview: larger than 20.0 MB.",
    pixels: "No preview: more than 40 megapixels.",
    memory: "No preview: the image is too large to open.",
    failed: "The preview could not be loaded.",
  });
});

test("a card says when in as few words as the date allows", () => {
  const now = new Date(2026, 10, 28, 15, 0);
  assert.equal(shortWhen(new Date(2026, 10, 28, 9, 5).toISOString(), now, "en-GB"), "9:05");
  assert.equal(shortWhen(new Date(2026, 6, 26, 9, 5).toISOString(), now, "en-GB"), "26 Jul");
  assert.equal(shortWhen(new Date(2024, 0, 4).toISOString(), now, "en-GB"), "4 Jan 2024");
  assert.equal(shortWhen(undefined, now), "");
  assert.equal(shortWhen("not a date", now), "");
});

// --- §4b: confirmed shared folders, no guessing -------------------------------------------------------
{
  const dir = (id: string, mayRead: boolean | undefined, parentId: string | null = null): FileNode =>
    ({"@type": "Directory", id, parentId, name: id, ...(mayRead === undefined ? {} : {myRights: {mayRead}})});
  const file = (id: string): FileNode => ({"@type": "File", id, parentId: null, name: id});
  const tree: Record<string, FileNode[]> = {
    home: [dir("alice", false, "home")],
    alice: [dir("shared", false, "alice"), dir("private", false, "alice"), dir("open", true, "alice")],
    shared: [dir("forBob", true, "shared")],
    private: [],
  };
  const list = async (id: string) => tree[id] ?? [];

  test("a readable folder under an unreadable one is a confirmed share", async () => {
    assert.deepEqual((await confirmedShares([dir("home", false)], list)).map(node => node.id), ["forBob", "open"]);
  });
  test("readable top-level folders and top-level files are not called shares", async () => {
    assert.deepEqual(await confirmedShares([dir("a", true), dir("b", undefined), file("photo.jpg")], list), []);
  });
  test("nothing readable below is no share", async () => {
    assert.deepEqual(await confirmedShares([dir("private", false)], list), []);
    assert.deepEqual(await confirmedShares([], list), []);
  });
  test("the walk stops at its budget", async () => {
    let calls = 0;
    const deep = async (id: string) => { calls++; return [dir(id + "x", false, id)]; };
    assert.deepEqual(await confirmedShares([dir("d", false)], deep, 5), []);
    assert.equal(calls, 5);
  });
  test("the crumbs of a shared folder start at the share; elsewhere there is no share trail", () => {
    const path = [dir("home", false), dir("alice", false), dir("forBob", true), dir("sub", undefined)];
    assert.deepEqual(sharedTrail(path, new Set(["forBob"]))?.map(node => node.id), ["forBob", "sub"]);
    assert.equal(sharedTrail(path, new Set()), null);
  });
}

test("a drop moves within an Account, copies with Ctrl or across Accounts, and refuses itself", async () => {
  const { dropPlan, startsDrag } = await import("./files-model.ts");
  const folder = {id: "f", "@type": "Directory", name: "f", parentId: null} as unknown as FileNode;
  const file = {id: "x", "@type": "File", name: "x", parentId: "f", blobId: "b"} as unknown as FileNode;
  const drag = {accountId: "A", from: ROOT, nodes: [folder]};
  const into = (folderId: string, accountId = "A", trail: string[] | null = [ROOT, folderId], writable = true) => ({accountId, folderId, trail, writable});
  assert.deepEqual(dropPlan(drag, into("g"), false), {kind: "move"});
  assert.deepEqual(dropPlan(drag, into("g"), true), {kind: "copy"});
  assert.deepEqual(dropPlan(drag, into("g", "B"), false), {kind: "copy"}, "another Account copies");
  assert.equal(dropPlan(drag, into("f"), false).kind, "none", "onto itself");
  assert.equal(dropPlan(drag, into("f"), true).kind, "none", "a copy into itself too");
  assert.equal(dropPlan(drag, into("g", "A", [ROOT, "f", "g"]), false).kind, "none", "into its own subfolder");
  assert.deepEqual(dropPlan(drag, into("f", "B"), false), {kind: "copy"}, "the same id in another Account is another folder");
  assert.equal(dropPlan({accountId: "A", from: "f", nodes: [file]}, into("f"), false).kind, "none", "already there");
  assert.equal(dropPlan(drag, into("g", "A", null, false), false).kind, "none", "not writable");
  assert.equal(startsDrag(3, 3), false);
  assert.equal(startsDrag(4, 4), true);
});
