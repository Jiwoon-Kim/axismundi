import {
  ApplicationConfig,
  inject,
  provideAppInitializer,
  provideBrowserGlobalErrorListeners,
} from "@angular/core";
import { provideHttpClient, withFetch } from "@angular/common/http";
import { DomSanitizer } from "@angular/platform-browser";
import { provideRouter, withComponentInputBinding } from "@angular/router";
import { MatIconRegistry } from "@angular/material/icon";

import { routes } from "./app.routes";

export const appConfig: ApplicationConfig = {
  providers: [
    provideBrowserGlobalErrorListeners(),
    provideRouter(routes, withComponentInputBinding()),
    // Only MatIconRegistry uses it, to read bundled SVG icons from the app's own assets; protocols
    // stay in Rust (gui/AGENTS.md).
    provideHttpClient(withFetch()),
    // mat-icon ligatures come from the bundled Material Symbols font (styles.css).
    provideAppInitializer(() => {
      const icons = inject(MatIconRegistry), sanitizer = inject(DomSanitizer);
      icons.setDefaultFontSetClass("material-symbols-outlined");
      // Brand marks Material Symbols does not have, as <mat-icon svgIcon="…">. Each is a single-colour
      // copy filled with currentColor, so it takes the text colour like the font icons.
      // wordpress: the W mark from https://wordpress.org/about/logos/ (seed copy and trademark notes in
      // compare/brand-assets-research/). It names the kind of site a connection reaches; it must not
      // suggest endorsement by or affiliation with the WordPress Foundation.
      icons.addSvgIcon("wordpress", sanitizer.bypassSecurityTrustResourceUrl("assets/icons/wordpress.svg"));
    }),
  ],
};
