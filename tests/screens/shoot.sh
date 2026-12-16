#!/usr/bin/env bash
# Screenshots of the six admin screens on the scratch WordPress (mock Planning Center data, no live calls).
# Needs google-chrome and Node; installs playwright-core into $TOOL (outside the repo). Output: $OUT/*.png
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
WP="$(printenv PCO_SCRATCH_WP || true)"; [ -n "$WP" ] || WP=/workspace/pco-sync-scratch/wp
WPCLI="$(printenv WP_CLI || true)"; [ -n "$WPCLI" ] || WPCLI=/workspace/ak-cm-work/wp-cli.phar
TOOL="$(printenv SHOTS_TOOL || true)"; [ -n "$TOOL" ] || TOOL=/workspace/pco-sync-shots-tool
OUT="$(printenv SHOTS_OUT || true)"; [ -n "$OUT" ] || OUT=/workspace/pco-sync-shots
export PCO_REAL_AS=1
W="php $WPCLI --path=$WP"
mkdir -p "$TOOL" "$OUT"
[ -d "$TOOL/node_modules/playwright-core" ] || (cd "$TOOL" && npm init -y >/dev/null && npm i playwright-core@1 >/dev/null)
cp "$HERE/shoot.mjs" "$TOOL/shoot.mjs"
cp "$HERE/../scratch/mock-pco.php" "$WP/wp-content/mu-plugins/mock-pco.php"
cp "$HERE/shots-env.php" "$WP/wp-content/mu-plugins/zz-shots-env.php"
OLD_URL="$($W option get siteurl)"
cleanup() {
  pkill -f "php -S 127.0.0.1:8899" || true
  rm -f "$WP/wp-content/mu-plugins/zz-shots-env.php"
  $W option update siteurl "$OLD_URL" >/dev/null; $W option update home "$OLD_URL" >/dev/null
  $W eval 'as_unschedule_all_actions("pco_sync_run"); foreach (["pco_sync_schedule_sig","planning_center_settings","pco_sync_runs","pco_sync_state"] as $o) delete_option($o);' >/dev/null
}
trap cleanup EXIT
$W eval-file "$HERE/seed.php"
$W option update siteurl http://127.0.0.1:8899 >/dev/null; $W option update home http://127.0.0.1:8899 >/dev/null
(cd "$WP" && PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:8899 -t . > /tmp/pco-shots-server.log 2>&1 &)
sleep 1
cd "$TOOL"
node shoot.mjs | grep -v '^problems'
W=900 SUFFIX=-900 ONLY=overview node shoot.mjs | grep -v '^problems'
W=900 SUFFIX=-900 ONLY=filters OPEN_DETAILS=1 node shoot.mjs | grep -v '^problems'
