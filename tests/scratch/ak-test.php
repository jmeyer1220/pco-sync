<?php
// AK Church Content preset (Living Springs live field names, 2026-12-15): pco source value, provenance clone
// prefix, ak_sync_status, Group Details default map, event registration URL, manual rows untouched.
// Run: tests/scratch/run.sh ak   (mock Planning Center responses only; no live calls)
require __DIR__ . '/lib.php';
$log = sys_get_temp_dir() . '/pco-sync-test-ak.log'; @unlink($log);
ini_set('log_errors', '1'); ini_set('error_log', $log);
update_option('timezone_string', 'America/Chicago');
$imp = PlanningCenterImporter::instance();
$no_tags = ['~/tags~' => ['body' => ['data' => []]]];
$AK = ['app_id' => 'id', 'app_secret' => 'S-xyz', 'sync_enabled' => '1', 'webhook_secret' => 'HS-abc',
  'group_post_type' => 'ak_group', 'event_post_type' => 'ak_event', 'use_source_meta' => '1'];

// ---------- plain keys, default map ----------
t_reset(); t_settings($AK); t_routes($no_tags);
$imp->import_single_group(t_group_item('201', 'Tuesday group'));
$g = t_posts('ak_group')[0] ?? 0;
ok('AK: ak_source_system is "pco" (live select value)', get_post_meta($g, 'ak_source_system', true) === 'pco');
ok('AK: ak_sync_status ok after a write', get_post_meta($g, 'ak_sync_status', true) === 'ok');
ok('AK: default map fills ak_group_meeting_cadence from schedule', get_post_meta($g, 'ak_group_meeting_cadence', true) === 'Weekly');
ok('AK: default map fills ak_group_signup_url from the Church Center URL', get_post_meta($g, 'ak_group_signup_url', true) === 'https://church.example/groups/201');
ok('AK: no legacy keys', get_post_meta($g, 'group-id', true) === '' && get_post_meta($g, 'contact-email', true) === '');

// manual row with the same id is never matched or changed
t_reset(); t_settings($AK); t_routes($no_tags);
$manual = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'Manual', 'post_status' => 'publish']);
update_post_meta($manual, 'ak_source_system', 'manual'); update_post_meta($manual, 'ak_source_id', '202');
$imp->import_single_group(t_group_item('202', 'From PCO'));
ok('AK: manual row with the same source id untouched', get_post($manual)->post_title === 'Manual' && get_post_meta($manual, 'ak_sync_status', true) === '');
ok('AK: PCO group became its own post', count(t_posts('ak_group')) === 2);
t_routes(['~groups/v2/groups~' => ['body' => ['data' => [['id' => '999']], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('AK cleanup: manual row never trashed', get_post_status($manual) === 'publish');

// ---------- clone prefix (ACF "prefix field names") ----------
t_reset(); t_settings($AK + ['group_provenance_prefix' => 'ak_group_provenance_', 'event_provenance_prefix' => 'ak_event_provenance_']); t_routes($no_tags);
$imp->import_single_group(t_group_item('301', 'Prefixed')); $imp->import_single_group(t_group_item('301', 'Prefixed'));
$gp = t_posts('ak_group');
ok('prefix: idempotent on the prefixed id key', count($gp) === 1 && get_post_meta($gp[0], 'ak_group_provenance_ak_source_id', true) === '301');
ok('prefix: provenance written with prefix, not plain', get_post_meta($gp[0], 'ak_group_provenance_ak_source_system', true) === 'pco' && get_post_meta($gp[0], 'ak_group_provenance_ak_sync_status', true) === 'ok' && get_post_meta($gp[0], 'ak_source_id', true) === '');
update_post_meta($gp[0], 'ak_group_provenance_ak_sync_lock', '1');
$imp->import_single_group(t_group_item('301', 'Renamed in PCO'));
ok('prefix: lock read from the prefixed key', get_post($gp[0])->post_title === 'Prefixed');

// ---------- events: registration URL ----------
t_reset(); t_settings($AK);
t_routes([
  '~calendar/v2/events/88/tags~' => ['body' => ['data' => []]],
  '~calendar/v2/events/88/event_instances~' => ['body' => ['data' => [
    ['id' => 'b1', 'attributes' => ['starts_at' => '2027-01-10T15:00:00Z', 'ends_at' => '2027-01-10T16:00:00Z', 'church_center_url' => 'https://church.example/calendar/event/b1']],
  ]]],
]);
$imp->import_single_event(['id' => '88', 'attributes' => ['name' => 'Retreat', 'registration_url' => 'https://church.example/registrations/5']]);
$e = t_posts('ak_event')[0] ?? 0;
ok('AK events: ak_event_registration_url from Event.registration_url', get_post_meta($e, 'ak_event_registration_url', true) === 'https://church.example/registrations/5');
ok('AK events: ak_sync_status ok and source system pco', get_post_meta($e, 'ak_sync_status', true) === 'ok' && get_post_meta($e, 'ak_source_system', true) === 'pco');
ok('AK events: start in site time', get_post_meta($e, 'ak_event_start', true) === '2027-01-10 09:00:00');

// ---------- sanitize keeps the new keys clean ----------
$c = $imp->sanitize_settings(['source_system_value' => 'PCO!', 'group_provenance_prefix' => 'ak_group_provenance_']);
ok('sanitize: source system and prefix through sanitize_key', $c['source_system_value'] === 'pco' && $c['group_provenance_prefix'] === 'ak_group_provenance_');

$text = (string) @file_get_contents($log);
ok('no secret in the log', strpos($text, 'S-xyz') === false && strpos($text, 'HS-abc') === false);
delete_option('planning_center_settings'); // leave the scratch site on defaults for the other suites
t_done();
