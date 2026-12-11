#!/bin/bash
#
# Run va-decoded's PHPUnit tests in statedecoded's Docker environment, which provides PHP, MySQL
# with a test database, and Memcached. See tests/README.md.
#
#   ./docker-test.sh                              Run all tests
#   ./docker-test.sh --filter testFailedRequest   Run matching tests (any PHPUnit arguments work)
#
# Expects a statedecoded checkout beside this repository, or at STATEDECODED_DIR.

set -euo pipefail

cd "$(dirname "$0")"
VA_DECODED_DIR=$(pwd)
STATEDECODED_DIR=$(cd "${STATEDECODED_DIR:-../statedecoded}" && pwd)
export VA_DECODED_DIR

compose() {
    docker compose \
        -f "$STATEDECODED_DIR/deploy/docker-compose.yml" \
        -f "$VA_DECODED_DIR/tests/docker-compose.yml" \
        --profile cache \
        "$@"
}

# Start statedecoded's stack if it isn't running (its script builds the image and imports sample
# data), and shut it down afterward if we started it, as statedecoded's docker-test.sh does.
if compose ps --status running --services 2>/dev/null | grep -q "^app$"; then
    STARTED=false
else
    STARTED=true
    "$STATEDECODED_DIR/deploy/docker-run.sh"
fi

cleanup() {
    if [ "$STARTED" = true ]; then
        compose down
    fi
}
trap cleanup EXIT

# Recreate the app container with this repository mounted in, and start Memcached. Does nothing if
# both are already so.
compose up -d --wait app memcached

# The tests need laws_meta.edition_id, which a migration adds to the test database.
compose exec -T app php statedecoded -c=deploy/docker/config/config-test.inc.docker.php migrate

compose exec -T \
    -e STATEDECODED_DIR=/var/www/html \
    -e STATEDECODED_CONFIG=/var/www/html/deploy/docker/config/config-test.inc.docker.php \
    -e MEMCACHED_HOST=memcached \
    app vendor/bin/phpunit -c /va-decoded/tests/phpunit.xml "$@"
