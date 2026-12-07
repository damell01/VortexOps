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

# Validate the incoming PHP in a separate checkout before altering live files.
git fetch origin "$BRANCH"
TARGET="$(git rev-parse "origin/$BRANCH")"
if ! git merge-base --is-ancestor HEAD "$TARGET" && [ "${RESET_TO_ORIGIN:-0}" != "1" ]; then
    echo "Checkout diverged; refusing deployment."
    exit 1
fi
(
    stage="$(mktemp -d)"
    trap 'rm -rf -- "$stage"' EXIT
    git archive "$TARGET" | tar -x -C "$stage"
    cd "$stage"
    find app config routes database/migrations -type f -name '*.php' -print0 |
        xargs -0 -r -n1 php -l >/dev/null
)
if [ "$BRANCH" = "Production" ]; then
    php artisan down --retry=30 --render="errors::503"
    export VORTEX_DEPLOY_MAINTENANCE_HELD=1
    sleep 5
fi
export VORTEX_DEPLOY_LOCK_HELD=1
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

# Use the same pipeline as CI. Full recovery is intentional for manual runs.
export DEPLOY_OLD_SHA=""
bash scripts/baremetal-deploy.sh "$BRANCH"
