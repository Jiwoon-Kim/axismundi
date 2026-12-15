# Axismundi JMAP FileNode

JMAP FileNode for draft-ietf-jmap-filenode-22. Requires Axismundi JMAP, its
current blob/account schemas, and PHP intl (Normalizer).

Activating the plugin is the opt-in: there is no environment gate and no
separate switch. If a dependency is missing there is no FileNode registration
or schema write. The capability is the draft's `urn:ietf:params:jmap:filenode`.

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
