import { Component, computed, effect, inject, untracked } from "@angular/core";
import { DOCUMENT, NgTemplateOutlet } from "@angular/common";
import { MatSnackBar } from "@angular/material/snack-bar";
import { Router, RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatIconButton } from "@angular/material/button";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatDivider } from "@angular/material/divider";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatToolbar } from "@angular/material/toolbar";
import { MatTooltip } from "@angular/material/tooltip";
import { ConnectionService, MAIL } from "./connection.service";
import { Scaffold } from "./shell/scaffold";
import { CONTACTS } from "./contacts/contact-model";
import { FILENODE } from "./files/files-model";
import { TODO } from "./todo/todo-model";

/** `icon` is a Material Symbols name; `svgIcon` a registered SVG (app.config.ts) used instead. */
interface Destination {path: string; label: string; icon: string; svgIcon?: string}

/**
 * The thin app shell (M3 Scaffold): app bar with the account menu, the destination rail or app
 * menu, and the routed domain screen. The interface layout setting picks between them. It knows which domains a connection offers, never how a
 * domain lays itself out.
 */
@Component({
  selector: "app-root",
  imports: [MatDivider, MatIcon, MatIconButton, MatMenu, MatMenuItem, MatMenuTrigger, MatProgressBar, MatToolbar,
    MatTooltip, NgTemplateOutlet, RouterLink, RouterLinkActive, RouterOutlet],
  templateUrl: "./app.component.html",
  styleUrl: "./app.component.css",
})
export class AppComponent {
  protected readonly connection = inject(ConnectionService);
  protected readonly scaffold = inject(Scaffold);
  private readonly router = inject(Router);
  private readonly snackBar = inject(MatSnackBar);

  /**
   * Order is fixed; a destination appears only when the connection offers it and the
   * screen exists. Contacts and Calendar join when their screens are built.
   */
  protected readonly destinations = computed<Destination[]>(() => [
    ...(this.connection.actors().length ? [{path: "/activitypub", label: "ActivityPub", icon: "public"}] : []),
    ...(this.connection.supports(MAIL) ? [{path: "/mail", label: "Mail", icon: "mail"}] : []),
    ...(this.connection.supports(CONTACTS) ? [{path: "/contacts", label: "Contacts", icon: "contacts"}] : []),
    ...(this.connection.supports(FILENODE) ? [{path: "/files", label: "Files", icon: "folder"}] : []),
    ...(this.connection.supports(TODO) ? [{path: "/todo", label: "Todo", icon: "checklist"}] : []),
    // Every Stalwart user gets it: their own settings live there too; the server decides the rest.
    ...(this.connection.connected()?.stalwart_account ? [{path: "/stalwart", label: "Stalwart", icon: "dns"}] : []),
    // One destination for the site; its sections (Media now, Posts later) live inside it.
    ...(this.connection.connected()?.wordpress ? [{path: "/wordpress", label: "WordPress", icon: "language", svgIcon: "wordpress"}] : []),
    ...(this.connection.connected()?.mastodon ? [{path: "/mastodon", label: "Mastodon", icon: "forum", svgIcon: "mastodon"}] : []),
    ...(this.connection.connected()?.misskey ? [{path: "/misskey", label: "Misskey", icon: "forum", svgIcon: "misskey"}] : []),
    {path: "/radio", label: "Radio", icon: "cell_tower"},
  ]);

  constructor() {
    // Results that need attention are shown once; the lasting state stays on its own screen.
    effect(() => {
      const notice = this.connection.notice();
      if (!notice) return;
      this.snackBar.open(notice, "Dismiss", {duration: 10000});
      untracked(() => this.connection.notice.set(""));
    });
    // A connection chosen (a switch, a new sign-in) opens its default domain; losing the last one
    // returns to Settings. The first connection after start is a restore, not a new one: a reload (F5)
    // goes back to the page it was on. That page is read from the window before the router moves: a
    // domain route's guard sends it to Settings while nothing is signed in yet. Two changes move
    // nothing: the same connection's data replaced (a token re-approved, a session refreshed), and a
    // restore handing over to the connection shown before, which arrives after the first one.
    // The start page waits for that hand-over (`startSettled`): opened with the first connection to
    // arrive, a page of another connection's (/mastodon/…) would be sent to Settings by its guard.
    const opened = inject(DOCUMENT).location;
    let startUrl: string | null = opened.pathname + opened.search + opened.hash;
    let previous: number | null = null;
    effect(() => {
      const id = this.connection.connectedId();
      const settled = this.connection.startSettled();
      // A connection chosen during the restore wins over the start page: that page was the old one's.
      if (startUrl !== null && untracked(() => this.connection.shownBy()) === "chosen") startUrl = null;
      if (startUrl !== null) {
        previous = id;
        if (id === null || !settled) return;
        const target = startUrl;
        startUrl = null;
        void this.router.navigateByUrl(target);
        return;
      }
      if (id === previous) return;
      const had = previous !== null;
      previous = id;
      if (id === null) {
        if (had) void this.router.navigateByUrl("/settings");
        return;
      }
      if (untracked(() => this.connection.shownBy()) === "restored") return;
      if (untracked(() => this.router.url.startsWith("/settings/appearance"))) return;
      void this.router.navigateByUrl("/");
    });
  }
}
