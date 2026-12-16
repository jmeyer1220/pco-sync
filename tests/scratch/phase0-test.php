<?php
// Phase 0 (v1.0.1) scratch WordPress tests. Mock PCO responses only, no live calls.
// Run: tests/scratch/run.sh phase0
require __DIR__ . '/lib.php';
$log = sys_get_temp_dir() . '/pco-sync-test.log'; @unlink($log);
ini_set('log_errors', '1'); ini_set('error_log', $log);
$SECRET_APP = 'APP-SECRET-zq81'; $SECRET_HOOK = 'HOOK-SECRET-k55';
$imp = PlanningCenterImporter::instance();
ok('plugin version header is 1.x or 2.x', (bool) preg_match('/Version:\s*[12]\.\d+\.\d+/', file_get_contents(WP_PLUGIN_DIR . '/pco-sync/pco-sync.php')));
ok('REST route registered', isset(rest_get_server()->get_routes()['/planning-center/v1/webhook']));
$sig = fn($body, $secret) => hash_hmac('sha256', $body, $secret);

// ---------- Webhook auth ----------
t_reset();
t_routes(['~/groups/v2/groups/\d+/tags~' => ['body' => ['data' => []]]]);
$raw = t_delivery('groups.v2.events.group.updated', t_group_item('101', 'Alpha'));

t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1', 'webhook_secret' => '']);
ok('empty secret: validly-looking signature rejected (401)', t_webhook($raw, $sig($raw, ''))->get_status() === 401);
ok('empty secret: no header rejected (401)', t_webhook($raw, null)->get_status() === 401);
ok('empty secret: nothing imported', count(t_posts('groups')) === 0);

t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1', 'webhook_secret' => $SECRET_HOOK]);
ok('secret set, header missing: 401', t_webhook($raw, null)->get_status() === 401);
ok('secret set, wrong signature: 401', t_webhook($raw, $sig($raw, 'other'))->get_status() === 401);
ok('secret set, signature of a different body: 401', t_webhook($raw, $sig($raw . ' ', $SECRET_HOOK))->get_status() === 401);
ok('rejected requests created no posts', count(t_posts('groups')) === 0);

$res = t_webhook($raw, $sig($raw, $SECRET_HOOK));
ok('valid signature: 200', $res->get_status() === 200, (string) $res->get_status());
ok('valid group.updated created one groups post', count(t_posts('groups')) === 1);
t_webhook($raw, $sig($raw, $SECRET_HOOK));
ok('same webhook twice: still one post (idempotent)', count(t_posts('groups')) === 1);
$pid = t_posts('groups')[0];
ok('group meta written', get_post_meta($pid, 'group-id', true) === '101' && get_post_meta($pid, 'groups-id', true) === '101' && get_post_meta($pid, 'sign-up-form--link', true) === 'https://church.example/groups/101');

// destroyed: unsigned must not delete; signed trashes only that id
$p2 = wp_insert_post(['post_type' => 'groups', 'post_title' => 'Beta', 'post_status' => 'publish']); update_post_meta($p2, 'group-id', '202'); update_post_meta($p2, 'groups-id', '202');
$manual = wp_insert_post(['post_type' => 'groups', 'post_title' => 'Made by hand', 'post_status' => 'publish']);
$del = t_delivery('groups.v2.events.group.destroyed', ['type' => 'Group', 'id' => '101']);
ok('unsigned destroyed: 401', t_webhook($del, null)->get_status() === 401);
ok('unsigned destroyed: post still published', get_post_status($pid) === 'publish');
ok('signed destroyed: 200', t_webhook($del, $sig($del, $SECRET_HOOK))->get_status() === 200);
ok('signed destroyed: that group trashed (recoverable)', get_post_status($pid) === 'trash');
ok('signed destroyed: other imported group untouched', get_post_status($p2) === 'publish');
ok('signed destroyed: hand-made post untouched', get_post_status($manual) === 'publish');
$del2 = t_delivery('groups.v2.events.group.destroyed', ['type' => 'Group']); // no id
t_webhook($del2, $sig($del2, $SECRET_HOOK));
ok('destroyed with no id deletes nothing', get_post_status($p2) === 'publish' && get_post_status($manual) === 'publish');
t_webhook($raw, $sig($raw, $SECRET_HOOK));
ok('re-import of a trashed group restores it, no duplicate', get_post_status($pid) === 'publish' && count(t_posts('groups')) === 3);

t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '', 'webhook_secret' => $SECRET_HOOK]);
$r2 = t_webhook($raw, $sig($raw, $SECRET_HOOK));
ok('sync disabled + valid signature: 200 and ignored', $r2->get_status() === 200 && $r2->get_data() === 'Sync disabled');
$garbage = '{"data":[]}';
t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1', 'webhook_secret' => $SECRET_HOOK]);
ok('signed but malformed body: no fatal, 200', t_webhook($garbage, $sig($garbage, $SECRET_HOOK))->get_status() === 200);
ok('planning_center_verify_signature rejects empty signature', planning_center_verify_signature('x', '') === false);

// ---------- Cleanup can never mass-delete ----------
function seed_groups(array $ids): array {
  $out = [];
  foreach ($ids as $i) { $p = wp_insert_post(['post_type' => 'groups', 'post_title' => "G$i", 'post_status' => 'publish']); update_post_meta($p, 'groups-id', (string) $i); $out[$i] = $p; }
  return $out;
}
function statuses(array $posts): string { return implode(',', array_map(fn($p) => get_post_status($p), $posts)); }
$ALL5 = 'publish,publish,publish,publish,publish';
t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1']);

t_reset(); $g = seed_groups([1,2,3,4,5]); $hand = wp_insert_post(['post_type' => 'groups', 'post_title' => 'Hand', 'post_status' => 'publish']);
t_routes(['~groups/v2/groups~' => ['code' => 500, 'body' => 'err']]);
$imp->cleanup_missing_posts();
ok('HTTP 500: nothing removed', statuses($g) === $ALL5);

t_routes(['~groups/v2/groups~' => ['body' => ['data' => [], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('empty ID list: nothing removed (the old bug would delete all)', statuses($g) === $ALL5);

t_routes(['~groups/v2/groups~' => ['body' => 'not json']]);
$imp->cleanup_missing_posts();
ok('invalid JSON: nothing removed', statuses($g) === $ALL5);

t_routes(['~groups/v2/groups~' => ['body' => ['meta' => ['x' => 1]]]]);
$imp->cleanup_missing_posts();
ok('response without data key: nothing removed', statuses($g) === $ALL5);

t_routes(['~groups/v2/groups\?per_page=100$~' => ['body' => ['data' => [['id' => '1'], ['id' => '2']], 'links' => ['next' => 'https://api.planningcenteronline.com/groups/v2/groups?offset=2&per_page=100']]],
          '~offset=2~' => ['code' => 503, 'body' => 'busy']]);
$imp->cleanup_missing_posts();
ok('page 2 fails: partial list not used, nothing removed', statuses($g) === $ALL5);

t_routes(['~groups/v2/groups\?per_page=100$~' => ['body' => ['data' => [['id' => '1'], ['id' => '2']], 'links' => ['next' => 'https://api.planningcenteronline.com/groups/v2/groups?offset=2&per_page=100']]],
          '~offset=2~' => ['body' => ['data' => [['id' => '3'], ['id' => '4']], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('two pages followed; only the group missing from PCO is trashed', statuses([$g[1],$g[2],$g[3],$g[4]]) === 'publish,publish,publish,publish' && get_post_status($g[5]) === 'trash');
ok('hand-made post (no PCO id) never touched', get_post_status($hand) === 'publish');
ok('auth header sent, built from settings', (bool) array_filter($GLOBALS['http_log'], fn($h) => $h['auth'] === 'Basic ' . base64_encode('id:' . $SECRET_APP)));

t_reset(); $g = seed_groups([1,2,3,4,5]);
t_routes(['~groups/v2/groups~' => ['body' => ['data' => [['id' => '1']], 'links' => []]]]);
$imp->cleanup_missing_posts();
ok('4 of 5 look missing: safety limit stops it, nothing trashed', statuses($g) === $ALL5);

// ---------- No secrets in logs or Action Scheduler args ----------
t_reset(); @unlink($log);
t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1', 'webhook_secret' => $SECRET_HOOK]);
t_routes(['~groups/v2/groups\?~' => ['body' => ['data' => [t_group_item('7', 'Seven')], 'included' => [['type' => 'Enrollment', 'id' => 'e7', 'attributes' => ['status' => 'open']]]]],
          '~/tags~' => ['body' => ['data' => []]]]);
$imp->import_data();
$imp->import_groups();
$imp->cleanup_missing_posts();
$raw = t_delivery('groups.v2.events.group.updated', t_group_item('8', 'Eight'));
t_webhook($raw, $sig($raw, $SECRET_HOOK));
t_webhook($raw, 'bad');
$blob = json_encode($GLOBALS['as_calls']);
$noargs = fn($hook) => count(array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === $hook && $c[1] === []));
ok('import_data queued the groups import and the cleanup with NO arguments', $noargs('planning_center_import_groups') >= 1 && $noargs('planning_center_cleanup_missing_posts') >= 1);
ok('no Action Scheduler argument contains a secret', strpos($blob, $SECRET_APP) === false && strpos($blob, $SECRET_HOOK) === false && strpos($blob, 'app_secret') === false);
$logtxt = (string) @file_get_contents($log);
ok('log is not empty (logging still works)', strlen($logtxt) > 100);
ok('log contains neither secret nor option names', strpos($logtxt, $SECRET_APP) === false && strpos($logtxt, $SECRET_HOOK) === false && strpos($logtxt, 'app_secret') === false && strpos($logtxt, 'webhook_secret') === false);
ok('log has no webhook payload dump', strpos($logtxt, 'EventDelivery') === false && strpos($logtxt, 'Eight') === false);

// ---------- Admin actions (2.0 screens): capability + per-action nonce ----------
// The five 1.x buttons are retired; every change now goes through Admin\App::handle (admin-post.php).
add_filter('wp_die_handler', fn() => function($m, $t = '', $a = []) { throw new Exception('wp_die'); });
$admin = ($u = get_user_by('login', 'pcoadmin')) ? $u->ID : wp_insert_user(['user_login' => 'pcoadmin', 'user_pass' => 'x-scratch-pw', 'role' => 'administrator']);
$sub = ($u = get_user_by('login', 'pcosub')) ? $u->ID : wp_insert_user(['user_login' => 'pcosub', 'user_pass' => 'x-scratch-pw', 'role' => 'subscriber']);
$app = $imp->plugin()->admin;
$try = function(array $post, string $action = 'pco_sync_action') use ($app) { $_POST = $post; $_REQUEST = $post; try { return $app->handle($action, $post); } catch (Exception $e) { return $e->getMessage(); } };
t_reset();
t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1']);
$sync = ['op' => 'sync_now'];
wp_set_current_user($sub);
ok('subscriber POST: blocked', $try($sync) === 'wp_die' && empty($GLOBALS['as_calls']));
wp_set_current_user(0);
ok('logged-out POST: blocked', $try($sync) === 'wp_die' && empty($GLOBALS['as_calls']));
wp_set_current_user($admin);
ok('admin without nonce: blocked', $try($sync) === 'wp_die' && empty($GLOBALS['as_calls']));
ok('admin with bad nonce: blocked', $try($sync + ['_wpnonce' => 'bogus']) === 'wp_die' && empty($GLOBALS['as_calls']));
ok('admin with another action\'s nonce: blocked', $try($sync + ['_wpnonce' => wp_create_nonce('pco_sync_action_preview')]) === 'wp_die' && empty($GLOBALS['as_calls']));
$r = $try($sync + ['_wpnonce' => wp_create_nonce('pco_sync_action_sync_now')]);
ok('admin with valid nonce: runs (1.x compatible engine queues the 1.x import)', is_string($r) && strpos($r, 'page=artspeak-pco-sync') !== false && count($GLOBALS['as_calls']) === 2, json_encode($r));
$GLOBALS['as_calls'] = [];
$_POST = ['planning_center_manual_import' => '1', '_wpnonce' => wp_create_nonce('planning_center_admin_action')]; $_REQUEST = $_POST;
$imp->manual_import();
ok('retired 1.x button POST: does nothing, even with the old nonce', empty($GLOBALS['as_calls']));
$_POST = []; $_REQUEST = []; wp_set_current_user(0);

// ---------- Enrollment parsing ("included" is not parallel to "data") ----------
t_reset();
t_settings(['app_id' => 'id', 'app_secret' => $SECRET_APP, 'sync_enabled' => '1']);
$data = [t_group_item('1', 'One-open'), t_group_item('2', 'Two-closed'), t_group_item('3', 'Three-open'), t_group_item('4', 'Four-full')];
$included = [ // tags first, enrollments in a different order: index matching would get this wrong
  ['type' => 'Tag', 'id' => 't1', 'attributes' => ['name' => 'Men']],
  ['type' => 'Enrollment', 'id' => 'e4', 'attributes' => ['status' => 'full']],
  ['type' => 'Enrollment', 'id' => 'e3', 'attributes' => ['status' => 'open']],
  ['type' => 'Tag', 'id' => 't2', 'attributes' => ['name' => 'Women']],
  ['type' => 'Enrollment', 'id' => 'e2', 'attributes' => ['status' => 'closed']],
  ['type' => 'Enrollment', 'id' => 'e1', 'attributes' => ['status' => 'open']],
];
t_routes(['~groups/v2/groups\?include~' => ['body' => ['data' => $data, 'included' => $included]]]);
$imp->import_groups();
$queued = array_map(fn($c) => $c[1][0]['id'], array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === 'planning_center_import_single_group'));
sort($queued);
ok('only open groups queued (1 and 3), matched by relationship id', $queued === ['1', '3'], json_encode($queued));
ok('request carries offset and per_page', (bool) array_filter($GLOBALS['http_log'], fn($h) => strpos($h['url'], 'offset=0&per_page=100') !== false));
t_routes(['~groups/v2/groups\?include~' => ['body' => ['data' => [t_group_item('9')]]]]); $GLOBALS['as_calls'] = [];
$imp->import_groups();
ok('group with no enrollment in included is skipped', empty($GLOBALS['as_calls']));
t_routes(['~groups/v2/groups\?include~' => ['code' => 500, 'body' => 'x']]); $GLOBALS['as_calls'] = [];
$imp->import_groups();
ok('HTTP error: nothing queued, no loop', empty($GLOBALS['as_calls']));

// ---------- Group import: idempotent, tags kept on API failure ----------
t_reset();
$item = t_group_item('55', 'Fifty-five');
t_routes(['~/groups/v2/groups/55/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 'tg1', 'attributes' => ['name' => 'Young Adults']]]]]]);
$tax = 'group_audience'; register_taxonomy($tax, 'groups', ['label' => 'Audience']);
$term = t_term('Young Adults', $tax); update_term_meta($term, 'pco_id', 'tg1');
$imp->import_single_group($item); $imp->import_single_group($item);
ok('import_single_group twice: one post', count(t_posts('groups')) === 1);
$gp = t_posts('groups')[0];
ok('tag assigned through pco_id term meta', has_term('Young Adults', $tax, $gp));
t_routes(['~/groups/v2/groups/55/tags~' => ['code' => 500, 'body' => 'x']]);
$imp->import_single_group($item);
ok('tags API failure keeps existing tags', has_term('Young Adults', $tax, $gp));

// ---------- Events: tags + assign_tags_to_events (was a fatal arg-count error) ----------
t_reset();
$tax = 'event_ministry'; register_taxonomy($tax, 'events', ['label' => 'Ministry']);
$term = t_term('Kids', $tax); update_term_meta($term, 'pco_id', 'et1');
$e1 = wp_insert_post(['post_type' => 'events', 'post_title' => 'VBS', 'post_status' => 'publish']); update_post_meta($e1, 'event-id', '900'); update_post_meta($e1, 'instance-id', 'i1');
$e2 = wp_insert_post(['post_type' => 'events', 'post_title' => 'VBS', 'post_status' => 'publish']); update_post_meta($e2, 'event-id', '900'); update_post_meta($e2, 'instance-id', 'i2');
t_routes(['~calendar/v2/events/900/tags~' => ['body' => ['data' => [['type' => 'Tag', 'id' => 'et1', 'attributes' => ['name' => 'Kids']], ['type' => 'Tag', 'id' => 'unknown', 'attributes' => ['name' => 'Nope']]]]]]);
$fatal = null; try { $imp->assign_tags_to_events(); } catch (Throwable $e) { $fatal = $e->getMessage(); }
ok('assign_tags_to_events runs without error', $fatal === null, (string) $fatal);
ok('both instance posts tagged', has_term('Kids', $tax, $e1) && has_term('Kids', $tax, $e2));
ok('one tag lookup per event id, unknown tag skipped quietly', count(array_filter($GLOBALS['http_log'], fn($h) => strpos($h['url'], 'events/900/tags') !== false)) === 1);
t_routes(['~calendar/v2/events/901/tags~' => ['body' => ['data' => []]]]);
$e3 = wp_insert_post(['post_type' => 'events', 'post_title' => 'No tags', 'post_status' => 'publish']); update_post_meta($e3, 'event-id', '901');
$fatal = null; try { $imp->assign_tags_to_events(); } catch (Throwable $e) { $fatal = $e->getMessage(); }
ok('event with no tags: no error', $fatal === null, (string) $fatal);

// ---------- Event instances: one post per instance id, re-import does not duplicate ----------
t_reset();
t_routes([
  '~calendar/v2/events/77/tags~' => ['body' => ['data' => []]],
  '~calendar/v2/events/77/event_instances~' => ['body' => ['data' => [
    ['id' => 'a1', 'attributes' => ['starts_at' => '2026-12-20T15:00:00Z', 'ends_at' => '2026-12-20T16:00:00Z', 'recurrence_description' => 'Weekly']],
    ['id' => 'a2', 'attributes' => ['starts_at' => '2026-12-27T15:00:00Z', 'ends_at' => '2026-12-27T16:00:00Z', 'recurrence_description' => 'Weekly']],
  ]]],
]);
$ev = ['id' => '77', 'attributes' => ['name' => 'Serve day', 'approval_status' => 'A', 'image_url' => 'https://img/x.png']];
$imp->import_single_event($ev); $imp->import_single_event($ev);
ok('2 instances imported once each', count(t_posts('events')) === 2);
$ep = t_posts('events')[0];
ok('legacy event meta written', get_post_meta($ep, 'instance-id', true) === 'a1' && get_post_meta($ep, 'event-id', true) === '77' && strtotime((string) get_post_meta($ep, 'start-time', true) . ' UTC') === strtotime('2026-12-20T15:00:00Z') /* the SQLite scratch DB rewrites ISO datetimes to 'Y-m-d H:i:s'; MySQL stores the string as is */);

echo "\n";
t_done();
