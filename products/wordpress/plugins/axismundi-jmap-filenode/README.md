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
in this preview. Files are not Media Library attachments.

Sharing (draft section 6): a Directory's `shareWith` names RFC 9670 Principals
from the core Principal directory. Rights are inherited down the tree as a floor,
and a recipient discovers the shared subtree plus the path down to it; a node
discoverable only as a path shows its name and rights, with its other properties
null. The shared Account appears in the recipient's Session as non-personal and
read-only. FileNode/changes for a recipient reports only what one of their
Principals could see before or after each change, and reports a node destroyed
when it stops being discoverable (a move out of the share, a revoke, a destroy).
Revoking the last share removes the Account from the recipient's Session.

Policy for now: shares grant `mayRead` only, and only to the Principal of a
personal Account; anything else is refused with `forbidden`, which the draft
allows. Writable shares wait for the entitlement engine and quota; group shares
wait for an explicit JMAP group membership (never inferred from ActivityPub).
A recipient's `principals:owner` is not shown: shared-only Accounts expose only
the shared capability.

Push is not implemented by this preview. It is not a complete FileNode server.
