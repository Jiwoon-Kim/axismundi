"""Expand the AP Session example (or an HTTP Session JSON on stdin) using local PyLD."""

import argparse
import json
from pathlib import Path
import sys

BASE = "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session"
IRI = BASE + "/1.jsonld"
NS = BASE + "#"
CORE = NS + "core"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--stdin", action="store_true", help="validate a captured Session")
    args = parser.parse_args()
    try:
        from pyld import jsonld
    except ModuleNotFoundError as error:
        if error.name != "pyld":
            raise
        print("SKIP: pyld not installed", file=sys.stderr)
        return 2
    path = Path(__file__).resolve().parents[2] / "schemas/activitypub/session/1.jsonld"
    context = json.loads(path.read_text(encoding="utf-8"))
    actor = "https://example.org/actors/alice"
    source = json.load(sys.stdin) if args.stdin else {
        "@context": IRI, "type": "Session", "capabilities": {CORE: {}},
        "accounts": {actor: {"name": "Alice", "isPersonal": True,
                             "isReadOnly": False, "accountCapabilities": {CORE: {}}}},
        "primaryAccounts": {CORE: actor}, "username": "alice", "state": "example",
    }

    def loader(url, options=None):
        if url != IRI:
            raise ValueError(f"unexpected remote document: {url}")
        return {"contextUrl": None, "documentUrl": url, "document": context}

    try:
        expanded, = jsonld.expand(source, options={"documentLoader": loader})
        checks = {
            "Session type IRI": expanded.get("@type") == [NS + "Session"],
            "account Actor node IDs": {node.get("@id") for node in expanded.get(NS + "accounts", [])}
            == set(source["accounts"]),
            "primary capability indexes and Actor references": {
                node.get("@index"): node.get("@id")
                for node in expanded.get(NS + "primaryAccounts", [])
            } == source["primaryAccounts"],
        }
    except (ValueError, KeyError, TypeError, jsonld.JsonLdError) as error:
        print(f"FAIL: JSON-LD expansion: {error}", file=sys.stderr)
        return 1
    for label, ok in checks.items():
        print(f"{'PASS' if ok else 'FAIL'}: {label}")
    print(json.dumps(expanded, ensure_ascii=True, indent=2))
    print(f"{len(checks)} checks, {sum(not ok for ok in checks.values())} failed")
    return 0 if all(checks.values()) else 1


if __name__ == "__main__":
    sys.exit(main())
