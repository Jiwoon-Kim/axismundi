import { DatePipe } from "@angular/common";
import { Component, inject } from "@angular/core";
import { originLabel } from "../radio-model";
import { RadioSession } from "../radio-session";

@Component({
  imports: [DatePipe],
  templateUrl: "./packets-page.html",
  styleUrl: "../radio-list.css",
})
export class PacketsPage {
  protected readonly radio = inject(RadioSession);
  protected readonly origin = originLabel;
}
