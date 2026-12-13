#!/usr/bin/env bash
# Run a command inside the PHP CI image, with the repo mounted at /app:
#
#     ci/run.sh [<php version>] <command> [<argument>...]
#     ci/run.sh composer check
#     ci/run.sh 8.5 php -v
#     ci/run.sh --official 8.3 php tools/sandbox-smoke.php
#
# --official runs the digest-pinned official image itself, with no layer of ours, and passes ALSOASKED_API_KEY: the
# one run that holds a secret.
#
# The image is built from ci/Dockerfile on top of an official Docker Library image pinned by digest, one per PHP
# version, plus 8.5-coverage, the 8.5 image with pcov. No cache: the Composer home is inside the container and goes
# with it. ALSOASKED_HTTP_CLIENTS (a comma-separated list of the names in tests/Conformance/HttpClients.php) narrows the
# HTTP stacks the socket tests run through. CI (set by the CI service) turns a missing conformance corpus into a
# failure instead of a skip.
set -euo pipefail

cd "$(dirname "$0")/.."

official=0
if [ "${1:-}" = --official ]; then
  official=1
  shift
fi

php=8.5
if [[ "${1:-}" =~ ^8\.[0-9]+(-coverage)?$ ]]; then
  php=$1
  shift
fi
pcov=0
version=${php%-coverage}
if [ "$version" != "$php" ]; then
  pcov=1
fi
case "$version" in
  8.3) base=public.ecr.aws/docker/library/php:8.3-cli-trixie@sha256:a59cecda6bd7ba9b117d3f1047963fdd6e04f8a87012401831ef3caf44324f9a ;;
  8.4) base=public.ecr.aws/docker/library/php:8.4-cli-trixie@sha256:150f2510d8d74a01a9dffa2fcaf1ec59050b9b8d6cf5c29ffa32b668f4fa0f01 ;;
  8.5) base=public.ecr.aws/docker/library/php:8.5-cli-trixie@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618 ;;
  8.6) base=public.ecr.aws/docker/library/php:8.6-cli-trixie@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13 ;;
  *)
    echo "ci/run.sh: no pinned image for PHP $version" >&2
    exit 2
    ;;
esac

if [ "$official" = 1 ]; then
  if [ "$pcov" = 1 ]; then
    echo "ci/run.sh: --official has no coverage image" >&2
    exit 2
  fi
  exec docker run --rm --env ALSOASKED_API_KEY --volume "$PWD:/app" --workdir /app "$base" "$@"
fi

tag="also-asked-php-ci:${php}-$(sha256sum ci/Dockerfile | cut -c1-12)"
if ! docker image inspect "$tag" > /dev/null 2>&1; then
  docker build --quiet --build-arg "PHP_IMAGE=$base" --build-arg "WITH_PCOV=$pcov" --tag "$tag" ci > /dev/null
fi

tty=()
if [ -t 0 ] && [ -t 1 ]; then
  tty=(--interactive --tty)
fi

# Only CI sets the cooldown (its workflow env), so a contributor's local run isn't held to it.
cooldown=()
if [ -n "${COMPOSER_POLICY_COOLDOWN_PERIOD:-}" ]; then
  cooldown=(--env "COMPOSER_POLICY_COOLDOWN_PERIOD=${COMPOSER_POLICY_COOLDOWN_PERIOD}")
fi

exec docker run --rm "${tty[@]}" "${cooldown[@]}" \
  --volume "$PWD:/app" --workdir /app \
  --user "$(id -u):$(id -g)" \
  --env HOME=/tmp/home \
  --env COMPOSER_HOME=/tmp/home/composer \
  --env COMPOSER_NO_INTERACTION=1 \
  --env "ALSOASKED_HTTP_CLIENTS=${ALSOASKED_HTTP_CLIENTS:-}" \
  --env "CI=${CI:-}" \
  "$tag" "$@"
