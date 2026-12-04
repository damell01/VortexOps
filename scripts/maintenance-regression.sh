#!/usr/bin/env bash
set -euo pipefail
umask 077
ROOT="$(git rev-parse --show-toplevel)"
cd "$ROOT"
COMMIT="$(git rev-parse HEAD)"
if [ ! -f vendor/bin/phpunit ]; then
    echo "PHPUnit unavailable in current vendor directory; install development dependencies in a separate checkout."
    exit 1
fi
php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || { echo "pdo_sqlite is required"; exit 1; }
WORK="$(mktemp -d /tmp/vortex-regression.XXXXXXXX)"
LOG="$(mktemp /tmp/vortex-regression-results.XXXXXXXX)"
trap 'rm -rf -- "$WORK"' EXIT
git archive "$COMMIT" | tar -x -C "$WORK"
cp -a "$ROOT/vendor" "$WORK/vendor"
cd "$WORK"
# Vite assets are generated at deployment and are not in git archive.
# Copy only compiled assets, never the production environment or storage.
if [ -f "$ROOT/public/build/manifest.json" ]; then
    mkdir -p public/build
    cp -a "$ROOT/public/build/." public/build/
else
    echo "Compiled Vite assets missing; build the release assets before running browser/page tests."
    exit 1
fi
rm -f public/hot
if [ -n "$(find public/build -type l -print -quit)" ]; then
    echo "Refusing regression run: compiled assets contain symbolic links."
    exit 1
fi
# Remove archived environment overrides and cached application state.
# Keep package discovery manifests; regenerate config/routes from test settings.
find . -maxdepth 1 -type f -name '.env*' -delete
rm -f bootstrap/cache/config.php bootstrap/cache/routes*.php bootstrap/cache/events.php
# A symlinked vendor package could escape the temporary checkout.
if [ -n "$(find vendor -type l ! -path 'vendor/bin/*' -print -quit)" ]; then
    echo "Refusing regression run: vendor contains symbolic links outside the expected bin directory."
    exit 1
fi
mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
# Empty environment prevents inherited application credentials and service URLs.
# PHPUnit supplies the test APP_KEY from the committed configuration.
echo "Testing release $COMMIT; private log: $LOG"
set +e
env -i PATH="$PATH" HOME="$WORK" APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=null WHATNOT_SELLER_LIVE_REQUESTS_ENABLED=false WHATNOT_SELLER_SYNC_SCHEDULER_ENABLED=false php vendor/bin/phpunit --configuration phpunit.xml --testsuite=Feature --filter="${1:-Inventory|Payroll|PayRun|Payout|LoanRepayment|TimeTracking|TimeEntry|EstillPayroll|StreamerLog|StreamerReport|Fulfillment|WhatnotApi|ActivityLog|SystemHealth|VerifyDatabaseBackup|WhatnotSchedule|SecurityRegression|AccountInvite|Impersonation|StorageRetention}" > "$LOG" 2>&1
RESULT=$?
set -e
tail -80 "$LOG"
echo "Release: $COMMIT"
echo "Test exit status: $RESULT"
echo "Full private results: $LOG"
exit "$RESULT"
