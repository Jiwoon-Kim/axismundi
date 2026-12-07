import type { ItemView } from "./actor-list";
import type { AttachmentView } from "./object-list";

/** What a card's body is for. Standard AS2 types only; anything else keeps the generic text body and its type chip. */
export type CardKind = "note" | "article" | "media" | "event" | "question" | "place" | "actor";

const ACTOR_TYPES = ["Person", "Service", "Application", "Group", "Organization"];
const MEDIA_TYPES = ["Image", "Video", "Audio", "Document"];

export function cardKind(view: ItemView): CardKind {
  const types = view.types;
  if (types.some(type => ACTOR_TYPES.includes(type))) return "actor";
  if (types.includes("Question")) return "question";
  if (types.includes("Event")) return "event";
  if (types.includes("Place")) return "place";
  if (types.some(type => MEDIA_TYPES.includes(type))) return "media";
  if (types.includes("Article") || types.includes("Page")) return "article";
  return "note";
}

/** `xsd:duration` as a clock (`PT2M30S` → `2:30`); anything this does not read is shown as given. */
export function clock(duration: string | null | undefined): string | null {
  if (!duration) return null;
  const match = /^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$/.exec(duration);
  if (!match || !(match[1] || match[2] || match[3])) return duration;
  const [hours, minutes, seconds] = [Number(match[1] ?? 0), Number(match[2] ?? 0), Math.floor(Number(match[3] ?? 0))];
  const two = (n: number) => String(n).padStart(2, "0");
  return hours ? `${hours}:${two(minutes)}:${two(seconds)}` : `${minutes}:${two(seconds)}`;
}

export type CardChoice = {name: string; count: number | null; percent: number | null};
/**
 * A Question's choices with a share when every choice states its count. The counts are the server's claim, and a
 * `anyOf` question lets one voter pick several, so a share is of the counted votes, not of voters.
 */
export function questionChoices(view: ItemView): {multiple: boolean; choices: CardChoice[]} {
  const multiple = !!view.anyOf?.length && !view.oneOf?.length;
  const raw = (multiple ? view.anyOf : view.oneOf) ?? [];
  const counted = raw.length > 0 && raw.every(choice => choice.totalItems !== null);
  const sum = counted ? raw.reduce((total, choice) => total + (choice.totalItems ?? 0), 0) : 0;
  return {multiple, choices: raw.map(choice => ({
    name: choice.name ?? "", count: choice.totalItems,
    percent: counted && sum > 0 ? Math.round(((choice.totalItems ?? 0) / sum) * 100) : null,
  }))};
}

/** A Place's own coordinates, or its first located entry's. Never a map: text until a map policy exists. */
export function coordinates(view: ItemView): string | null {
  const place = view.latitude != null && view.longitude != null ? view
    : view.location?.find(entry => entry.latitude != null && entry.longitude != null);
  return place ? `${place.latitude}, ${place.longitude}` : null;
}

const RASTER = new Set(["image/png", "image/jpeg", "image/gif", "image/webp", "image/avif", "image/bmp"]);

/**
 * The content an Image, Video, Audio or Document is: its `url`, as media. A Note's `url` is its web page and is
 * never read as media here. Only a raster image over https is offered to load (the card still applies the image
 * policy before it does); the rest show their type, size and a link.
 */
export function contentMedia(view: ItemView | null): AttachmentView[] {
  if (!view || !view.types.some(type => MEDIA_TYPES.includes(type))) return [];
  return (view.mediaRefs ?? []).filter(ref => ref.role === "url").flatMap(ref => {
    const mime = (candidate: {mediaType: string | null}) => candidate.mediaType?.split(";", 1)[0].trim().toLowerCase() ?? null;
    const raster = ref.candidates.find(c => RASTER.has(mime(c) ?? "") && URL.parse(c.href)?.protocol === "https:");
    const candidate = raster ?? ref.candidates[0];
    if (!candidate) return [];
    const type = mime(candidate);
    const kind = type?.startsWith("image/") ? "image" : type?.startsWith("video/") ? "video" : type?.startsWith("audio/") ? "audio" : "other";
    return [{href: candidate.href, load: raster?.href ?? null, mediaType: type, name: candidate.name,
      width: candidate.width, height: candidate.height, kind}];
  });
}
