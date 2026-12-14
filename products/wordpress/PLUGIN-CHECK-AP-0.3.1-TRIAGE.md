# AP 0.3.1 Plugin Check triage

Scope: the final 24 error findings from the released AP packages. The earlier
`collections-cms.php:111` finding is excluded because it was corrected in
`8e1dc99`. Line references are from the release report, not the development tree.
`Safe` means no defect was established at this particular sink; it is not a
security review of the whole plugin. Formatting and translation findings can
wait for the pre-1.0 cleanup.

| Plugin and release location | Findings | Verdict and input trace |
| --- | ---: | --- |
| Actors `includes/integrations/wordpress/account-selection.php:146` | 1 | Safe: the account is resolved for the current user; the helper returns WordPress attachment-image HTML with escaped attribute values or a literal fallback. The separately appended name is escaped as text. No project image-markup filter injects user HTML. |
| Actors `includes/storage-debug.php:34` | 2 | Safe: each call to the private count closure passes a prepared literal query with fixed table suffixes passed as identifiers. The report is an administrator tool, not a public endpoint. |
| Actors `includes/repository.php:2334` | 2 | Safe: the join and optional status predicate are prepared independently; the only remaining suffix is a literal order clause. |
| Actors `includes/principals.php:260,289` | 2 | Safe: definitions come from fixed column/index lists; the table and column names use identifier placeholders. |
| Actors `includes/moderators.php:122` | 1 | Safe: the order is one of two literals selected by the Actor's local flag. Group ID and table are prepared. |
| Activities `includes/collections.php:136,143,156,162` | 4 | Safe: the repeated reads use the same prepared statement in each method. Object UUID, collection kind and Post ID are parameters, not SQL fragments. |
| Activities `includes/collections.php:175` | 1 | Safe: the sort expression is literal; the plain-reaction predicate is selected from literals, and request values are parameters. |
| Activities `includes/shared-inbox.php:60` | 2 | Safe: the INSERT prefix and all four SELECT statements are independently prepared before appending a literal duplicate-key clause. |
| Activities `includes/cms-ledger.php:30` | 1 | Safe: column types come from the fixed `uuid` / `origin` DDL list. |
| Activities `includes/cms-ledger.php:165` | 1 | Safe: the ownership expression contains literal SQL and generated placeholders; Actor URIs and IDs are bound separately. |
| Activities `includes/cms-ledger.php:238,245` | 2 | Safe: the FROM fragment is literal SQL with an optional count-sized list of integer placeholders; receipt and Actor IDs are bound. |
| Object Projections `includes/admin.php:158` | 1 | Safe: missing translators' comment, not an unescaped output. The formatted description is escaped as HTML text. |
| Object Projections `includes/vocabulary-declarations.php:10,32` | 2 | Safe: the namespace and term registrars return fixed diagnostic text, not request data; those strings become exceptions. |
| Object Projections `includes/objects-cms.php:143,162` | 2 | Safe: the select branch uses literal SQL (including the audience CASE expression); its URLs and table names are bound separately. |
| Bridge | 0 | No error findings in the release scan. |

Totals: 24 safe, 0 confirmed defects, 0 unresolved in the reviewed paths.
No AP PHP changes were made. Keep the storage diagnostics in the package for now:
it is registered as an administrator-facing support tool, not only as a test fixture.
