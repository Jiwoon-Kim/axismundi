import { Service } from "@angular/core";
import { type UnicodeEmoji, type UnicodeGroupName, UNICODE_EMOJI_VERSION, UNICODE_GROUPS, groupItems } from "./unicode-catalogue-model";

/**
 * Reads the bundled catalogue's group files, once each per run, shared by every picker. They are the app's own
 * assets, not a server's. A failed read is not kept as the answer.
 */
@Service()
export class UnicodeCatalogue {
  private readonly groups = new Map<UnicodeGroupName, Promise<UnicodeEmoji[]>>();

  group(name: UnicodeGroupName): Promise<UnicodeEmoji[]> {
    let loading = this.groups.get(name);
    if (!loading) {
      const file = UNICODE_GROUPS.find(group => group.name === name)!.file;
      loading = fetch(`/assets/emoji/unicode/rgi-${UNICODE_EMOJI_VERSION}/${file}`).then(response => {
        if (!response.ok) throw new Error(`The ${name} emoji could not be read.`);
        return response.json();
      }).then(groupItems);
      loading.catch(() => this.groups.delete(name));
      this.groups.set(name, loading);
    }
    return loading;
  }

  /** Every group, in catalogue order: what a search looks through. */
  async all(): Promise<UnicodeEmoji[]> {
    return (await Promise.all(UNICODE_GROUPS.map(group => this.group(group.name)))).flat();
  }
}
