#!/usr/bin/env bash
# Run a command inside the PHP CI image (plan section 3), with the repo mounted at /app:
#
#     ci/run.sh [<php version>] <command> [<argument>...]
#     ci/run.sh composer check
#     ci/run.sh 8.5 php -v
#
# The image is built from ci/Dockerfile on top of an official Docker Library image pinned by digest. Only PHP 8.5 is
# pinned so far; the 8.3, 8.4 and 8.6 images join with the version matrix. No cache: the Composer home is inside the
# container and goes with it.
set -euo pipefail

cd "$(dirname "$0")/.."

php=8.5
if [[ "${1:-}" =~ ^8\.[0-9]+$ ]]; then
  php=$1
  shift
fi
case "$php" in
  8.5) base=public.ecr.aws/docker/library/php:8.5-cli-trixie@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618 ;;
  *)
    echo "ci/run.sh: no pinned image for PHP $php yet" >&2
    exit 2
    ;;
esac

tag="also-asked-php-ci:${php}-$(sha256sum ci/Dockerfile | cut -c1-12)"
if ! docker image inspect "$tag" > /dev/null 2>&1; then
  docker build --quiet --build-arg "PHP_IMAGE=$base" --tag "$tag" ci > /dev/null
fi

tty=()
if [ -t 0 ] && [ -t 1 ]; then
  tty=(--interactive --tty)
fi

exec docker run --rm "${tty[@]}" \
  --volume "$PWD:/app" --workdir /app \
  --user "$(id -u):$(id -g)" \
  --env HOME=/tmp/home \
  --env COMPOSER_HOME=/tmp/home/composer \
  --env COMPOSER_NO_INTERACTION=1 \
  --env "COMPOSER_POLICY_COOLDOWN_PERIOD=${COMPOSER_POLICY_COOLDOWN_PERIOD:-7 days}" \
  "$tag" "$@"
