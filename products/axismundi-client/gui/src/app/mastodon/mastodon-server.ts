import { Service, computed, inject, signal } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { BreakpointObserver } from "@angular/cdk/layout";
import { map } from "rxjs";
import { ConnectionService } from "../connection.service";
import { areas } from "./admin/admin-model";
import { type StatusContext, filterHides } from "./timeline/filter-model";
import type { MastodonStatus } from "./timeline/timeline-model";

/**
 * The Mastodon API server of the connection shown in the app, for the /mastodon destination: its summary from sign-in
 * and which management areas to offer. Another connection starts over.
 */
@Service()
export class MastodonServer {
  private readonly connection = inject(ConnectionService);
  readonly connectionId = computed(() => {
    const connected = this.connection.connected();
    return connected?.mastodon ? connected.id : null;
  });
  readonly summary = computed(() => this.connection.connected()?.mastodon ?? null);
  readonly domain = computed(() => this.summary()?.instance.domain ?? "");
  readonly areas = computed(() => { const summary = this.summary(); return summary ? areas(summary) : {offered: [], open: []}; });
  /** Areas the menu opens: the role allows them and the token's scopes do. */
  readonly open = computed(() => this.areas().open);
  /**
   * What an area's pages load with: the connection, while the role and the token's scopes open the
   * area; else null. Re-approving keeps the connection id, so the pages read this, not the id alone:
   * access taken away empties them, access added loads them again.
   */
  readonly reportsConnection = computed(() => this.open().includes("reports") ? this.connectionId() : null);
  readonly accountsConnection = computed(() => this.open().includes("accounts") ? this.connectionId() : null);
  /** M3 large (>=1200): the sections stay beside the content; below, a drawer, as WordPress. */
  readonly large = toSignal(inject(BreakpointObserver).observe("(min-width: 1200px)").pipe(map(state => state.matches)),
    {requireSync: true});
  /** M3 expanded (>=840): a list beside the open item. */
  readonly twoPanes = toSignal(inject(BreakpointObserver).observe("(min-width: 840px)").pipe(map(state => state.matches)),
    {requireSync: true});
  readonly navOpen = signal(false);

  /** Whether the signed-in account's filters take the status out of a list read in this place. */
  hides(row: MastodonStatus, context: StatusContext): boolean {
    return filterHides(row, context, this.summary()?.me?.id ?? null);
  }
}
