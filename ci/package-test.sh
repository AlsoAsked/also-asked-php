#!/usr/bin/env bash
# The packaging test (plan section 4.1): build the dist with git archive, check its contents, install it into a clean
# project on the PHP floor image and run the quickstart example against the mock server.
#
#     ci/run.sh 8.3 ci/package-test.sh
#
# It runs inside the CI image, with the repository at /app.
set -euo pipefail

cd /app
work="$(mktemp -d)"
trap 'kill "${mock_pid:-0}" 2> /dev/null || true; rm -rf "$work"' EXIT

mkdir "$work/dist" "$work/app"
git archive --format=tar HEAD | tar -x -C "$work/dist"
php tools/check-dist.php "$work/dist"

cd "$work/app"
cat > composer.json << 'JSON'
{
    "repositories": [
        {"type": "path", "url": "../dist", "options": {"symlink": false, "versions": {"alsoasked/also-asked-php": "2.0.0"}}}
    ],
    "require": {"alsoasked/also-asked-php": "2.0.0", "guzzlehttp/guzzle": "^7.10 || ^8.0"},
    "config": {"allow-plugins": {}, "policy": {"cooldown": {"period": "7 days"}}}
}
JSON
composer install --no-interaction --no-progress --quiet

mkdir core
cp /app/examples/core/quickstart.php core/quickstart.php

python3 /app/conformance/mock/server.py --port 0 --port-file "$work/port" > "$work/mock.log" 2>&1 &
mock_pid=$!
for _ in $(seq 100); do
  [ -s "$work/port" ] && break
  sleep 0.1
done
[ -s "$work/port" ] || { cat "$work/mock.log"; exit 1; }

base="$(python3 - "$(cat "$work/port")" << 'PY'
import json
import sys
import urllib.request

request = urllib.request.Request(
    f"http://127.0.0.1:{sys.argv[1]}/_mock/sessions",
    data=json.dumps({"example": "quickstart", "timeScale": 0.01}).encode(),
    headers={"Content-Type": "application/json"},
    method="POST",
)
with urllib.request.urlopen(request, timeout=10) as response:
    print(json.load(response)["baseUrl"])
PY
)"

ALSOASKED_API_KEY="aa-sandbox-conformance00000000000000000000000000000" ALSOASKED_BASE_URL="$base" \
  php core/quickstart.php > "$work/out.txt"
cat "$work/out.txt"
grep -q '^Credits left: ' "$work/out.txt"
if [ -f /app/examples/expected/quickstart.txt ]; then
  diff -u /app/examples/expected/quickstart.txt "$work/out.txt"
fi
echo "package test ok on PHP $(php -r 'echo PHP_VERSION;')"
