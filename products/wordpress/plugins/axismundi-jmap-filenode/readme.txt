=== Axismundi JMAP FileNode ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: jmap, files, sync, sharing, filenode

Folders and files for JMAP clients, stored through Axismundi JMAP (draft-ietf-jmap-filenode).

== Description ==

Axismundi JMAP FileNode adds the JMAP FileNode data type
([draft-ietf-jmap-filenode-22](https://datatracker.ietf.org/doc/draft-ietf-jmap-filenode/))
to [Axismundi JMAP](https://wordpress.org/plugins/axismundi-jmap/). A JMAP client can keep a tree
of folders and files on your WordPress site, sync it, and share folders with other people on the
site.

It is headless: there is no file manager in wp-admin. Files are kept in the Axismundi JMAP blob
store, not in the WordPress Media Library.

= What this version does =

* `FileNode/get`, `/query`, `/changes`, `/queryChanges`, `/set` and `/copy` under the draft's
  capability `urn:ietf:params:jmap:filenode`.
* Folder and file records commit together with their blob references in one transaction.
* Copies between Accounts add a reference to the same bytes instead of duplicating them.
* `Blob/lookup` reports which FileNodes refer to a blob.
* Sharing (draft section 6): a folder's `shareWith` names RFC 9670 Principals. Rights are
  inherited down the tree, and the recipient sees the shared folder, plus the path down to it,
  in a read-only shared Account. Revoking the share removes it from the recipient's Session, and
  `FileNode/changes` reports the nodes as gone.

= What this version does not do =

* Shares are read-only, and only to a person's own Account. Writable shares and shares with
  groups are refused with `forbidden`, which the draft allows.
* There is no push for FileNode changes. Clients poll `FileNode/changes`.
* Change history keeps 2,048 changes per Account, query changes keep four result snapshots per
  query and user for up to an hour, and a read scans at most 5,000 nodes per Account.

== Installation ==

1. Install and activate **Axismundi Actors** and **Axismundi JMAP**, and finish the Axismundi
   JMAP storage setup (Settings > Media > JMAP blob storage).
2. Make sure PHP has the `intl` extension (file names must be Unicode NFC).
3. Activate Axismundi JMAP FileNode. Activation is the opt-in: there is no separate switch. If a
   dependency is missing, FileNode does not register and writes nothing.
4. In a JMAP client, the `urn:ietf:params:jmap:filenode` capability now appears in the Session.

== Frequently Asked Questions ==

= Are these files in the Media Library? =

No. They are JMAP blobs, downloadable only through an authenticated, permission-checked URL.

== External services ==

This plugin does not contact any other server. Where file bytes are stored, including an optional
S3-compatible bucket, is configured in Axismundi JMAP, whose readme describes it.

== Data and privacy ==

* Folder and file records, share settings and change history are kept in database tables
  prefixed `ax_jmap_filenode_`. File bytes are kept in the Axismundi JMAP blob store.
* Deactivating or deleting the plugin does not delete this data.

== Changelog ==

= 0.1.0 =

* First release: FileNode get, query, changes, queryChanges, set and copy, and read-only folder
  sharing with other people on the site.
