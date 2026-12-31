import { Component, effect, inject, signal } from "@angular/core";
import { FormField, form } from "@angular/forms/signals";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { MatTooltip } from "@angular/material/tooltip";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { RadioSession } from "./radio-session";

@Component({
  imports: [FormField, MatButton, MatIconButton, MatFormField, MatLabel, MatIcon, MatInput, MatOption, MatSelect,
    MatTabLink, MatTabNav, MatTabNavPanel, MatTooltip, RouterLink, RouterLinkActive, RouterOutlet],
  providers: [RadioSession],
  templateUrl: "./radio-shell.html",
  styleUrl: "./radio-shell.css",
})
export class RadioShell {
  protected readonly radio = inject(RadioSession);
  protected readonly fields = form(this.radio.settings);
  /** Tuning is open until the first login, then folds away so the received data leads. */
  protected readonly tuning = signal(true);

  constructor() {
    effect(() => { if (this.radio.status()?.state === "loggedIn") this.tuning.set(false); });
  }
}
