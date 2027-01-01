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
      // mastodon: the mark-only logo from https://joinmastodon.org/branding (logo-black.svg, the path
      // unchanged, fill set to currentColor). It names the route a Mastodon API connection opens; it
      // must not suggest an official app or endorsement (https://joinmastodon.org/trademark).
      icons.addSvgIcon("mastodon", sanitizer.bypassSecurityTrustResourceUrl("assets/icons/mastodon.svg"));
      // misskey: the monochrome icon from https://misskey-hub.net/en/brand-assets/ ("Monochrome SVG", fill
      // currentColor; the same path as the mark in Misskey's own assets/misskey.svg). © syuilo and Misskey
      // Project, CC BY-SA 4.0 (https://creativecommons.org/licenses/by-sa/4.0/); the path is unchanged, only the
      // page's class and style attributes were dropped. It names the route a Misskey API connection opens; it
      // must not suggest an official app or endorsement.
      icons.addSvgIcon("misskey", sanitizer.bypassSecurityTrustResourceUrl("assets/icons/misskey.svg"));
    }),
  ],
};
