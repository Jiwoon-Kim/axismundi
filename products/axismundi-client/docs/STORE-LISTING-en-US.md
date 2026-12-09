# Microsoft Store listing — English (United States)

<!-- Paste source for Partner Center > Store listing > English (United States).
     Every claim must stay true of the shipped build: re-check against gui/src-tauri/src/lib.rs before each
     submission. Korean listing later; screenshots are shared. -->

## Description

```txt
Axismundi Client is a desktop client for the open social web. It connects to servers you choose: a WordPress site running the Axismundi plugins, ActivityPub servers, and JMAP mail servers. It has no account or server of its own.

ActivityPub
• Sign in as one of your Actors through ActivityPub client-to-server.
• Browse an Actor's inbox, outbox, following, followers and liked collections, and a site's shared inbox.
• Open objects as readable cards or as the raw JSON-LD document.
• Like and unlike posts.
• Keep drafts on your computer and submit them to your outbox.

WordPress
• Browse posts, media, users and comments through the WordPress REST API.
• Upload media.
• Browse the Actors, Activities, Objects and Collections kept by the Axismundi plugins.

Mail, Contacts and Files (JMAP)
• Read, search, write and organize mail on a JMAP server such as Stalwart.
• Browse and edit contacts, and browse files.

Sign-ins use WordPress Application Passwords or your JMAP password and are kept in Windows Credential Manager. The app collects no analytics.

This is an early release, built as a proof of concept for an ActivityPub client. Reading is the most complete part; writing is limited.
```

## What's new in this version

Leave empty (first submission).

## Product features

```txt
ActivityPub client-to-server sign-in as your own Actor
Actor collections and a site's shared inbox feed
Readable cards and raw JSON-LD for every document
Like and unlike posts
Local drafts submitted to your ActivityPub outbox
WordPress posts, media, users and comments
Media upload to WordPress
JMAP mail, contacts and files
Sign-ins kept in Windows Credential Manager
No analytics
```

## Short description (≤ 270 characters)

```txt
A desktop client for ActivityPub, WordPress and JMAP. Connect to servers you choose to browse Actors, collections and posts, like posts, manage WordPress media, and read mail, contacts and files.
```

## Keywords (≤ 7)

```txt
Fediverse
Social web
Email client
Self-hosted
ActivityPub client
WordPress ActivityPub client
JMAP mail client
```

The keyword box would not take the single words ActivityPub, WordPress or JMAP with Enter (its AI
suggestion list swallowed them); the last three were picked from that list instead.

## Copyright and trademark info

```txt
© 2026 Jiwoon Kim. Licensed under GPL-3.0-or-later. WordPress is a trademark of the WordPress Foundation.
```

## Developer

```txt
Jiwoon Kim
```

## Additional license terms

```txt
This app is free software, licensed under the GNU General Public License, version 3 or later. Where the GPL grants you rights beyond the standard application license terms, the GPL applies. Source code: https://github.com/Jiwoon-Kim/axismundi
```

## Screenshots (desktop, in order)

PNG files: `artifacts/windows/store-listing/` (gitignored). Faces and names of other people's
accounts are blurred; the debug-only "Local fixture" item is painted out of 01.

```txt
01-activitypub-profile.png   Your Actor's profile and collections, read over ActivityPub client-to-server
02-wordpress-actor.png       An Actor in the WordPress Actors view, with its identity and ledger record
03-wordpress-activity.png    A Like recorded in the Activities ledger, with its immutable payload
04-wordpress-posts.png       WordPress posts and their threaded comments
05-wordpress-actors.png      Local and remote Actors known to the site
06-jmap-mail.png             Threaded mail on a JMAP server
07-connections.png           Add a connection: the client discovers WordPress, ActivityPub and JMAP services
```

Leave empty: short title, voice title.
