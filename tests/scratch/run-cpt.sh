#!/usr/bin/env bash
# Saves the Living Springs settings, checks the post types in a fresh process, then puts default settings back.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
WP="$(printenv PCO_SCRATCH_WP || true)"; [ -n "$WP" ] || WP=/workspace/pco-sync-scratch/wp
WPCLI="$(printenv WP_CLI || true)"; [ -n "$WPCLI" ] || WPCLI=/workspace/ak-cm-work/wp-cli.phar
"$HERE/run.sh" setup-ls >/dev/null
rc=0
php "$WPCLI" --path="$WP" eval-file "$HERE/cpt-test.php" || rc=$?
php "$WPCLI" --path="$WP" option delete planning_center_settings >/dev/null
exit $rc
