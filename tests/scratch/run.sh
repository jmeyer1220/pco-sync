#!/usr/bin/env bash
# Scratch-WordPress test run. Mock Planning Center responses only; no live calls, no real credentials.
# Needs a WordPress on SQLite (default /workspace/pco-sync-scratch/wp) and wp-cli.phar.
#   tests/scratch/run.sh phase0|phase1
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$HERE/../.." && pwd)"
WP="$(printenv PCO_SCRATCH_WP || true)"
WPCLI="$(printenv WP_CLI || true)"
[ -n "$WP" ] || WP=/workspace/pco-sync-scratch/wp
[ -n "$WPCLI" ] || WPCLI=/workspace/ak-cm-work/wp-cli.phar
mkdir -p "$WP/wp-content/mu-plugins"
cp "$HERE/mock-pco.php" "$WP/wp-content/mu-plugins/mock-pco.php"
ln -sfn "$PLUGIN" "$WP/wp-content/plugins/pco-sync"
php "$WPCLI" --path="$WP" plugin activate pco-sync advanced-custom-fields >/dev/null 2>&1 || true
TEST="$(printf %s "$1")"
[ -n "$TEST" ] || TEST=phase0
exec php "$WPCLI" --path="$WP" eval-file "$HERE/$TEST-test.php"
