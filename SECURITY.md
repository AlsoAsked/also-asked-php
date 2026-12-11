# Security policy

## Reporting a vulnerability

Please report a security problem privately, not in a public issue. Either:

- email <service@alsoasked.com>, or
- use GitHub's private vulnerability reporting, where the repository has it turned on (the "Report a vulnerability"
  button on the repository's Security tab).

Tell us what you found, how to reproduce it, and which version or commit it affects.

## What happens next

- We acknowledge your report within 3 working days.
- We send you our assessment within 10 working days.
- We aim to fix the problem and disclose it within 90 days of your report, and we agree the disclosure date with you.

## Supported versions

Only the latest major version gets fixes. Version 2 targets the AlsoAsked API v1.1; the changelog check on 2026-12-07
was of the API changes since v1.1 for the endpoints, fields and webhooks this SDK major uses. Version 1 targets API v1
and is no longer maintained.

Semantic versioning applies from 2.0.0: any intentional change of behaviour is a new major. Dropping a PHP version
that has reached its end of life is a minor release; PHP 8.3 is dropped after 2027-12-31.

A public name is deprecated only in a minor release, with `@deprecated`, a `trigger_error()` with `E_USER_DEPRECATED`
and a Deprecated entry in the CHANGELOG that names the replacement. It is removed only in a later major, at least six
months after the deprecation.

## Verifying a release

Packagist installs from the Git tag. Check GitHub's attestation of the tag and its commit with
`gh release verify vX.Y.Z -R AlsoAsked/also-asked-php`, and compare that commit with `source.reference` for this
package in your `composer.lock`.
