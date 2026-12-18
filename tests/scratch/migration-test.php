<?php
// Phase 5: 1.x -> 2.0 settings upgrade and the two presets. Run: tests/scratch/run.sh migration
require __DIR__ . '/lib.php';
use ArtSpeak\PcoSync\Migration;
use ArtSpeak\PcoSync\Presets;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

$pl = PlanningCenterImporter::instance()->plugin();
$m = $pl->migration;
function mig_reset(?array $opt): void {
  t_reset();
  delete_option(Migration::SCHEMA_OPTION); delete_option(Migration::LOG_OPTION); delete_option(Schedule::SIG); delete_option(State::STATE);
  $GLOBALS['as_store'] = [];
  delete_option(Settings::OPTION);
  if ($opt !== null) add_option(Settings::OPTION, $opt); // stored as given, like a 1.x site
}

ok('version header and constant are 2.0.0-beta.2', PCO_SYNC_VERSION === '2.0.0-beta.2' && strpos((string) file_get_contents(PCO_SYNC_FILE), 'Version: 2.0.0-beta.2') !== false);

// ---------- harvest.church-shaped 1.x settings ----------
$harvest = ['app_id' => 'id-h', 'app_secret' => 'S-harvest', 'webhook_secret' => 'HS-harvest', 'frequency' => 'hourly', 'sync_enabled' => 0];
mig_reset($harvest);
$pl->state->set_cursor('preview_at', '2026-01-01T00:00:00+00:00');
$rec = $m->maybe_run();
$o = get_option(Settings::OPTION);
ok('harvest: migration ran once and recorded "from 1.x"', is_array($rec) && $rec['from'] === '1.x' && (int) get_option(Migration::SCHEMA_OPTION) === Migration::SCHEMA && $m->record()['preset'] === 'legacy');
ok('harvest: Legacy preset, 1.x compatible engine', $o['preset'] === 'legacy' && $o['engine'] === 'legacy' && $pl->settings->engine() === 'legacy');
ok('harvest: schedule off and cleanup off after upgrade', (int) $o['schedule_enabled'] === 0 && $o['cleanup'] === 'off');
ok('harvest: preview required again (preview_at cleared)', $pl->state->cursor('preview_at') === '');
ok('harvest: credentials and the sync switch kept exactly', $o['app_id'] === 'id-h' && $o['app_secret'] === 'S-harvest' && $o['webhook_secret'] === 'HS-harvest' && (int) $o['sync_enabled'] === 0);
ok('harvest: unused 1.x frequency removed and noted', !array_key_exists('frequency', $o) && (bool) array_filter($rec['changes'], fn($c) => strpos($c, 'Import Frequency') !== false));
ok('harvest: 1.x targets unchanged (groups, groups-id, automatic group_* filters, open-enrollment rule)', $pl->settings->post_type_for('groups') === 'groups' && $pl->settings->source_id_key('groups') === 'groups-id' && !isset($o['group_filters']) && !isset($o['group_rules']));
ok('harvest: nothing scheduled', empty($GLOBALS['as_store']));
ok('migration record holds no secret', strpos(wp_json_encode($m->record()), 'S-harvest') === false && strpos(wp_json_encode($m->record()), 'HS-harvest') === false);
$again = $m->maybe_run();
ok('second run: does nothing', $again === null && get_option(Settings::OPTION) === $o);

// Legacy behaviour after upgrade: Sync now queues the 1.x import, but no cleanup job while cleanup is off.
update_option(Settings::OPTION, array_merge($o, ['sync_enabled' => 1]));
$GLOBALS['as_calls'] = [];
$pl->sync_now();
$hooks = array_column($GLOBALS['as_calls'], 0);
ok('after upgrade: Sync now queues the 1.x import without the cleanup job', in_array('planning_center_import_groups', $hooks, true) && !in_array('planning_center_cleanup_missing_posts', $hooks, true));
$GLOBALS['http_log'] = [];
$pl->cleanup->run();
ok('after upgrade: a leftover 1.x cleanup job does nothing while cleanup is off', empty($GLOBALS['http_log']));
$GLOBALS['as_calls'] = [];
update_option(Settings::OPTION, array_merge($o, ['sync_enabled' => 0]));
$pl->sync_now();
ok('Sync now works even with automatic sync off (explicit request)', in_array('planning_center_import_groups', array_column($GLOBALS['as_calls'], 0), true));

// ---------- 1.1 AK (Living Springs) settings ----------
mig_reset(['app_id' => 'id', 'app_secret' => 'S-ak', 'group_post_type' => 'ak_group', 'event_post_type' => 'ak_event', 'use_source_meta' => 1, 'import_events' => 1, 'sync_enabled' => 1, 'group_provenance_prefix' => 'ak_group_provenance_']);
$m->maybe_run();
$o = get_option(Settings::OPTION);
ok('AK: AK Church Content preset, 2.0 engine', $o['preset'] === 'ak' && $o['engine'] === 'v2');
ok('AK: post types, source meta, prefix and events kept', $o['group_post_type'] === 'ak_group' && $o['event_post_type'] === 'ak_event' && (int) $o['use_source_meta'] === 1 && $o['group_provenance_prefix'] === 'ak_group_provenance_' && (int) $o['import_events'] === 1);
ok('AK: no hard-coded rule, no filters until chosen', $o['group_rules'] === [] && $o['group_filters'] === [] && $o['event_filters'] === []);
ok('AK: schedule and cleanup off', (int) $o['schedule_enabled'] === 0 && $o['cleanup'] === 'off');
mig_reset(['app_id' => 'id', 'app_secret' => 'S', 'group_post_type' => 'church_group', 'use_source_meta' => 1]);
$m->maybe_run();
$o = get_option(Settings::OPTION);
ok('AK with a custom group post type: kept', $o['preset'] === 'ak' && $o['group_post_type'] === 'church_group');

// ---------- new install ----------
mig_reset(null);
$rec = $m->maybe_run();
ok('new install: recorded, no settings written', $rec['from'] === 'new install' && get_option(Settings::OPTION) === false && (int) get_option(Migration::SCHEMA_OPTION) === 2);

// ---------- presets ----------
$ak = Presets::apply('ak', ['app_secret' => 'keep', 'schedule_enabled' => 1, 'cleanup' => 'trash', 'group_rules' => ['tags_any' => ['5']]]);
ok('preset AK: sets targets and engine, keeps credentials, schedule, cleanup and chosen rules', $ak['group_post_type'] === 'ak_group' && $ak['engine'] === 'v2' && $ak['use_source_meta'] === 1 && $ak['app_secret'] === 'keep' && $ak['schedule_enabled'] === 1 && $ak['cleanup'] === 'trash' && $ak['group_rules'] === ['tags_any' => ['5']] && $ak['group_filters'] === []);
$lg = Presets::apply('legacy', $ak);
ok('preset Legacy: 1.x targets, removes rules and filters (1.x defaults return)', $lg['group_post_type'] === 'groups' && $lg['engine'] === 'legacy' && $lg['use_source_meta'] === 0 && !isset($lg['group_rules']) && !isset($lg['group_filters']) && $lg['app_secret'] === 'keep');
ok('preset: unknown name changes nothing', Presets::apply('nope', ['a' => 1]) === ['a' => 1]);
ok('detect: 1.x default = legacy, source meta or ak_ post type = ak', Presets::detect([]) === 'legacy' && Presets::detect(['use_source_meta' => 1]) === 'ak' && Presets::detect(['event_post_type' => 'ak_event']) === 'ak' && Presets::detect(['preset' => 'legacy', 'use_source_meta' => 1]) === 'legacy');

mig_reset(null); update_option(Migration::SCHEMA_OPTION, 2);
t_done();
