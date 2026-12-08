"""Check that Packagist's p2 data serves a release at the tagged commit (plan section 4.3).

Usage:
    python3 ci/check-packagist.py p2.json --tag v2.0.0 --repo AlsoAsked/also-asked-php --sha <40 hex>

Exits 0 when the version's `source.url` is the repo and its `source.reference` is the commit, 3 when Packagist serves
another commit, and 1 when it doesn't list the version yet.
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

PACKAGE = "alsoasked/also-asked-php"


def main() -> int:
    """Read the p2 file and compare the tag's source."""
    parser = argparse.ArgumentParser()
    parser.add_argument("p2", type=Path)
    parser.add_argument("--tag", required=True)
    parser.add_argument("--repo", required=True)
    parser.add_argument("--sha", required=True)
    args = parser.parse_args()
    version = args.tag.removeprefix("v")
    packages = json.loads(args.p2.read_text(encoding="utf-8"))["packages"][PACKAGE]
    for entry in packages:
        if entry.get("version") != version:
            continue
        source = entry["source"]
        urls = {f"https://github.com/{args.repo}.git", f"https://github.com/{args.repo}"}
        sys.stdout.write(f"{version}: {source['url']} {source['reference']}\n")
        return 0 if source["url"] in urls and source["reference"] == args.sha else 3
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
