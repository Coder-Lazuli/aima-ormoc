#!/usr/bin/env bash
# Runs the Pest tests on THIS checkout's own test database.
#
# The database is TEST_DB_DATABASE from this checkout's .env (a worktree's owner-assigned one), else the default
# aima_ormoc_test. An environment variable is what overrides phpunit.xml; a value set in a shell does not last between an
# agent's commands, so each run goes through this script.
#
# Usage: bash scripts/test.sh tests/Feature/Domain/SomeTest.php [more artisan test options]
set -euo pipefail

cd "$(dirname "$0")/.."

database="$(grep -s '^TEST_DB_DATABASE=' .env | head -1 | cut -d= -f2- | tr -d '\r"' || true)"

dev="$(grep -s '^DB_DATABASE=' .env | head -1 | cut -d= -f2- | tr -d '\r"' || true)"

if [ -n "$database" ] && [ "$database" = "$dev" ]; then
    echo "TEST_DB_DATABASE is the same as DB_DATABASE ($dev): the tests would wipe your dev database. Use a separate one." >&2
    exit 1
fi

if [ -e bootstrap/cache/config.php ]; then
    echo "bootstrap/cache/config.php exists: tests would read the cached config, not the test database. Remove it first." >&2
    exit 1
fi

# XAMPP's PHP on Windows cannot find its OpenSSL configuration file, which making an encryption key needs (browser push,
# B176). Point it at the one XAMPP ships, unless the machine already sets one.
if [ -z "${OPENSSL_CONF:-}" ] && command -v cygpath >/dev/null 2>&1; then
    openssl_conf="$(dirname "$(command -v php)")/extras/ssl/openssl.cnf"
    if [ -f "$openssl_conf" ]; then
        export OPENSSL_CONF="$(cygpath -w "$openssl_conf")"
    fi
fi

DB_DATABASE="${database:-aima_ormoc_test}" exec php artisan test "$@"
