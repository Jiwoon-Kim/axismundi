=== Axismundi JMAP ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.3
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: jmap, sync, api, blob storage, rfc 8620

A JMAP server core for WordPress: RFC 8620 sessions, batched method calls, private blob storage and change tracking.

== Description ==

[JMAP](https://jmap.io/) is the open, JSON-based protocol that modern mail, contacts and
file clients use to stay in sync with a server: one HTTPS endpoint, many method calls per
request, and cheap "what changed since state X?" questions instead of re-downloading
everything.

Axismundi JMAP turns your WordPress site into that endpoint. It does not ship a mail server,
an address book or a file manager of its own. It ships the **core** those things stand on --
the session document, the request engine, accounts, blobs and push -- so that other plugins can
add data types to it and any JMAP client can talk to your site.

It runs inside the web server you already have. It does not open ports, issue certificates
or start a daemon. If your site is served over HTTPS, it can serve JMAP.

= What this version does =

* **Session discovery.** `https://your-site/.well-known/jmap` redirects to the session
  document, which lists the accounts the signed-in user may use, the capabilities each one
  has, and the API, upload, download and event URLs.
* **The RFC 8620 request engine.** Batched method calls with back-references between them,
  standard `/get`, `/set`, `/changes`, `/query`, `/queryChanges` and `/copy` semantics, and
  the standard error types. Request size, calls per request and objects per call are capped
  and advertised in the session.
* **Accounts that follow identities, not logins.** Each JMAP account belongs to a local Actor
  from Axismundi Actors -- a person, or a group or organization the user manages. One
  WordPress user can reach several accounts. Each account gets a built-in role from its
  Actor type, which sets what it may do; a person's account has every capability, Todo
  included.
* **Principals and a sharing directory** (RFC 9670). Accounts are published as Principals, so
  clients can find whom to share with. The directory is closed by default: users see
  only the people they already share with, and find anyone else by typing a whole name or
  `user@host`. An administrator can open it under **Settings > General > Sharing directory**.
  Email addresses are never shown.
* **Private blob storage** (RFC 9404, and the `blob2` draft). Clients upload files to an
  account and download them only through an authenticated, permission-checked URL. Blob ids
  are content hashes, so identical bytes are stored once while each account still sees only
  its own uploads. Unreferenced uploads expire on a schedule.
* **Your choice of where the bytes live.** A directory on the server -- verified before use,
  so that the files cannot be fetched from a public URL -- or any S3-compatible bucket such as
  Amazon S3, Cloudflare R2 or MinIO. Uploads to the WordPress Media Library are not affected.
* **Optional push over EventSource.** Off by default. When enabled, clients can open a short
  event stream to learn which supported data types changed. Each open stream occupies a PHP
  worker, so both stream duration and concurrent connections are limited.
* **A working Todo module.** A literal implementation of the Todo example in the JMAP sharing
  specification (`urn:com.example:jmap:todo`), with sharing between users through Principals
  (RFC 9670). It shows that a client works against this plugin alone: sync, sharing and copying
  run end to end with no other extension installed. It does exactly what the specification
  example describes and nothing more, and will be replaced by a JMAP Tasks module.
  Todo content belongs in a JMAP client; there is no WordPress admin Todo app.
* **An extension point.** Other plugins register their own capabilities and methods, and can
  reuse the account, permission and blob services. Axismundi JMAP FileNode is the first one.

= What this version does not do =

* It is not a mail server. There is no `Mailbox` or `Email` type, and no SMTP or IMAP.
* There are no Contacts or Calendars methods yet.
* `PushSubscription` (push to a URL the client supplies) is not implemented. Clients can
  poll the supported `*/changes` methods to stay in sync without push.
* There is no WebSocket transport (RFC 8887).
* JMAP clients sign in with a WordPress **Application Password** (or, in wp-admin, the normal
  login cookie). There is no OAuth flow.

= Who this is for =

* Developers writing a JMAP client who want a conformant server they can read and run locally.
* Plugin authors who want sync, sharing and push for their own data without designing a new
  REST API for each.
* Site owners who use a client that speaks JMAP to a WordPress site, such as the
  [Axismundi app for Windows](https://apps.microsoft.com/detail/9PGJP91CH0GM) from the
  Microsoft Store.

== Installation ==

1. Install and activate **Axismundi Actors**, which this plugin requires.
2. Install and activate Axismundi JMAP.
3. Check that your site is served over **HTTPS** and that
   `https://your-site/.well-known/jmap` redirects to the session. Without signing in you
   will get `401 Unauthorized`; that is the expected answer, not a fault.
4. Choose where uploaded files are kept under **Settings > Media > JMAP blob storage**, and
   press **Save and Verify Storage**. Uploads stay closed until a storage location has passed
   verification.
5. In a JMAP client, enter your site's address and sign in with your WordPress username and an
   **Application Password** (Users > Profile > Application Passwords).

= Optional: automatic discovery through DNS =

RFC 8620 recommends a DNS `SRV` record so that clients can find the server from a bare domain
name. Add it at whoever runs your domain's **nameservers** (not necessarily where the domain was
registered):

`_jmap._tcp.example.com. 3600 IN SRV 0 1 443 example.com.`

The target is a host name only -- no `https://`, no port in the name, no path. Not every client
looks this record up; typing the site address always works.

= Keeping the storage secret out of the database =

S3-compatible storage can be configured in `wp-config.php` instead of the settings screen. When
`AXISMUNDI_JMAP_S3_ENDPOINT` is defined, the constants below are the whole configuration and the
screen is locked:

`AXISMUNDI_JMAP_S3_ENDPOINT`, `AXISMUNDI_JMAP_S3_BUCKET`, `AXISMUNDI_JMAP_S3_ACCESS_KEY_ID`,
`AXISMUNDI_JMAP_S3_SECRET_ACCESS_KEY`, and optionally `AXISMUNDI_JMAP_S3_REGION` (default
`auto`) and `AXISMUNDI_JMAP_S3_PREFIX` (default `axismundi-jmap`).

A secret saved from the settings screen is stored encrypted with a key derived from your site's
authentication salts. Changing those salts makes the saved secret unreadable, and storage stops
until it is entered again.

== Frequently Asked Questions ==

= Is this an email server? =

No. JMAP began as a mail protocol, but its core is a general sync protocol, and that core is
what this plugin provides. Mail would be a separate extension, and none is included.

= Does it work on shared hosting? =

It needs nothing beyond WordPress, PHP 8.1 and HTTPS. Two things depend on the host: whether a
directory can be kept private from the web (the plugin checks this and refuses to store files
if it cannot -- on nginx hosts, use an S3-compatible bucket instead), and how long the host lets
an optional event stream stay open. Polling does not require an open stream.

= How do I enable EventSource? =

If your host can spare PHP workers for short streams, run
`wp option update ax_jmap_event_source_enabled 1`, or enable the
`axismundi_jmap_event_source_enabled` filter. Set the option to `0` to turn it off
when no filter overrides it. The Session keeps its EventSource URL either way; when off,
authenticated requests to it return HTTP 204.

= Can clients see each other's files? =

No. Every download is checked against the account and the signed-in user, also on S3-compatible
storage: the bucket stays private and clients are never given a direct object URL.

= Why is the Todo type called "com.example"? =

Because it is the example type from the JMAP sharing specification, implemented exactly as
specified so that a client can be tested against this plugin alone. While the module is included,
its identifier will not change. It will be replaced by a JMAP Tasks module.

== External services ==

Axismundi JMAP contacts another server only in the cases below. Each one starts with an action
by a site administrator.

**S3-compatible object storage -- only if you choose it.** If an administrator selects
S3-compatible storage under Settings > Media, the plugin sends requests to the endpoint the
administrator enters (for example Amazon S3, Cloudflare R2, or a MinIO server you run):

* **What is sent:** the bytes of files that JMAP clients upload, under an object key derived from
  their SHA-256 hash; requests to read, copy and delete those objects; and the access key id, as
  part of an AWS Signature Version 4 signature. The secret key itself is never sent.
* **When:** when a client uploads, downloads or copies a blob, when unreferenced blobs expire,
  and when an administrator saves or verifies the storage settings (a short test object is
  written, read back with and without a signature, and deleted).
* **Not sent:** WordPress posts, user names, email addresses, passwords, or which account a file
  belongs to. That information stays in your WordPress database.

Your use of the storage provider is governed by your agreement with them. For the providers
named above:

* Amazon S3 -- [AWS Service Terms](https://aws.amazon.com/service-terms/),
  [AWS Privacy Notice](https://aws.amazon.com/privacy/)
* Cloudflare R2 -- [Cloudflare Terms](https://www.cloudflare.com/terms/),
  [Cloudflare Privacy Policy](https://www.cloudflare.com/privacypolicy/)

**Your own site.** When local directory storage is verified, the plugin writes a random test file
and requests its address on your own site, without cookies or credentials, to confirm that the
web server refuses to serve it. Nothing is sent to any other host.

The plugin does not contact jmap.io, the plugin author, or any analytics service.

== Data and privacy ==

* JMAP accounts, capability assignments, blob records and the Todo example data are kept in
  database tables prefixed `ax_jmap_`; blob bytes are kept in the storage location you chose.
* Deactivating the plugin stops the scheduled blob-expiry job. It does not delete any data.
  Deleting the plugin does not drop its tables or remove stored files; remove them yourself if
  you no longer need them.
* Data in JMAP accounts belongs to Actors from Axismundi Actors. When an Actor is removed, its
  account stops being offered in the session.

== Changelog ==

= 0.1.3 =

* First public release: RFC 8620 session and request engine, Actor-backed accounts with
  built-in roles, private blob storage on a local directory or
  S3-compatible bucket (RFC 9404 and the `blob2` draft), opt-in EventSource push, Principals
  (RFC 9670) with a sharing directory that is closed by default, downloads of shared files for
  their recipients, and the Todo example type.
