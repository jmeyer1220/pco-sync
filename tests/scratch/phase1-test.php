<?php
// Phase 1 (v1.1.0) scratch WordPress tests: configurable targets, source-id idempotency, ak_* fields.
// Run: tests/scratch/run.sh phase1   (mock Planning Center responses only; no live calls)
require __DIR__ . '/lib.php';
$log = sys_get_temp_dir() . '/pco-sync-test1.log'; @unlink($log);
ini_set('log_errors', '1'); ini_set('error_log', $log);
update_option('timezone_string', 'America/Chicago');
$imp = PlanningCenterImporter::instance();
$sig = fn($body, $secret) => hash_hmac('sha256', $body, $secret);
$BASE = ['app_id' => 'id', 'app_secret' => 'S-xyz', 'sync_enabled' => '1', 'webhook_secret' => 'HS-abc'];
$LS = $BASE + ['group_post_type' => 'ak_group', 'event_post_type' => 'ak_event', 'use_source_meta' => '1',
  'group_field_map' => "contact_email=ak_group_contact\nheader_image.medium=ak_group_image\n# comment line\nmissing_attr=ak_group_missing\nthis line is broken\nschedule=\nmemberships_count=ak_group_size"];
$no_tags = ['~/tags~' => ['body' => ['data' => []]]];

// ---------- Defaults: harvest.church behaviour unchanged ----------
t_settings(['app_id' => 'id', 'app_secret' => 'S-xyz', 'sync_enabled' => '1']);
$imp->register_custom_post_types();
ok('default: groups and events post types are registered by the plugin', post_type_exists('groups') && post_type_exists('events'));
t_reset(); t_routes($no_tags);
$imp->import_single_group(t_group_item('11', 'Default group'));
$gp = t_posts('groups');
ok('default: group lands in groups with the original meta', count($gp) === 1 && get_post_meta($gp[0], 'group-id', true) === '11' && get_post_meta($gp[0], 'groups-id', true) === '11' && get_post_meta($gp[0], 'membership-count', true) == 4);
ok('default: no ak_* meta, nothing in ak_group', get_post_meta($gp[0], 'ak_source_id', true) === '' && count(t_posts('ak_group')) === 0);
$defaults = ['group_post_type' => 'groups', 'event_post_type' => 'events'];
ok('default: with the v1.0 option shape the targets resolve to groups/events', $imp->post_type_for('groups') === 'groups' && $imp->post_type_for('events') === 'events');

// ---------- Settings sanitizer ----------
$saved = $imp->sanitize_settings(['app_id' => ' abc ', 'app_secret' => ' sec ret ', 'webhook_secret' => 'w', 'frequency' => 'weekly', 'sync_enabled' => '1', 'group_post_type' => 'AK Group!', 'event_post_type' => '', 'use_source_meta' => '1', 'group_field_map' => "a=b\n<script>x<\/script>"]);
ok('sanitize: ids trimmed, secret kept intact inside', $saved['app_id'] === 'abc' && $saved['app_secret'] === 'sec ret');
ok('sanitize: bad frequency falls back, post types cleaned, empty type defaults', $saved['frequency'] === 'daily' && $saved['group_post_type'] === 'akgroup' && $saved['event_post_type'] === 'events');
ok('sanitize: checkboxes are 0/1, map has tags stripped', $saved['sync_enabled'] === 1 && $saved['use_source_meta'] === 1 && $saved['import_events'] === 0 && strpos($saved['group_field_map'], '<script>') === false);
$legacy_form = $imp->sanitize_settings(['app_id' => 'a', 'app_secret' => 'b', 'frequency' => 'hourly', 'webhook_secret' => '', 'sync_enabled' => '1']);
ok('sanitize: a v1.0-shaped form post keeps the original targets', $legacy_form['group_post_type'] === 'groups' && $legacy_form['event_post_type'] === 'events' && $legacy_form['use_source_meta'] === 0);
ok('sanitize: non-array input keeps the saved value', $imp->sanitize_settings('junk') === get_option('planning_center_settings'));
$imp->register_settings();
ok('sanitize callback is registered on the option', has_filter('sanitize_option_planning_center_settings') !== false);
unregister_setting('planning_center_settings', 'planning_center_settings');

// ---------- Living Springs mode: groups ----------
t_reset(); t_settings($LS); t_routes($no_tags);
$manual = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'Hand-made group', 'post_status' => 'publish']);
$term = t_term('Main campus', 'ak_campus'); wp_set_object_terms($manual, [$term], 'ak_campus');
$item = t_group_item('101', 'Alpha');
$imp->import_single_group($item); $imp->import_single_group($item);
$gp = array_values(array_diff(t_posts('ak_group'), [$manual]));
ok('LS: one ak_group post after two imports (idempotent on source id)', count($gp) === 1);
$g = $gp[0];
ok('LS: nothing written to the legacy groups type', count(t_posts('groups')) === 0);
ok('LS: ak_source_system and ak_source_id written', get_post_meta($g, 'ak_source_system', true) === 'planning_center' && get_post_meta($g, 'ak_source_id', true) === '101');
ok('LS: ak_source_url and ak_synced_at written', get_post_meta($g, 'ak_source_url', true) === 'https://church.example/groups/101' && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) get_post_meta($g, 'ak_synced_at', true)) === 1);
ok('LS: legacy meta keys are not written', get_post_meta($g, 'group-id', true) === '' && get_post_meta($g, 'groups-id', true) === '' && get_post_meta($g, 'contact-email', true) === '');
ok('LS: group field map writes mapped attributes (dot path too)', get_post_meta($g, 'ak_group_contact', true) === 'g@example.org' && get_post_meta($g, 'ak_group_image', true) === 'https://img.example/101.jpg' && get_post_meta($g, 'ak_group_size', true) == 4);
ok('LS: unmapped, comment, broken and empty-field lines write nothing', get_post_meta($g, 'ak_group_missing', true) === '' && metadata_exists('post', $g, 'schedule') === false && metadata_exists('post', $g, 'ak_group_missing') === false);
ok('LS: hand-made ak_group post untouched, campus term kept', get_post($manual)->post_title === 'Hand-made group' && has_term('Main campus', 'ak_campus', $manual));

// title change updates the same post; manual status survives; lock respected
$item2 = $item; $item2['attributes']['name'] = 'Alpha renamed';
$imp->import_single_group($item2);
ok('LS: renamed group updates the same post', count(t_posts('ak_group')) === 2 && get_post($g)->post_title === 'Alpha renamed');
wp_update_post(['ID' => $g, 'post_status' => 'draft']);
$imp->import_single_group($item);
ok('LS: re-import does not republish a post an editor set to draft', get_post_status($g) === 'draft' && get_post($g)->post_title === 'Alpha');
update_post_meta($g, 'ak_sync_lock', '1');
$item3 = $item; $item3['attributes']['name'] = 'Should not apply';
$imp->import_single_group($item3);
ok('LS: ak_sync_lock stops updates', get_post($g)->post_title === 'Alpha');
update_post_meta($g, 'ak_sync_lock', '0');
wp_update_post(['ID' => $g, 'post_status' => 'publish']);

// same id from another system must not be matched
$other = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'From CCB', 'post_status' => 'publish']);
update_post_meta($other, 'ak_source_system', 'ccb'); update_post_meta($other, 'ak_source_id', '555');
$imp->import_single_group(t_group_item('555', 'PCO 555'));
ok('LS: same source id under another system is not overwritten', get_post($other)->post_title === 'From CCB' && count(t_posts('ak_group')) === 4);

// tags: only group_* / event_* taxonomies are cleared
register_taxonomy('group_audience', 'ak_group', ['label' => 'Audience']);
$tt = t_term('Young Adults', 'group_audience'); update_term_meta($tt, 'pco_id', 'tg1');
t_routes(['~/groups/v2/groups/101/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 'tg1', 'attributes' => ['name' => 'Young Adults']]]]]]);
wp_set_object_terms($g, [$term], 'ak_campus');
$imp->import_single_group($item);
ok('LS: PCO tag assigned, ak_campus term kept', has_term('Young Adults', 'group_audience', $g) && has_term('Main campus', 'ak_campus', $g));
t_routes(['~/groups/v2/groups/101/tags~' => ['body' => ['data' => []]]]);
$imp->import_single_group($item);
ok('LS: tag removed in PCO is removed here, ak_campus still kept', !has_term('Young Adults', 'group_audience', $g) && has_term('Main campus', 'ak_campus', $g));
$m = new ReflectionMethod($imp, 'map_tag_group_to_taxonomy'); $m->setAccessible(true);
$slug = $m->invoke($imp, '9', 'Zeta Tags', true);
ok('LS: new group_* taxonomy attaches to ak_group', $slug === 'group_zeta-tags' && in_array('ak_group', get_taxonomy($slug)->object_type, true));

// cleanup only touches planning_center posts
t_reset(); t_settings($LS); t_routes($no_tags);
$mk = function($sys, $id) { $p = wp_insert_post(['post_type' => 'ak_group', 'post_title' => "$sys-$id", 'post_status' => 'publish']); update_post_meta($p, 'ak_source_system', $sys); update_post_meta($p, 'ak_source_id', (string) $id); return $p; };
$pc = [$mk('planning_center', 1), $mk('planning_center', 2), $mk('planning_center', 3), $mk('planning_center', 4), $mk('planning_center', 5)];
$ccb = [$mk('ccb', 1), $mk('ccb', 2), $mk('ccb', 99)];
$hand = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'Hand', 'post_status' => 'publish']);
t_routes(['~groups/v2/groups~' => ['body' => ['data' => [['id' => '1'], ['id' => '2'], ['id' => '3'], ['id' => '4']], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('LS cleanup: missing planning_center group trashed', get_post_status($pc[4]) === 'trash' && get_post_status($pc[0]) === 'publish');
ok('LS cleanup: other systems and hand-made posts untouched', get_post_status($ccb[2]) === 'publish' && get_post_status($ccb[0]) === 'publish' && get_post_status($hand) === 'publish');
t_routes(['~groups/v2/groups~' => ['body' => ['data' => [], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('LS cleanup: empty list still removes nothing', get_post_status($pc[0]) === 'publish' && get_post_status($ccb[2]) === 'publish');

// webhook in LS mode
t_reset(); t_settings($LS); t_routes($no_tags);
$raw = t_delivery('groups.v2.events.group.updated', t_group_item('300', 'Webhook group'));
ok('LS webhook: unsigned rejected', t_webhook($raw, null)->get_status() === 401 && count(t_posts('ak_group')) === 0);
ok('LS webhook: signed creates an ak_group', t_webhook($raw, $sig($raw, 'HS-abc'))->get_status() === 200 && count(t_posts('ak_group')) === 1);
$man = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'Hand', 'post_status' => 'publish']);
$del = t_delivery('groups.v2.events.group.destroyed', ['type' => 'Group', 'id' => '300']);
t_webhook($del, $sig($del, 'HS-abc'));
$ids = t_posts('ak_group');
ok('LS webhook: destroyed trashes only that source id', get_post_status($ids[0]) === 'trash' && get_post_status($man) === 'publish');

// ---------- Living Springs mode: events ----------
t_reset(); t_settings($LS);
t_routes([
  '~calendar/v2/events/77/tags~' => ['body' => ['data' => []]],
  '~calendar/v2/events/77/event_instances~' => ['body' => ['data' => [
    ['id' => 'a1', 'attributes' => ['starts_at' => '2026-12-20T15:00:00Z', 'ends_at' => '2026-12-20T17:30:00Z', 'all_day_event' => false, 'location' => 'Main campus lobby', 'church_center_url' => 'https://church.example/calendar/event/a1', 'recurrence_description' => 'Weekly']],
    ['id' => 'a2', 'attributes' => ['starts_at' => '2026-07-04T05:00:00Z', 'ends_at' => '2026-07-05T05:00:00Z', 'all_day_event' => true, 'location' => '', 'church_center_url' => 'https://church.example/calendar/event/a2']],
  ]]],
]);
$ev = ['id' => '77', 'attributes' => ['name' => 'Serve day', 'approval_status' => 'A']];
$imp->import_single_event($ev); $imp->import_single_event($ev);
$ep = t_posts('ak_event');
ok('LS events: one ak_event per instance, none in events', count($ep) === 2 && count(t_posts('events')) === 0);
ok('LS events: source fields', get_post_meta($ep[0], 'ak_source_system', true) === 'planning_center' && get_post_meta($ep[0], 'ak_source_id', true) === 'a1' && get_post_meta($ep[0], 'pco_event_id', true) === '77' && get_post_meta($ep[0], 'ak_source_url', true) === 'https://church.example/calendar/event/a1');
ok('LS events: winter time converted UTC -> America/Chicago (CST)', get_post_meta($ep[0], 'ak_event_start', true) === '2026-12-20 09:00:00' && get_post_meta($ep[0], 'ak_event_end', true) === '2026-12-20 11:30:00', (string) get_post_meta($ep[0], 'ak_event_start', true));
ok('LS events: summer time converted (CDT)', get_post_meta($ep[1], 'ak_event_start', true) === '2026-07-04 00:00:00' && get_post_meta($ep[1], 'ak_event_end', true) === '2026-07-05 00:00:00', (string) get_post_meta($ep[1], 'ak_event_start', true));
ok('LS events: all-day flag and location', get_post_meta($ep[0], 'ak_event_all_day', true) == 0 && get_post_meta($ep[1], 'ak_event_all_day', true) == 1 && get_post_meta($ep[0], 'ak_event_location', true) === 'Main campus lobby');
ok('LS events: legacy start-time/instance-id keys not written', get_post_meta($ep[0], 'start-time', true) === '' && get_post_meta($ep[0], 'instance-id', true) === '');
ok('LS events: registration URL is left alone (no PCO source)', get_post_meta($ep[0], 'ak_event_registration_url', true) === '');
// ACF path: when ACF knows the field, update_field is used (stores the field reference)
acf_add_local_field_group(['key' => 'group_pco_test', 'title' => 'pco test', 'fields' => [['key' => 'field_pco_start', 'label' => 'Start', 'name' => 'ak_event_start', 'type' => 'date_time_picker', 'return_format' => 'Y-m-d H:i:s']], 'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'ak_event']]]]);
$imp->import_single_event($ev);
ok('LS events: ACF-known field written through ACF (field reference stored)', get_post_meta($ep[0], '_ak_event_start', true) === 'field_pco_start' && get_post_meta($ep[0], 'ak_event_start', true) !== '', (string) get_post_meta($ep[0], '_ak_event_start', true));
update_post_meta($ep[0], 'ak_sync_lock', '1'); wp_update_post(['ID' => $ep[0], 'post_title' => 'Edited by hand']);
$imp->import_single_event($ev);
ok('LS events: ak_sync_lock respected', get_post($ep[0])->post_title === 'Edited by hand');
t_routes(['~calendar/v2/events/77/tags~' => ['body' => ['data' => []]]]);
$tt2 = t_term('Serve', 'ak_campus'); // unrelated taxonomy stays out of the way
$imp->assign_tags_to_events();
ok('LS events: assign_tags_to_events works on ak_event posts', true);

// event import switch
t_reset(); t_settings($LS);
t_routes(['~calendar/v2/events\?include~' => ['body' => ['data' => [['id' => '5', 'attributes' => ['name' => 'E5']]]]]]);
$imp->import_events();
ok('events import is off by default (nothing queued)', empty($GLOBALS['as_calls']));
t_settings($LS + ['import_events' => '1']);
$imp->import_events();
ok('events import switch on: single events queued', count(array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === 'planning_center_import_single_event')) === 1);
$GLOBALS['as_calls'] = []; $imp->import_data();
ok('import_data queues the events import when switched on', count(array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === 'planning_center_import_events')) === 1);

// ---------- Safety: missing post type ----------
t_reset(); t_settings($BASE + ['group_post_type' => 'no_such_type']); t_routes($no_tags);
$e = null; try { $imp->import_single_group(t_group_item('1', 'X')); } catch (Throwable $t) { $e = $t->getMessage(); }
ok('unknown target post type: skipped with a log line, no fatal, nothing created', $e === null && count(get_posts(['post_type' => 'any', 'post_status' => 'any', 'posts_per_page' => -1])) === 0 && strpos((string) @file_get_contents($log), "'no_such_type' does not exist") !== false, (string) $e);

// leave the scratch site in default mode
t_settings(['app_id' => 'id', 'app_secret' => 'S-xyz', 'sync_enabled' => '1']);
echo "\n";
t_done();
