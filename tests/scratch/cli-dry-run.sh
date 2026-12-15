#!/usr/bin/env bash
# wp pco sync --dry-run and wp pco status on the scratch site with mock routes. No live calls.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
WP="$(printenv PCO_SCRATCH_WP || true)"; [ -n "$WP" ] || WP=/workspace/pco-sync-scratch/wp
WPCLI="$(printenv WP_CLI || true)"; [ -n "$WPCLI" ] || WPCLI=/workspace/ak-cm-work/wp-cli.phar
cp "$HERE/mock-pco.php" "$WP/wp-content/mu-plugins/mock-pco.php"
cat > "$WP/wp-content/mu-plugins/mock-pco-cli.php" <<'PHP'
<?php
// CLI smoke routes (scratch only)
$GLOBALS['pco_mock'] = function ($url) {
  if (strpos($url, 'tag_groups') !== false) return ['body' => ['data' => [], 'links' => []]];
  if (strpos($url, 'groups/v2/groups') !== false) return ['body' => ['data' => [['type' => 'Group', 'id' => '7', 'attributes' => ['name' => 'CLI group', 'tag_ids' => []], 'relationships' => ['enrollment' => ['data' => ['id' => 'e7']]]]], 'included' => [['type' => 'Enrollment', 'id' => 'e7', 'attributes' => ['status' => 'open']]], 'links' => []]];
  return null;
};
PHP
php "$WPCLI" --path="$WP" option update planning_center_settings '{"app_id":"id","app_secret":"x","sync_enabled":"1","engine":"v2"}' --format=json >/dev/null
rc=0
php "$WPCLI" --path="$WP" pco sync --dry-run || rc=$?
php "$WPCLI" --path="$WP" pco status || rc=$?
rm -f "$WP/wp-content/mu-plugins/mock-pco-cli.php"
php "$WPCLI" --path="$WP" option delete planning_center_settings >/dev/null
exit $rc
