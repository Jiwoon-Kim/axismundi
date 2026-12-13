# Axismundi JMAP FileNode

Development-only preview for draft-ietf-jmap-filenode-22. Requires
Axismundi JMAP, its current blob/account schemas, and PHP intl (Normalizer).

Activate the plugin in wp-env and opt in with the boolean
`AXISMUNDI_JMAP_FILENODE_PREVIEW` constant or the option
`ax_jmap_filenode_preview=1`. Both controls are ignored on staging and
production. With no opt-in there is no FileNode registration or schema write.

The preview provides get, query, changes, queryChanges, set, and copy.
FileNode records and their Blob references commit in one transaction.
Cross-Account copies add a destination reference without duplicating bytes or
creating an upload. Blob/lookup reports readable FileNode references.

Change history
retains 2,048 changes per account and query changes retain four result snapshots
per query and user, for up to an hour. Reads scan at most 5,000 nodes per account
in this preview. Files are not Media Library attachments. The share table stores
opaque Principal IDs without resolving them or applying any share permissions.

Object sharing and push are not implemented by this preview. It is not a
complete FileNode server.
