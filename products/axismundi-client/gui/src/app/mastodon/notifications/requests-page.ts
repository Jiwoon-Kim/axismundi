import { Component, computed, inject, signal } from "@angular/core";
import { Location } from "@angular/common";
import { Router, RouterLink } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatCheckbox } from "@angular/material/checkbox";
import { MAT_DIALOG_DATA, MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogTitle } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonServer } from "../mastodon-server";
import { MastodonText } from "../timeline/mastodon-content";
import { authorName } from "../timeline/timeline-model";
import { type MastodonNotificationRequest, capped } from "./notification-model";
import { openPolicyDialog } from "./policy-dialog";
import { RequestFeed } from "./request-feed";

type Confirm = {title: string; message: string; button: string};

/** Mastodon web's confirmation_modal, for the batch actions. Closes with true to go ahead. */
@Component({
  selector: "app-mastodon-confirm-dialog",
  imports: [MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose],
  template: `
    <h2 mat-dialog-title>{{ data.title }}</h2>
    <mat-dialog-content><p>{{ data.message }}</p></mat-dialog-content>
    <mat-dialog-actions align="end">
      <button matButton mat-dialog-close>Cancel</button>
      <button matButton [mat-dialog-close]="true">{{ data.button }}</button>
    </mat-dialog-actions>
  `,
})
export class ConfirmDialog {
  protected readonly data: Confirm = inject(MAT_DIALOG_DATA);
}

const plural = (n: number, one: string, other: string) => (n === 1 ? one : other).replace("#", String(n));

/**
 * Mastodon web's filtered notifications (features/notifications/requests.jsx): each sender whose notifications the
 * policy filtered, with how many. A row opens that sender's notifications; the bin dismisses it; its menu views or
 * accepts. "Edit" shows checkboxes, and the selection is accepted or dismissed together after a confirmation.
 * Mastodon web's mute, block and report items are not here: this app has none of those actions yet.
 */
@Component({
  imports: [MatButton, MatIconButton, MatCheckbox, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, MatProgressBar, MatTooltip,
    RouterLink, ApImageComponent, MastodonText],
  templateUrl: "./requests-page.html",
  styleUrls: ["../timeline/home-page.css", "./requests-page.css"],
})
export class RequestsPage {
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(RequestFeed);
  private readonly dialogs = inject(MatDialog);
  private readonly location = inject(Location);
  private readonly router = inject(Router);
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;
  protected readonly selecting = signal(false);
  protected readonly checked = signal<ReadonlySet<string>>(new Set());
  protected readonly allChecked = computed(() => this.feed.items().length > 0 && this.feed.items().every(row => this.checked().has(row.id)));
  protected readonly authorName = authorName;
  protected readonly capped = capped;

  constructor() {
    this.feed.open();
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/mastodon/notifications"]);
  }

  protected settings(): void {
    openPolicyDialog(this.dialogs);
  }

  protected toggle(id: string): void {
    this.checked.update(set => {
      const next = new Set(set);
      if (!next.delete(id)) next.add(id);
      return next;
    });
  }

  protected toggleAll(): void {
    this.selecting.set(true);
    this.checked.set(this.allChecked() ? new Set() : new Set(this.feed.items().map(row => row.id)));
  }

  protected rowClick(event: MouseEvent, row: MastodonNotificationRequest): void {
    // In selection mode the row checks itself, as Mastodon web's, instead of opening.
    if (!this.selecting()) return;
    event.preventDefault();
    this.toggle(row.id);
  }

  protected decide(row: MastodonNotificationRequest, accept: boolean): void {
    void this.feed.decide([row.id], accept).catch(() => undefined);
  }

  protected decideChecked(accept: boolean): void {
    const ids = this.feed.items().filter(row => this.checked().has(row.id)).map(row => row.id), n = ids.length;
    const data: Confirm = accept
      ? {title: "Accept notification requests?",
        message: `You are about to accept ${plural(n, "one notification request", "# notification requests")}. Are you sure you want to proceed?`,
        button: plural(n, "Accept request", "Accept requests")}
      : {title: "Dismiss notification requests?",
        message: `You are about to dismiss ${plural(n, "one notification request", "# notification requests")}. You won't be able to easily access ${plural(n, "it", "them")} again. Are you sure you want to proceed?`,
        button: plural(n, "Dismiss request", "Dismiss requests")};
    this.dialogs.open(ConfirmDialog, {data, width: "28rem", maxWidth: "calc(100vw - 2rem)"}).afterClosed().subscribe(yes => {
      if (!yes) return;
      void this.feed.decide(ids, accept).then(() => this.checked.set(new Set()), () => undefined);
    });
  }

  protected acceptLabel(): string {
    return plural(this.checked().size, "Accept # request…", "Accept # requests…");
  }

  protected dismissLabel(): string {
    return plural(this.checked().size, "Dismiss # request…", "Dismiss # requests…");
  }

  protected scrolled(scroller: HTMLElement): void {
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200) this.feed.more();
  }
}
