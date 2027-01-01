import { inject } from "@angular/core";
import { CanActivateFn, Router, Routes } from "@angular/router";
import { ConnectionService, MAIL } from "./connection.service";
import { CONTACTS } from "./contacts/contact-model";
import { FILENODE } from "./files/files-model";
import { TODO } from "./todo/todo-model";

/** A domain route opens only while the connection offers it; otherwise Settings. */
const offered = (available: (connection: ConnectionService) => boolean): CanActivateFn =>
  () => available(inject(ConnectionService)) || inject(Router).parseUrl("/settings");

export const routes: Routes = [
  {
    // No connection is needed: APRS-IS is a public receive-only feed. The shell owns the session, so the
    // connection survives moving between tabs and closes when /radio is left.
    path: "radio",
    loadComponent: () => import("./radio/radio-shell").then(m => m.RadioShell),
    children: [
      {path: "", pathMatch: "full", redirectTo: "stations"},
      {path: "stations", loadComponent: () => import("./radio/stations/stations-page").then(m => m.StationsPage)},
      {path: "packets", loadComponent: () => import("./radio/packets/packets-page").then(m => m.PacketsPage)},
      {path: "map", loadComponent: () => import("./radio/map/radio-map-page").then(m => m.RadioMapPage)},
    ],
  },
  {
    path: "",
    pathMatch: "full",
    redirectTo: () => {
      const connection = inject(ConnectionService);
      if (connection.actors().length) return "activitypub";
      if (connection.supports(MAIL)) return "mail";
      if (connection.supports(CONTACTS)) return "contacts";
      if (connection.supports(FILENODE)) return "files";
      if (connection.connected()?.wordpress) return "wordpress";
      return "settings";
    },
  },
  {
    // The AS2 editor works on local Drafts: no Actor or connection is required, so it sits outside the Actor guard.
    path: "activitypub/editor/:key",
    loadComponent: () => import("./activitypub/draft-editor.component").then(m => m.DraftEditorComponent),
  },
  {
    path: "activitypub",
    canActivate: [offered(connection => connection.actors().length > 0)],
    loadComponent: () => import("./activitypub/activitypub-page.component").then(m => m.ActivitypubPageComponent),
  },
  {
    path: "mail",
    canActivate: [offered(connection => connection.supports(MAIL))],
    loadComponent: () => import("./mail/mail-page.component").then(m => m.MailPageComponent),
  },
  {
    path: "contacts",
    canActivate: [offered(connection => connection.supports(CONTACTS))],
    loadComponent: () => import("./contacts/contacts-page").then(m => m.ContactsPage),
  },
  {
    path: "files",
    canActivate: [offered(connection => connection.supports(FILENODE))],
    loadComponent: () => import("./files/files-page").then(m => m.FilesPage),
  },
  {
    path: "todo",
    canActivate: [offered(connection => connection.supports(TODO))],
    loadComponent: () => import("./todo/todo-page").then(m => m.TodoPage),
  },
  // Stalwart's server over its JMAP extension only; its own HTTP API is a separate protocol and not used here.
  {
    path: "stalwart",
    canActivate: [offered(connection => !!connection.connected()?.stalwart_account)],
    loadComponent: () => import("./stalwart/stalwart-page").then(m => m.StalwartPage),
  },
  // Mastodon API (docs/DESIGN-MASTODON-CONNECTION.md): Home first, for every account; administration beside it, read
  // only, each area opening on its own.
  {
    path: "mastodon",
    canActivate: [offered(connection => !!connection.connected()?.mastodon)],
    loadComponent: () => import("./mastodon/mastodon-shell").then(m => m.MastodonShell),
    children: [
      {path: "", pathMatch: "full", redirectTo: "home"},
      {path: "home", loadComponent: () => import("./mastodon/timeline/home-page").then(m => m.HomePage)},
      {path: "notifications", loadComponent: () => import("./mastodon/notifications/notifications-page").then(m => m.NotificationsPage)},
      {path: "notifications/requests", loadComponent: () => import("./mastodon/notifications/requests-page").then(m => m.RequestsPage)},
      {path: "notifications/requests/:id", loadComponent: () => import("./mastodon/notifications/request-page").then(m => m.RequestPage)},
      {path: "statuses/:id", loadComponent: () => import("./mastodon/timeline/thread-page").then(m => m.ThreadPage)},
      {path: "bookmarks", data: {which: "bookmarks"}, loadComponent: () => import("./mastodon/saved/saved-page").then(m => m.SavedPage)},
      {path: "favourites", data: {which: "favourites"}, loadComponent: () => import("./mastodon/saved/saved-page").then(m => m.SavedPage)},
      {path: "tags/:name", loadComponent: () => import("./mastodon/hashtag/hashtag-page").then(m => m.HashtagPage)},
      {path: "accounts/:id", loadComponent: () => import("./mastodon/timeline/profile-page").then(m => m.ProfilePage)},
      {path: "accounts/:id/followers", data: {which: "followers"},
        loadComponent: () => import("./mastodon/accounts/follows-page").then(m => m.FollowsPage)},
      {path: "accounts/:id/following", data: {which: "following"},
        loadComponent: () => import("./mastodon/accounts/follows-page").then(m => m.FollowsPage)},
      {
        path: "admin/reports",
        loadComponent: () => import("./mastodon/admin/reports-page").then(m => m.ReportsPage),
        children: [{path: ":id", loadComponent: () => import("./mastodon/admin/report-reader").then(m => m.ReportReader)}],
      },
      {
        path: "admin/accounts",
        loadComponent: () => import("./mastodon/admin/accounts-page").then(m => m.AccountsPage),
        children: [{path: ":id", loadComponent: () => import("./mastodon/admin/account-reader").then(m => m.AccountReader)}],
      },
    ],
  },
  // Misskey API (docs/DESIGN-MISSKEY-NOTES.md): its own route, its own entities; paths as Misskey web's (/notes/:id).
  {
    path: "misskey",
    canActivate: [offered(connection => !!connection.connected()?.misskey)],
    loadComponent: () => import("./misskey/misskey-shell").then(m => m.MisskeyShell),
    children: [
      {path: "", pathMatch: "full", redirectTo: "timeline"},
      {path: "timeline", loadComponent: () => import("./misskey/notes/home-page").then(m => m.MisskeyHomePage)},
      {path: "notes/:id", loadComponent: () => import("./misskey/notes/note-page").then(m => m.MisskeyNotePage)},
    ],
  },
  // WordPress REST: the source names the route (/wordpress/…), so its media never mixes with JMAP /files.
  // Inside it, post types by the site's own slugs (docs/BRIEF-WP-REST-POSTS.md "타입"); no connection id in the URL.
  {
    path: "wordpress",
    canActivate: [offered(connection => !!connection.connected()?.wordpress)],
    loadComponent: () => import("./wordpress/wordpress-shell").then(m => m.WordPressShell),
    children: [
      {path: "", pathMatch: "full", redirectTo: "types/post"},
      {
        path: "types/:type",
        loadComponent: () => import("./wordpress/posts/posts-page").then(m => m.PostsPage),
        children: [
          {path: ":id", loadComponent: () => import("./wordpress/posts/post-reader").then(m => m.PostReader)},
        ],
      },
      {path: "media", loadComponent: () => import("./wordpress/media/media-page").then(m => m.WordpressMediaPage)},
      {path: "comments", loadComponent: () => import("./wordpress/comments/comments-page").then(m => m.CommentsPage)},
      {path: "comments/:id", loadComponent: () => import("./wordpress/comments/comment-page").then(m => m.CommentPage)},
      {
        path: "users",
        loadComponent: () => import("./wordpress/users/users-page").then(m => m.UsersPage),
        children: [
          {path: ":id", loadComponent: () => import("./wordpress/users/user-reader").then(m => m.UserReader)},
        ],
      },
      {
        path: "actors",
        loadComponent: () => import("./wordpress/actors/actors-page").then(m => m.ActorsPage),
        children: [
          {path: ":uuid", loadComponent: () => import("./wordpress/actors/actor-reader").then(m => m.ActorReader)},
        ],
      },
      {
        path: "activities",
        loadComponent: () => import("./wordpress/activities/activities-page").then(m => m.ActivitiesPage),
        children: [
          {path: ":uuid", loadComponent: () => import("./wordpress/activities/activity-reader").then(m => m.ActivityReader)},
        ],
      },
      {
        path: "collections",
        loadComponent: () => import("./wordpress/collections/collections-page").then(m => m.CollectionsPage),
      },
      {
        path: "objects",
        loadComponent: () => import("./wordpress/objects/local-objects-page").then(m => m.LocalObjectsPage),
        children: [
          {path: ":uuid", loadComponent: () => import("./wordpress/objects/local-object-reader").then(m => m.LocalObjectReader)},
        ],
      },
      {
        path: "remote-objects",
        loadComponent: () => import("./wordpress/objects/remote-objects-page").then(m => m.RemoteObjectsPage),
        children: [
          {path: ":uuid", loadComponent: () => import("./wordpress/objects/remote-object-reader").then(m => m.RemoteObjectReader)},
        ],
      },
    ],
  },
  {
    path: "settings",
    loadComponent: () => import("./settings/settings-page").then(m => m.SettingsPage),
    children: [
      {path: "", pathMatch: "full", redirectTo: "connections"},
      {path: "connections", loadComponent: () => import("./settings/connection-page.component").then(m => m.ConnectionPageComponent)},
      {path: "connections/:id", loadComponent: () => import("./settings/connection-overview").then(m => m.ConnectionOverviewPage)},
      {path: "connections/:id/jmap", loadComponent: () => import("./settings/connection-detail").then(m => m.ConnectionDetailPage)},
      {path: "connections/:id/mastodon", loadComponent: () => import("./settings/mastodon-connection-page").then(m => m.MastodonConnectionPage)},
      {path: "connections/:id/misskey", loadComponent: () => import("./settings/misskey-connection-page").then(m => m.MisskeyConnectionPage)},
      {path: "connections/:id/wordpress", loadComponent: () => import("./settings/wordpress-connection-page").then(m => m.WordPressConnectionPage)},
      {path: "appearance", loadComponent: () => import("./settings/appearance-page").then(m => m.AppearancePage)},
      {path: "privacy", loadComponent: () => import("./settings/privacy-page").then(m => m.PrivacyPage)},
    ],
  },
  {path: "**", redirectTo: ""},
];
