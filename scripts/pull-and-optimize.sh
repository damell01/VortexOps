#!/bin/bash

# VortexOps Pull & Optimize Script
# Quick script to pull changes and optimize

set -eo pipefail

BRANCH="${1:-$(git rev-parse --abbrev-ref HEAD)}"

# Serialize deployments for this checkout; do not touch shared application locks.
if command -v flock >/dev/null 2>&1; then
    exec 9>"$(git rev-parse --absolute-git-dir)/vortex-deploy.lock"
    if ! flock -n 9; then
        echo "Another deployment is already running for this checkout."
        exit 1
    fi
fi
if [ "$(git rev-parse --abbrev-ref HEAD)" != "$BRANCH" ]; then
    echo "Refusing deployment: current branch does not match requested branch."
    exit 1
fi
if ! git diff --quiet || ! git diff --cached --quiet; then
    echo "Refusing deployment: tracked local changes exist."
    exit 1
fi

echo "════════════════════════════════════════════════════════════"
echo "VortexOps Pull & Optimize"
echo "Branch: $BRANCH"
echo "════════════════════════════════════════════════════════════"
echo ""

# Record the previous revision for troubleshooting; never roll back live data automatically.
PREVIOUS_REVISION="$(git rev-parse HEAD)"
echo "Previous revision: $PREVIOUS_REVISION"

# Git operations
echo "📥 Pulling changes..."
git fetch origin
if ! git merge-base --is-ancestor HEAD "origin/$BRANCH"; then
    # This checkout has commits GitHub's $BRANCH doesn't (made on the server,
    # or left from an older history), so a fast-forward pull is impossible.
    if [ "${RESET_TO_ORIGIN:-0}" = "1" ]; then
        BACKUP="backup/server-$BRANCH-$(date +%Y%m%d-%H%M%S)"
        git branch "$BACKUP" HEAD
        if ! git diff --quiet || ! git diff --cached --quiet; then
            echo "✖ Tracked local changes detected; refusing reset. Backup branch: $BACKUP"
            exit 1
        fi
        git reset --hard "origin/$BRANCH"
        echo "↺ Reset to origin/$BRANCH. The server's old commits are kept on branch $BACKUP."
    else
        echo "✖ This checkout has diverged from origin/$BRANCH. Commits only on this server:"
        git log -20 --oneline "origin/$BRANCH..HEAD"
        echo ""
        echo "  To match GitHub (the commits above are kept on a backup branch):"
        echo "    RESET_TO_ORIGIN=1 bash scripts/pull-and-optimize.sh $BRANCH"
        exit 1
    fi
else
    git pull origin "$BRANCH" --ff-only
fi
echo "✓ Changes pulled"
echo "Target revision: $(git rev-parse HEAD)"
echo ""

# Validate application PHP before rebuilding assets or running migrations.
echo "Validating application PHP..."
find app config routes database/migrations -type f -name '*.php' -print0 |
    xargs -0 -r -n1 php -l >/dev/null
echo "Application PHP syntax passed"

# PHP dependencies
echo "📦 Installing PHP dependencies..."
composer install --no-interaction --prefer-dist --optimize-autoloader
echo "✓ PHP dependencies installed"
echo ""

# Node dependencies
echo "📦 Installing Node dependencies..."
npm ci
echo "✓ Node dependencies installed"
echo ""

# Build assets
echo "🎨 Building assets..."
bash scripts/build-assets.sh
echo "✓ Assets built"
echo ""

# Clear and optimize
echo "⚡ Clearing caches..."
# Shared application cache contains live import locks, cursors and health state.
# Deployment must not flush it while workers are active.
echo "✓ Shared application cache preserved"
php artisan config:clear
# Keep the existing route cache readable until its replacement is complete.
echo "✓ Live compiled views preserved"
echo "✓ Caches cleared"
echo ""

echo "📦 Optimizing..."
php artisan config:cache
# Build routes at a separate path on the same filesystem and publish by
# atomic rename. Artisan processes that detected a cached route file can
# still require it while the new cache is being generated.
(
    route_cache="$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo $app->getCachedRoutesPath();')"
    route_tmp="$(mktemp "$(dirname "$route_cache")/.vortex-routes-XXXXXX")"
    trap 'rm -f -- "$route_tmp"' EXIT
    rm -f -- "$route_tmp"
    APP_ROUTES_CACHE="$route_tmp" php artisan route:cache
    test -s "$route_tmp"
    php -l "$route_tmp" >/dev/null
    if [ -f "$route_cache" ]; then
        chmod --reference="$route_cache" "$route_tmp"
        if [ "$(id -u)" -eq 0 ]; then chown --reference="$route_cache" "$route_tmp"; fi
    fi
    mv -f -- "$route_tmp" "$route_cache"
)
# Compile into a private sibling directory, then publish individual files
# atomically. Never delete existing compiled paths during live requests.
(
    view_cache="$(php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("view.compiled");')"
    test -d "$view_cache"
    view_tmp="$(mktemp -d "$(dirname "$view_cache")/.vortex-views-XXXXXX")"
    trap 'rm -rf -- "$view_tmp"' EXIT
    php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class); $kernel->bootstrap(); $app["config"]->set("view.compiled", $argv[1]); exit($kernel->call("view:cache"));' "$view_tmp"
    find "$view_tmp" -type f -name '*.php' -print0 | xargs -0 -r -n1 php -l >/dev/null
    for compiled in "$view_tmp"/*.php; do
        [ -f "$compiled" ] || continue
        target="$view_cache/$(basename "$compiled")"
        if [ -f "$target" ]; then
            chmod --reference="$target" "$compiled"
            if [ "$(id -u)" -eq 0 ]; then chown --reference="$target" "$compiled"; fi
        else
            chmod 664 "$compiled"
            if [ "$(id -u)" -eq 0 ]; then chown --reference="$view_cache" "$compiled"; fi
        fi
        mv -f -- "$compiled" "$target"
    done
    echo "✓ Compiled Blade templates validated and published without clearing live views"
)

# Filament keeps its own cache of registered pages, resources and icons, and
# it is not touched by view:cache or route:cache. A release that adds a page
# — the Handbook, Import Sheet — has it missing from the sidebar until this
# runs, which looks like the deploy silently skipped a file.
php artisan filament:optimize-clear
php artisan filament:optimize
echo "✓ Application optimized (Laravel and Filament)"
echo ""

# Screenshots and other public files are served straight off disk, so a new
# one is live as soon as it is pulled. Nothing to do for them — noted here
# because the handbook's pictures are the thing most likely to look stale,
# and a stale one means a browser cache, not a bad deploy.

# Database
echo "🗄️  Running migrations..."
php artisan migrate --force
echo "✓ Migrations complete"
echo ""

# Dev / staging only: keep the Fulfillment Center demo (shows mid-packing, an
# issue, a paused station, schedule, whiteboard activity). Rebuilt only when it
# is missing or a few days old, so your own clicking around is kept. The
# command refuses to run on a production site; FULFILLMENT_DEMO=0 skips it,
# FULFILLMENT_DEMO=fresh rebuilds it from scratch. It prints the demo manager
# and packer sign-ins (fulfillment-admin@ / fulfillment-worker@vortexops.test)
# and the walkthrough; `php artisan fulfillment:demo --logins` shows them again.
if [ "$BRANCH" != "Production" ] && [ "${FULFILLMENT_DEMO:-1}" != "0" ] && php artisan list --raw 2>/dev/null | grep '^fulfillment:demo' >/dev/null; then
    echo "🎬 Fulfillment demo..."
    if [ "${FULFILLMENT_DEMO:-1}" = "fresh" ]; then
        php artisan fulfillment:demo || echo "⚠ Fulfillment demo skipped"
    else
        php artisan fulfillment:demo --refresh || echo "⚠ Fulfillment demo skipped"
    fi
    echo ""
fi

# Long-running processes are still holding the old code.
#
# PHP-FPM caches compiled bytecode in OPcache, so until it is reloaded the
# site keeps serving the classes it read at boot — a pull that looks like it
# did nothing. Queue workers are worse: each one loaded the app once and
# keeps it in memory until it exits, so they carry the previous release
# until told otherwise.
echo "♻️  Reloading long-running processes..."

# The FPM unit is named for the PHP version, which differs between hosts.
# Prefer the active service matching CLI PHP, with an explicit override for
# hosts where nginx uses a different PHP version. Never select an inactive unit.
PHP_SERIES="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
FPM_UNIT="${VORTEX_FPM_UNIT:-php${PHP_SERIES}-fpm.service}"
if ! systemctl is-active --quiet "$FPM_UNIT"; then
    FPM_UNIT=""
fi

if [ -n "$FPM_UNIT" ]; then
    if { [ "$(id -u)" -eq 0 ] && systemctl reload "$FPM_UNIT"; } || { [ "$(id -u)" -ne 0 ] && sudo -n systemctl reload "$FPM_UNIT"; }; then
        echo "✓ Reloaded $FPM_UNIT (OPcache cleared)"
    else
        echo "⚠ Could not reload $FPM_UNIT without a password. Run:"
        echo "    sudo systemctl reload $FPM_UNIT"
        echo "  Until you do, the site keeps serving the old code."
    fi
else
    echo "⚠ No active matching PHP-FPM service found. Set VORTEX_FPM_UNIT to the actual nginx upstream service or reload it manually."
fi

# Signals every worker to finish its current job and exit; systemd starts
# a fresh one. Needs no sudo, and is a no-op when nothing is listening.
php artisan queue:restart
echo "✓ Queue workers signalled to restart"
echo ""

echo "════════════════════════════════════════════════════════════"
echo "✅ Pull & Optimize Complete!"
echo "════════════════════════════════════════════════════════════"
echo ""
echo "Deployed. If anything still looks like the old version, the FPM"
echo "reload above is the first thing to check."
echo ""
