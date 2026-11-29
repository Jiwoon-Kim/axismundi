import { Component, inject } from "@angular/core";
import { MatSlideToggle } from "@angular/material/slide-toggle";
import { PrivacySettings } from "./privacy-settings";

@Component({
  imports: [MatSlideToggle],
  templateUrl: "./privacy-page.html",
  styleUrl: "./appearance-page.css",
})
export class PrivacyPage {
  protected readonly privacy = inject(PrivacySettings);
}
