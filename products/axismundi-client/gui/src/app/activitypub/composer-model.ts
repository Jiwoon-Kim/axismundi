import type { Mention } from "./collection-resource";
import { applyEdits, findNodeAtLocation, modify, parseTree } from "jsonc-parser";

export function isHtmlBody(doc: Record<string, unknown> | null): boolean {
  if (doc?.["type"] !== "Note") return false;
  const mediaType = doc["mediaType"];
  return mediaType == null || typeof mediaType === "string" && mediaType.split(";", 1)[0].trim().toLowerCase() === "text/html";
}

export function parseDocument(raw: string): Record<string, unknown> | null {
  try {
    const value: unknown = JSON.parse(raw);
    return value && typeof value === "object" && !Array.isArray(value) ? value as Record<string, unknown> : null;
  } catch { return null; }
}

export function treeRows(value: unknown, root = "$", depth = 0): {path: string; value: string}[] {
  if (depth >= 24 || value === null || typeof value !== "object") return [{path: root, value: JSON.stringify(value)}];
  const entries = Object.entries(value);
  return entries.length ? entries.flatMap(([key, child]) => treeRows(child, root + "/" + key.replaceAll("~", "~0").replaceAll("/", "~1"), depth + 1))
    : [{path: root, value: JSON.stringify(value)}];
}

const formattingOptions = {insertSpaces: true, tabSize: 2};
export function editMember(raw: string, name: string, value: unknown): string {
  return applyEdits(raw, modify(raw, [name], value, {formattingOptions}));
}

export const publicAudience = "https://www.w3.org/ns/activitystreams#Public";

export function setRecipients(raw: string, recipient: string | null): string {
  return editMember(editMember(raw, "cc", undefined), "to", recipient ? [recipient] : undefined);
}

export function appendMember(raw: string, name: string, value: unknown): string {
  const root = parseTree(raw);
  const node = root && findNodeAtLocation(root, [name]);
  if (!node || node.type === "null") return editMember(raw, name, [value]);
  if (node.type === "array") return applyEdits(raw, modify(raw, [name, -1], value, {formattingOptions}));
  return applyEdits(raw, [{offset: node.offset, length: node.length,
    content: "[" + raw.slice(node.offset, node.offset + node.length) + "," + JSON.stringify(value) + "]"}]);
}

export function insertMention(raw: string, body: string, start: number, end: number, mention: Mention): string {
  return appendMember(editMember(raw, "content", body.slice(0, start) + mention.name + " " + body.slice(end)),
    "tag", {type: "Mention", ...mention});
}

export function mentionParts(text: string, mentions: readonly Mention[]): {text: string; href?: string}[] {
  const labels = new Map<string, Mention[]>();
  for (const mention of mentions) {
    if (mention.name.startsWith("@") && mention.name.length > 1) {
      labels.set(mention.name, [...labels.get(mention.name) ?? [], mention]);
    }
  }
  const names = [...labels.keys()].sort((a, b) => b.length - a.length);
  const boundary = (char: string) => !/[\p{L}\p{M}\p{N}_@-]/u.test(char);
  const parts: {text: string; href?: string}[] = [];
  let start = 0;
  for (let i = text.indexOf("@"); i !== -1; i = text.indexOf("@", i + 1)) {
    if (i && !boundary([...text.slice(Math.max(0, i - 2), i)].at(-1) ?? "")) continue;
    const name = names.find(name => text.startsWith(name, i) && boundary(String.fromCodePoint(text.codePointAt(i + name.length) ?? 0)));
    if (!name) continue;
    const end = i + name.length;
    const matches = labels.get(name)!;
    if (matches.length === 1) {
      if (start < i) parts.push({text: text.slice(start, i)});
      parts.push({text: name, href: matches[0].href});
      start = end;
    }
    i = end - 1;
  }
  if (start < text.length) parts.push({text: text.slice(start)});
  return parts;
}
