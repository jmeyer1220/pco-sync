<?php
// 2.0 engine (Sync\Runner) on mocked Planning Center data: one list call per kind, tag cache, church-language
// rules and filters, content hash, rolling window, delta cursor, guarded cleanup, dry run, lock, webhook queueing.
// Run: tests/scratch/run.sh v2   (mock responses only; no live calls)
require __DIR__ . '/lib.php';
use ArtSpeak\PcoSync\Sync\Runner;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Sync\State;

$log = sys_get_temp_dir() . '/pco-sync-test-v2.log'; @unlink($log);
ini_set('log_errors', '1'); ini_set('error_log', $log);
update_option('timezone_string', 'America/Chicago');
$imp = PlanningCenterImporter::instance();
$pl = $imp->plugin();
$sig = fn($body, $secret) => hash_hmac('sha256', $body, $secret);
$BASE = ['app_id' => 'id', 'app_secret' => 'S-v2', 'sync_enabled' => '1', 'webhook_secret' => 'HS-v2', 'engine' => 'v2', 'import_events' => 1];

function v2_reset(array $settings): void {
  t_reset();
  t_settings($settings);
  delete_transient(TagMap::cache_key('groups')); delete_transient(TagMap::cache_key('calendar'));
  delete_option(State::STATE); delete_option(State::RUNS); delete_option(State::LOCK);
  foreach (['group_campus', 'group_life-stage', 'group_season', 'ak_audience', 'ak_campus', 'event_ministry'] as $tax) {
    if (taxonomy_exists($tax)) foreach (get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'fields' => 'ids']) as $tid) wp_delete_term($tid, $tax);
  }
}
function grp(string $id, string $name, string $enr, array $tags, string $vis = 'public', string $type = 'gt1'): array {
  return ['type' => 'Group', 'id' => $id, 'attributes' => ['name' => $name, 'description' => "About $name", 'contact_email' => 'g@example.org', 'schedule' => 'Tuesdays 7pm', 'memberships_count' => 3, 'header_image' => ['medium' => "https://img.example/$id.jpg"], 'public_church_center_web_url' => "https://church.example/groups/$id", 'visibility' => $vis, 'tag_ids' => $tags],
    'relationships' => ['enrollment' => ['data' => ['type' => 'Enrollment', 'id' => "e$id"]], 'group_type' => ['data' => ['type' => 'GroupType', 'id' => $type]]]];
}
$GLOBALS['groups'] = [grp('1', 'North Men', 'open', ['t1']), grp('2', 'Closed Group', 'closed', ['t1']), grp('3', 'Young Adults Tue', 'open', ['t2'], 'link_only')];
$GLOBALS['enroll'] = ['1' => 'open', '2' => 'closed', '3' => 'open'];
$GLOBALS['instances'] = [
  ['type' => 'EventInstance', 'id' => 'i1', 'attributes' => ['starts_at' => '2027-01-10T15:00:00Z', 'ends_at' => '2027-01-10T16:00:00Z', 'all_day_event' => false, 'location' => 'Main', 'church_center_url' => 'https://church.example/calendar/i1', 'recurrence_description' => 'Weekly'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => [['type' => 'Tag', 'id' => 'c1']]]]],
  ['type' => 'EventInstance', 'id' => 'i2', 'attributes' => ['starts_at' => '2027-01-17T15:00:00Z', 'ends_at' => '2027-01-17T16:00:00Z', 'church_center_url' => 'https://church.example/calendar/i2'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => []]]],
  ['type' => 'EventInstance', 'id' => 'i3', 'attributes' => ['starts_at' => '2027-01-11T15:00:00Z', 'ends_at' => '2027-01-11T16:00:00Z'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev2']], 'tags' => ['data' => []]]],
];
$GLOBALS['events'] = [
  ['type' => 'Event', 'id' => 'ev1', 'attributes' => ['name' => 'Sunday Gathering', 'description' => 'Worship', 'visible_in_church_center' => true, 'registration_url' => 'https://church.example/reg/1', 'approval_status' => 'A', 'image_url' => '']],
  ['type' => 'Event', 'id' => 'ev2', 'attributes' => ['name' => 'Staff Only', 'visible_in_church_center' => false]],
];
$GLOBALS['fail_fields'] = false;
$routes = [
  '~groups/v2/groups\?.*fields%5BGroup%5D|groups/v2/groups\?.*fields\[Group\]~' => function ($url) {
    if ($GLOBALS['fail_fields']) return ['code' => 400, 'body' => ['errors' => [['detail' => 'bad fields']]]];
    return $GLOBALS['groups_page']();
  },
  '~groups/v2/groups/(\d+)/tags~' => function ($url) { preg_match('~groups/(\d+)/tags~', $url, $m); $g = array_values(array_filter($GLOBALS['groups'], fn($x) => $x['id'] === $m[1]))[0] ?? null; return ['body' => ['data' => array_map(fn($t) => ['type' => 'Tag', 'id' => $t], $g['attributes']['tag_ids'] ?? []), 'links' => []]]; },
  '~groups/v2/groups\?~' => function ($url) { $p = $GLOBALS['groups_page'](); foreach ($p['body']['data'] as &$d) unset($d['attributes']['tag_ids']); return $p; },
  '~groups/v2/tag_groups/tg1/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 't1', 'attributes' => ['name' => 'North']]], 'links' => []]],
  '~groups/v2/tag_groups/tg2/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 't2', 'attributes' => ['name' => 'Young Adults']]], 'links' => []]],
  '~groups/v2/tag_groups\?~' => ['body' => ['data' => [['type' => 'TagGroup', 'id' => 'tg1', 'attributes' => ['name' => 'Campus']], ['type' => 'TagGroup', 'id' => 'tg2', 'attributes' => ['name' => 'Life Stage']]], 'links' => []]],
  '~calendar/v2/tag_groups/cg1/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 'c1', 'attributes' => ['name' => 'Kids']]], 'links' => []]],
  '~calendar/v2/tag_groups\?~' => ['body' => ['data' => [['type' => 'TagGroup', 'id' => 'cg1', 'attributes' => ['name' => 'Ministry']]], 'links' => []]],
  '~calendar/v2/event_instances\?~' => function ($url) { return ['body' => ['data' => $GLOBALS['instances'], 'included' => $GLOBALS['events'], 'links' => []]]; },
];
$GLOBALS['groups_page'] = function () {
  $inc = [['type' => 'GroupType', 'id' => 'gt1', 'attributes' => ['name' => 'Small Groups']]];
  foreach ($GLOBALS['enroll'] as $gid => $st) $inc[] = ['type' => 'Enrollment', 'id' => "e$gid", 'attributes' => ['status' => $st]];
  return ['body' => ['data' => $GLOBALS['groups'], 'included' => $inc, 'links' => []]];
};
$urls = function () { return array_column($GLOBALS['http_log'], 'url'); };

// ---------- Legacy target, no rules saved: 1.x rule (open enrollment), 1.x-style group_* taxonomies ----------
v2_reset($BASE); t_routes($routes);
$imp->register_custom_post_types();
$r = $pl->runner->run('all', 'full', false, 'test');
ok('v2: run ok', $r['status'] === 'ok', implode('; ', $r['errors']));
ok('v2: open-enrollment groups created, closed skipped (Legacy rule)', $r['counts']['created'] >= 2 && count(t_posts('groups')) === 2 && $r['counts']['skipped'] >= 1);
$u = $urls();
ok('v2: no per-group tag calls (tag_ids via fields)', !preg_grep('~groups/v2/groups/\d+/tags~', $u));
ok('v2: one group list call', count(preg_grep('~groups/v2/groups\?~', $u)) === 1);
ok('v2: API calls for groups+events = list + tag map (4) + instances (1)', $r['api_calls'] === 5, (string) $r['api_calls']);
$g1 = $pl->upserter->find_post_id('groups', '1');
ok('v2 Legacy: 1.x meta keys written', get_post_meta($g1, 'groups-id', true) === '1' && get_post_meta($g1, 'group-id', true) === '1' && get_post_meta($g1, 'schedule', true) === 'Tuesdays 7pm');
ok('v2 Legacy: tag lands in group_campus with the PCO name', has_term('North', 'group_campus', $g1));
ok('v2 events: visible instances only (Staff Only skipped)', count(t_posts('events')) === 2 && !$pl->upserter->find_post_id('events', 'i3'));
$e1 = $pl->upserter->find_post_id('events', 'i1');
ok('v2 events Legacy: 1.x meta (event-id, start-time, sign-up link from registration_url)', get_post_meta($e1, 'event-id', true) === 'ev1' && get_post_meta($e1, 'start-time', true) !== '' && get_post_meta($e1, 'sign-up-form--link', true) === 'https://church.example/reg/1');
$win = preg_grep('~event_instances\?~', $u); $win = reset($win);
preg_match('~where\[starts_at\]\[lte\]=([^&]+)~', $win, $m); $end = strtotime(rawurldecode($m[1] ?? ''));
ok('v2 events: rolling window default 6 months', $end > strtotime('+5 months +25 days') && $end < strtotime('+6 months +2 days'));
ok('v2 events: filter=future, include=event,tags', strpos($win, 'filter=future') !== false && strpos($win, 'include=event,tags') !== false);
ok('v2: run logged with api_calls', ($pl->state->runs()[0]['api_calls'] ?? null) === 5);

// second run: nothing changed => nothing written, tag map from cache
$before = get_post_field('post_modified_gmt', $g1);
$GLOBALS['http_log'] = [];
$r = $pl->runner->run('all', 'full', false, 'test');
ok('v2: unchanged run writes nothing', $r['counts']['created'] === 0 && $r['counts']['updated'] === 0 && $r['counts']['unchanged'] === 4);
ok('v2: tag map cached (no tag_groups call on 2nd run)', !preg_grep('~tag_groups~', $urls()) && $r['api_calls'] === 2);

// rename in PCO => one update
$GLOBALS['groups'][0]['attributes']['name'] = 'North Men (Tue)';
$r = $pl->runner->run('groups', 'full', false, 'test');
ok('v2: one changed group => one update', $r['counts']['updated'] === 1 && get_the_title($g1) === 'North Men (Tue)');

// ---------- rules ----------
t_settings($BASE + ['group_rules' => []]);
$r = $pl->runner->run('groups', 'full', true, 'test');
ok('rules: empty rule set includes the closed group (dry run shows create)', $r['counts']['created'] === 1 && ($r['changes'][0]['source_id'] ?? '') === '2');
t_settings($BASE + ['group_rules' => ['visibility_public' => true]]);
$r = $pl->runner->run('groups', 'full', true, 'test');
ok('rules: visibility_public skips link_only group', $r['counts']['skipped'] === 1 && $r['counts']['created'] === 1);
t_settings($BASE + ['group_rules' => ['tags_any' => ['t2']]]);
$r = $pl->runner->run('groups', 'full', true, 'test');
ok('rules: tags_any keeps only tagged groups', $r['counts']['skipped'] === 2);
t_settings($BASE + ['group_rules' => ['group_types_exclude' => ['gt1']]]);
$r = $pl->runner->run('groups', 'full', true, 'test');
ok('rules: group type exclude', $r['counts']['skipped'] === 3);

// ---------- church-language filters with label overrides ----------
v2_reset($BASE + ['group_rules' => [], 'group_filters' => [['source' => 'tag_group:tg2', 'pco_name' => 'Life Stage', 'taxonomy' => 'group_season', 'label' => 'Season of life', 'term_labels' => ['Young Adults' => '20s & 30s']], ['source' => 'group_type', 'taxonomy' => 'group_campus']]]);
t_routes($routes);
$pl->register_filter_taxonomies();
ok('filters: configured taxonomy registered with the label override', taxonomy_exists('group_season') && get_taxonomy('group_season')->label === 'Season of life');
$r = $pl->runner->run('groups', 'full', false, 'test');
$g3 = $pl->upserter->find_post_id('groups', '3');
$terms = wp_get_object_terms($g3, 'group_season');
ok('filters: term uses the label override, keeps PCO name and key in term meta', count($terms) === 1 && html_entity_decode($terms[0]->name) === '20s & 30s' && get_term_meta($terms[0]->term_id, 'pco_name', true) === 'Young Adults' && get_term_meta($terms[0]->term_id, 'pco_key', true) === 'groups:tag:t2');
ok('filters: group type becomes a term with its PCO name', has_term('Small Groups', 'group_campus', $g3));
$tid = $terms[0]->term_id;
t_settings($BASE + ['group_rules' => [], 'group_filters' => [['source' => 'tag_group:tg2', 'taxonomy' => 'group_season', 'term_labels' => []]]]);
delete_post_meta($g3, Runner::HASH_KEY);
$pl->runner->run('groups', 'full', false, 'test');
$terms = wp_get_object_terms($g3, 'group_season');
ok('filters: removing the override renames the same term back to the PCO name', count($terms) === 1 && $terms[0]->term_id === $tid && $terms[0]->name === 'Young Adults');
ok('filters: Legacy auto taxonomies not used when filters are saved', !has_term('North', 'group_campus', $pl->upserter->find_post_id('groups', '1')));

// ---------- fields fallback ----------
v2_reset($BASE); t_routes($routes); $GLOBALS['fail_fields'] = true;
$r = $pl->runner->run('groups', 'full', false, 'test');
ok('fallback: fields[Group] failure retried without it, tags per group', count(t_posts('groups')) === 2 && preg_grep('~groups/v2/groups/1/tags~', $urls()) && has_term('North', 'group_campus', $pl->upserter->find_post_id('groups', '1')));
ok('fallback: noted in the report', (bool) preg_grep('~fields\[Group\] failed~', $r['errors']));
$GLOBALS['fail_fields'] = false;

// ---------- window clamp ----------
foreach ([[2, 3], [12, 6], [4, 4]] as [$set, $want]) {
  t_settings($BASE + ['event_window_months' => $set]);
  $end = strtotime($pl->runner->window_end());
  ok("window: {$set} months => {$want}", abs($end - strtotime("+{$want} months")) < 120);
}
add_filter('pco_sync/event_window_months_max', fn() => 12);
t_settings($BASE + ['event_window_months' => 12]);
ok('window: filter can raise the cap', abs(strtotime($pl->runner->window_end()) - strtotime('+12 months')) < 120);
remove_all_filters('pco_sync/event_window_months_max');

// ---------- delta, event cleanup, guard ----------
v2_reset($BASE); t_routes($routes); $imp->register_custom_post_types();
$pl->runner->run('events', 'full', false, 'test');
$GLOBALS['http_log'] = [];
$pl->runner->run('events', 'delta', false, 'test');
$d = preg_grep('~event_instances\?~', $urls()); $d = reset($d);
ok('delta: asks only for instances updated since the cursor', strpos((string) $d, 'where[updated_at][gte]=') !== false);
$saved = $GLOBALS['instances'];
array_splice($GLOBALS['instances'], 1, 1); // i2 removed in PCO
$r = $pl->runner->run('events', 'delta', false, 'test');
ok('delta: never cleans up', get_post_status($pl->upserter->find_post_id('events', 'i2')) === 'publish');
$GLOBALS['instances'][] = ['type' => 'EventInstance', 'id' => 'i4', 'attributes' => ['starts_at' => '2027-02-01T15:00:00Z', 'ends_at' => '2027-02-01T16:00:00Z'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => []]]];
$GLOBALS['instances'][] = ['type' => 'EventInstance', 'id' => 'i5', 'attributes' => ['starts_at' => '2027-02-08T15:00:00Z', 'ends_at' => '2027-02-08T16:00:00Z'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => []]]];
$GLOBALS['instances'][] = ['type' => 'EventInstance', 'id' => 'i6', 'attributes' => ['starts_at' => '2027-02-15T15:00:00Z', 'ends_at' => '2027-02-15T16:00:00Z'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => []]]];
$r = $pl->runner->run('events', 'full', false, 'test');
ok('cleanup: full run trashes the removed instance', get_post_status($pl->upserter->find_post_id('events', 'i2')) === 'trash' && $r['counts']['trashed'] === 1);
$GLOBALS['instances'] = array_slice($GLOBALS['instances'], 0, 1);
$r = $pl->runner->run('events', 'full', false, 'test');
ok('cleanup: guard stops removing most posts at once', $r['counts']['trashed'] === 0 && (bool) preg_grep('~safety limit~', $r['errors']));
$GLOBALS['instances'] = $saved;

// ---------- dry run, lock ----------
v2_reset($BASE); t_routes($routes);
$r = $pl->runner->run('all', 'full', true, 'test');
ok('dry run: writes nothing and logs no run', count(t_posts('groups')) === 0 && count(t_posts('events')) === 0 && $pl->state->runs() === []);
ok('dry run: reports creates with field diffs', $r['counts']['created'] === 4 && isset($r['changes'][0]['diff']['post_title']));
add_option(State::LOCK, (string) time(), '', 'no');
$r = $pl->runner->run('all', 'full', false, 'test');
ok('lock: a second run while one holds the lock does nothing', $r['status'] === 'locked' && count(t_posts('groups')) === 0);
update_option(State::LOCK, (string) (time() - 3600));
$r = $pl->runner->run('groups', 'full', false, 'test');
ok('lock: a stale lock is taken over', $r['status'] === 'ok' && count(t_posts('groups')) === 2);

// ---------- webhook as primary trigger (v2) ----------
v2_reset($BASE); t_routes($routes);
$raw = t_delivery('groups.v2.events.group.updated', grp('1', 'North Men', 'open', ['t1']));
$res = t_webhook($raw, $sig($raw, 'HS-v2'));
ok('webhook v2: 200 and no inline import', $res->get_status() === 200 && count(t_posts('groups')) === 0 && $GLOBALS['http_log'] === []);
ok('webhook v2: queues one quick sync', count(array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === 'pco_sync_run' && $c[1] === ['groups', 'full', 'webhook'])) === 1);
ok('webhook v2: unsigned still rejected', t_webhook($raw, null)->get_status() === 401);
do_action('pco_sync_run', 'groups', 'full', 'webhook');
ok('webhook v2: the queued run imports', count(t_posts('groups')) === 2 && ($pl->state->runs()[0]['trigger'] ?? '') === 'webhook');
$del = t_delivery('groups.v2.events.group.destroyed', ['type' => 'Group', 'id' => '1']);
t_webhook($del, $sig($del, 'HS-v2'));
ok('webhook v2: destroyed trashes at once (no API call needed)', get_post_status($pl->upserter->find_post_id('groups', '1')) === 'trash');

// ---------- AK Church Content target on v2 ----------
$AK = $BASE + ['group_post_type' => 'ak_group', 'event_post_type' => 'ak_event', 'use_source_meta' => 1, 'group_rules' => [],
  'group_filters' => [['source' => 'tag_group:tg1', 'taxonomy' => 'ak_campus']], 'event_filters' => [['source' => 'tag_group:cg1', 'taxonomy' => 'ak_audience']]];
v2_reset($AK); t_routes($routes);
if (!taxonomy_exists('ak_audience')) register_taxonomy('ak_audience', ['ak_group', 'ak_event'], ['label' => 'Audience']);
$manual = wp_insert_post(['post_type' => 'ak_group', 'post_title' => 'Manual group', 'post_status' => 'publish']);
update_post_meta($manual, 'ak_source_system', 'manual');
$r = $pl->runner->run('all', 'full', false, 'test');
$a1 = $pl->upserter->find_post_id('groups', '1');
ok('AK v2: groups in ak_group with pco provenance and status ok', get_post_type($a1) === 'ak_group' && get_post_meta($a1, 'ak_source_system', true) === 'pco' && get_post_meta($a1, 'ak_sync_status', true) === 'ok');
ok('AK v2: Group Details defaults', get_post_meta($a1, 'ak_group_meeting_cadence', true) === 'Tuesdays 7pm' && get_post_meta($a1, 'ak_group_signup_url', true) === 'https://church.example/groups/1');
ok('AK v2: PCO tag group mapped onto existing ak_campus with the PCO name', has_term('North', 'ak_campus', $a1));
ok('AK v2: manual group untouched and not trashed', get_post_status($manual) === 'publish' && get_the_title($manual) === 'Manual group');
$ae = $pl->upserter->find_post_id('events', 'i1');
ok('AK v2: event instance fields, content from the event description, registration URL', get_post_meta($ae, 'ak_event_start', true) === '2027-01-10 09:00:00' && get_post_field('post_content', $ae) === 'Worship' && get_post_meta($ae, 'ak_event_registration_url', true) === 'https://church.example/reg/1');
ok('AK v2: event tag mapped to ak_audience', has_term('Kids', 'ak_audience', $ae));

$text = (string) @file_get_contents($log);
ok('no secret in the log', strpos($text, 'S-v2') === false && strpos($text, 'HS-v2') === false);
delete_option('planning_center_settings');
t_done();
