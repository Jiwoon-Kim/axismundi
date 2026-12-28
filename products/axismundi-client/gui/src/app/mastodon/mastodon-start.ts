import { Component, inject } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatIconButton } from "@angular/material/button";
import { MastodonServer } from "./mastodon-server";

/** /mastodon when nothing opens yet: why, for this sign-in (no management role, or no admin:read). */
@Component({
  imports: [RouterLink, MatIcon, MatIconButton],
  template: `
    <div class="start">
      @if (!server.large()) {
        <button matIconButton type="button" aria-label="Mastodon sections" (click)="server.navOpen.set(true)"><mat-icon>menu</mat-icon></button>
      }
      <h1>{{ server.domain() }}</h1>
      @if (server.areas().offered.length) {
        <p>This account's role allows administration, but this sign-in was approved without admin:read.
          <a [routerLink]="['/settings/connections', server.connectionId(), 'mastodon']" [queryParams]="{tab: 'access'}">Add management
            access</a> to open it.</p>
      } @else {
        <p>This account's role has no administration areas.</p>
      }
      <p class="muted">Timelines, search and notifications are not in this app yet.</p>
    </div>`,
  styles: `.start { padding: 16px 24px; max-inline-size: 720px; } h1 { font: var(--mat-sys-title-large); }
    .muted { color: var(--mat-sys-on-surface-variant); }`,
})
export class MastodonStart {
  protected readonly server = inject(MastodonServer);
}
