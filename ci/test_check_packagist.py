"""Tests for ci/check-packagist.py: run `python3 -m unittest discover -s ci`."""

from __future__ import annotations

import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

SPEC = importlib.util.spec_from_file_location("check_packagist", Path(__file__).with_name("check-packagist.py"))
assert SPEC is not None
assert SPEC.loader is not None
MODULE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MODULE)

REPO = "AlsoAsked/also-asked-php"
SHA = "0123456789abcdef0123456789abcdef01234567"


def entry(version: str, normalized: str, reference: str = SHA) -> dict[str, object]:
    """A p2 entry as Composer lists a tag."""
    return {
        "version": version,
        "version_normalized": normalized,
        "source": {"url": f"https://github.com/{REPO}.git", "reference": reference},
    }


def run(entries: list[dict[str, object]], tag: str = "v2.0.0") -> int:
    """Run the check on a p2 file with `entries` and return its exit code."""
    with tempfile.TemporaryDirectory() as directory:
        path = Path(directory) / "p2.json"
        path.write_text(json.dumps({"packages": {MODULE.PACKAGE: entries}}), encoding="utf-8")
        argv = [str(path), "--tag", tag, "--repo", REPO, "--sha", SHA]
        saved = MODULE.sys.argv
        MODULE.sys.argv = ["check-packagist.py", *argv]
        try:
            return int(MODULE.main())
        finally:
            MODULE.sys.argv = saved


class CheckPackagist(unittest.TestCase):
    """The tag's version is found under every spelling Composer uses."""

    def test_tag_name_as_version(self) -> None:
        """No version field in composer.json: `version` keeps the `v`."""
        self.assertEqual(run([entry("v2.0.0", "2.0.0.0")]), 0)

    def test_plain_version(self) -> None:
        """A version field in composer.json: `version` has no `v`."""
        self.assertEqual(run([entry("2.0.0", "2.0.0.0")]), 0)

    def test_normalized_only(self) -> None:
        """The normalized form alone identifies the tag."""
        self.assertEqual(run([entry("something-else", "2.0.0.0")]), 0)

    def test_other_commit(self) -> None:
        """A listed tag at another commit is exit 3."""
        self.assertEqual(run([entry("v2.0.0", "2.0.0.0", "f" * 40)]), 3)

    def test_not_listed(self) -> None:
        """Another version only is exit 1."""
        self.assertEqual(run([entry("v2.0.1", "2.0.1.0")]), 1)


if __name__ == "__main__":
    unittest.main()
