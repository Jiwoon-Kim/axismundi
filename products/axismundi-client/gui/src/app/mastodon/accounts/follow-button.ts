import { Component, computed, effect, inject, input, untracked } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatDialog } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { MatProgressSpinner } from "@angular/material/progress-spinner";
import { MatTooltip } from "@angular/material/tooltip";
import { ConfirmDialog } from "../confirm-dialog";
import { type Followable, followButton, followConfirm } from "./account-list-model";
import { RelationshipStore } from "./relationship-store";

/**
 * Mastodon web's FollowButton, one for the profile header, the account lists and the notification rows. Its state is
 * the shared relationship of this connection to the account, so a change made from one screen shows on every other.
 * Unfollowing and withdrawing a request ask first, as Mastodon web's confirmation modals do. While a write is on its
 * way the button is disabled; the server's answer sets what it shows next.
 */
@Component({
  selector: "app-mastodon-follow-button",
  imports: [MatButton, MatIcon, MatProgressSpinner, MatTooltip],
  template: `
    @let s = state();
    @if (!s.hidden) {
      <button [matButton]="s.secondary ? 'tonal' : 'filled'" type="button" class="sm"
        [disabled]="s.disabled || busy()" [attr.aria-busy]="busy() || s.reading"
        [matTooltip]="s.action === null && !s.reading ? 'Not in this app yet' : ''" (click)="click($event)">
        @if (labels() === "long" && s.icon) { <mat-icon [class.waiting]="s.reading || busy()">{{ s.icon }}</mat-icon> }
        <!-- The label keeps its place while the spinner stands over it, so the row does not move. -->
        <span [class.waiting]="s.reading || busy()">{{ s.label }}</span>
        @if (s.reading || busy()) {
          <mat-progress-spinner mode="indeterminate" diameter="16" [attr.aria-label]="s.reading ? 'Loading' : 'Saving'" />
        }
      </button>
    }
  `,
  styles: `
    :host { display: contents; }
    button { flex: none; }
    button.sm { --mat-button-filled-container-height: 32px; --mat-button-tonal-container-height: 32px;
      --mat-button-filled-horizontal-padding: 16px; --mat-button-tonal-horizontal-padding: 16px; }
    button { position: relative; }
    .waiting { visibility: hidden; }
    mat-progress-spinner { position: absolute; inset: 0; margin: auto; }
  `,
})
export class FollowButton {
  private readonly relationships = inject(RelationshipStore);
  private readonly dialogs = inject(MatDialog);
  readonly account = input.required<Followable>();
  /**
   * Mastodon web's labelLength: "short" in account rows ("Request", "Cancel"), "long" with the icon in the profile
   * header, "auto" (notification rows) the long labels without the icon. Mastodon web's "auto" turns short on a
   * narrow screen; this window is not narrow, so it stays long.
   */
  readonly labels = input<"short" | "long" | "auto">("short");
  /** Mastodon web's header passes false: there an unmute is not this button's. */
  readonly withUnmute = input(true);

  protected readonly state = computed(() =>
    followButton(this.account(), this.relationships.get(this.account().id), this.labels() === "short", this.withUnmute()));
  protected readonly busy = computed(() => this.relationships.writing().has(this.account().id));

  constructor() {
    effect(() => {
      const id = this.account().id;
      untracked(() => this.relationships.want([id]));
    });
  }

  protected click(event: Event): void {
    // A row may itself be a link; the button is not part of it.
    event.stopPropagation();
    const account = this.account(), action = this.state().action;
    if (action === null || this.busy()) return;
    if (action === "follow") { this.relationships.follow(account.id, account.acct); return; }
    const data = followConfirm(action, account.acct);
    this.dialogs.open(ConfirmDialog, {data, width: "28rem", maxWidth: "calc(100vw - 2rem)"}).afterClosed().subscribe(yes => {
      if (yes) this.relationships.unfollow(account.id, account.acct);
    });
  }
}
