# archive/ontology

Moved here from the repository root on 2026-12-18.

```txt
corpus/     upstream WordPress documentation, raw and refined
atlas/      rule-based knowledge (WHEN/THEN) and audits
core/       platform and design-system ontologies (JSON-LD), minus Material 3
bindings/   WordPress x Material 3 binding data
tools/      builders/ and refine/, the scripts that produced the above
```

This is the early-2026 knowledge base the project started as. Nothing that
ships reads it: the shipped theme, plugins, and client follow external
standards instead (ActivityStreams, JMAP, JSCalendar, JSContact).

Read it for history and for how a decision was reached. Do not use it to decide
a current implementation; check the product and upstream instead (see the root
`AGENTS.md`). The scripts under `tools/` still assume the old root layout.

`core/design-systems/material3/` did not move. Its `assets/` is a protected
source input that the lab and theme still use.
