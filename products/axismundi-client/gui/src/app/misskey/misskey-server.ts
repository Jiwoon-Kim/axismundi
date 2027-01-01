import { Service, computed, inject, signal } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { BreakpointObserver } from "@angular/cdk/layout";
import { map } from "rxjs";
import { ConnectionService } from "../connection.service";

/**
 * The Misskey API server of the connection shown in the app, for the /misskey destination: its summary from sign-in
 * and the clock relative times read. Another connection starts over.
 */
@Service()
export class MisskeyServer {
  private readonly connection = inject(ConnectionService);
  readonly connectionId = computed(() => {
    const connected = this.connection.connected();
    return connected?.misskey ? connected.id : null;
  });
  readonly summary = computed(() => this.connection.connected()?.misskey ?? null);
  readonly host = computed(() => {
    const base = this.summary()?.instance.base;
    return base ? new URL(base).host : "";
  });
  /** M3 large (>=1200): the sections stay beside the content; below, a drawer, as Mastodon and WordPress. */
  readonly large = toSignal(inject(BreakpointObserver).observe("(min-width: 1200px)").pipe(map(state => state.matches)),
    {requireSync: true});
  readonly navOpen = signal(false);
  /** What relative times are measured from, moved on each minute as MkTime refreshes its words. */
  readonly now = signal(Date.now());

  constructor() {
    setInterval(() => this.now.set(Date.now()), 60_000);
  }
}
