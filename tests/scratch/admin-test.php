<?php
// Phase 4: admin screens (Admin\App, Forms, Screens) on the vendored kit. Capability + nonce, secrets never
// echoed, church-language filters saved by PCO id, preview gate, every screen renders. Mock PCO only.
// Run: tests/scratch/run.sh admin
require __DIR__ . '/lib.php';
use ArtSpeak\PcoSync\Admin\App;
use ArtSpeak\PcoSync\Admin\Kit;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

update_option('timezone_string', 'America/Chicago');
$pl = PlanningCenterImporter::instance()->plugin();
$app = $pl->admin;
ok('kit loads from vendor/ (standalone)', Kit::load(PCO_SYNC_FILE) && class_exists('\ArtSpeak\Framework\UI\Dialog'));
add_filter('wp_die_handler', fn() => function ($m, $t = '', $a = []) { throw new Exception('wp_die'); });
$admin = ($u = get_user_by('login', 'pcoadmin')) ? $u->ID : wp_insert_user(['user_login' => 'pcoadmin', 'user_pass' => 'x-scratch-pw', 'role' => 'administrator']);
$sub = ($u = get_user_by('login', 'pcosub')) ? $u->ID : wp_insert_user(['user_login' => 'pcosub', 'user_pass' => 'x-scratch-pw', 'role' => 'subscriber']);
$SECRET = 'S-admin-9f3k'; $HOOK = 'HS-admin-2b7q';

function adm_reset(array $settings): void {
  t_reset(); t_settings($settings);
  $GLOBALS['as_store'] = [];
  foreach (['groups', 'calendar'] as $a) delete_transient(TagMap::cache_key($a));
  delete_transient('pco_sync_grouptypes'); delete_option(State::STATE); delete_option(State::RUNS); delete_option(State::LOCK); delete_option(Schedule::SIG);
  delete_transient('pco_sync_preview_' . get_current_user_id()); delete_transient('pco_sync_notice_' . get_current_user_id());
}
$post = function (string $action, string $what, array $fields) use ($app) {
  $key = $action === 'pco_sync_save' ? 'screen' : 'op';
  $data = [$key => $what, '_wpnonce' => wp_create_nonce(App::nonce_action($action, $what))] + $fields;
  $_POST = $data; $_REQUEST = $data;
  try { return $app->handle($action, $data); } catch (Exception $e) { return $e->getMessage(); }
};
$render = function (string $screen) use ($app) {
  $_GET['page'] = App::PAGES[$screen][0];
  $errs = [];
  set_error_handler(function ($no, $str, $file, $line) use (&$errs) { $errs[] = "$str ($file:$line)"; return true; });
  ob_start();
  try { $app->render(); } catch (Exception $e) { echo 'EXC:' . $e->getMessage(); }
  $html = ob_get_clean();
  restore_error_handler();
  return [$html, $errs];
};
$notices = fn() => $app->take_notices();
wp_set_current_user($admin);

// ---------- Connection: secrets ----------
adm_reset(['app_id' => 'id-1', 'app_secret' => $SECRET, 'webhook_secret' => $HOOK, 'sync_enabled' => 1]);
$r = $post('pco_sync_save', 'connection', ['app_id' => ' id-2 ', 'app_secret' => '', 'webhook_secret' => '']);
$o = get_option(Settings::OPTION);
ok('connection: blank secret fields keep the saved secrets', $o['app_secret'] === $SECRET && $o['webhook_secret'] === $HOOK && $o['app_id'] === 'id-2', json_encode($r));
ok('connection: save returns to the Connection screen', strpos($r, 'page=artspeak-pco-sync-connection') !== false);
ok('connection: other settings untouched by this screen', (int) $o['sync_enabled'] === 1);
$post('pco_sync_save', 'connection', ['app_secret' => ' S-new ', 'webhook_secret' => '', 'webhook_secret_clear' => '1']);
$o = get_option(Settings::OPTION);
ok('connection: typed secret replaces (trimmed); "remove" clears', $o['app_secret'] === 'S-new' && $o['webhook_secret'] === '');
t_settings(['app_id' => 'id-1', 'app_secret' => $SECRET, 'webhook_secret' => $HOOK, 'sync_enabled' => 1]);
[$html, $errs] = $render('connection');
ok('connection screen: renders without PHP notices', !$errs && strpos($html, 'asp-app') !== false, implode(' | ', $errs));
ok('connection screen: saved secrets never printed', strpos($html, $SECRET) === false && strpos($html, $HOOK) === false);
ok('connection screen: masked fields with "leave blank to keep"', substr_count($html, 'class="asp-secret"') === 2 && strpos($html, 'Saved. Leave blank to keep.') !== false && strpos($html, 'value="" autocomplete="new-password"') !== false);
ok('connection screen: webhook URL shown, Test connection form has its own nonce', strpos($html, 'planning-center/v1/webhook') !== false && strpos($html, 'value="test_connection"') !== false);

// ---------- capability and nonce ----------
wp_set_current_user($sub);
ok('subscriber: save blocked', $post('pco_sync_save', 'connection', ['app_secret' => 'evil']) === 'wp_die' && get_option(Settings::OPTION)['app_secret'] === $SECRET);
[$html] = $render('overview');
ok('subscriber: screens do not render', strpos($html, 'EXC:wp_die') === 0);
wp_set_current_user($admin);
$_POST = ['screen' => 'connection', 'app_secret' => 'evil', '_wpnonce' => wp_create_nonce('pco_sync_save_schedule')]; $_REQUEST = $_POST;
$r = 'ran'; try { $app->handle('pco_sync_save', $_POST); } catch (Exception $e) { $r = $e->getMessage(); }
ok('admin with another screen\'s nonce: blocked', $r === 'wp_die' && get_option(Settings::OPTION)['app_secret'] === $SECRET);
ok('unknown screen / op: rejected', $post('pco_sync_save', 'nope', []) === 'wp_die' && $post('pco_sync_action', 'delete_everything', []) === 'wp_die');

// ---------- Test connection ----------
t_routes(['~groups/v2/groups\?per_page=1~' => ['body' => ['data' => []]]]);
$post('pco_sync_action', 'test_connection', ['back' => 'connection']);
$n = $notices();
ok('test connection: 200 => connected, one read', $n[0][0] === 'ok' && strpos($n[0][1], 'Groups: connected') === 0 && count($GLOBALS['http_log']) === 1);
t_routes(['~groups/v2/groups~' => ['code' => 401, 'body' => ['errors' => [['title' => 'x']]]]]);
$post('pco_sync_action', 'test_connection', []);
$n = $notices();
ok('test connection: 401 => explains credentials, no body echoed', $n[0][0] === 'error' && strpos($n[0][1], 'HTTP 401') !== false);
t_routes([]);
$post('pco_sync_action', 'test_connection', []);
$n = $notices();
ok('test connection: transport failure reported', strpos($n[0][1], 'could not reach') !== false);

// ---------- Refresh tags (church vocabulary) ----------
$routes = [
  '~groups/v2/tag_groups/10/tags~' => ['body' => ['data' => [['id' => '2', 'attributes' => ['name' => 'Young Adults']], ['id' => '3', 'attributes' => ['name' => 'Families']]]]],
  '~groups/v2/tag_groups/11/tags~' => ['body' => ['data' => [['id' => '4', 'attributes' => ['name' => 'North']]]]],
  '~groups/v2/tag_groups~' => ['body' => ['data' => [['id' => '10', 'attributes' => ['name' => 'Life Stage']], ['id' => '11', 'attributes' => ['name' => 'Campus']]]]],
  '~groups/v2/group_types~' => ['body' => ['data' => [['id' => 'gt1', 'attributes' => ['name' => 'Small Groups']], ['id' => 'gt2', 'attributes' => ['name' => 'Classes']]]]],
];
adm_reset(['app_id' => 'id', 'app_secret' => $SECRET, 'engine' => 'v2', 'preset' => 'ak', 'use_source_meta' => 1, 'group_post_type' => 'ak_group', 'group_filters' => []]);
t_routes($routes);
$post('pco_sync_action', 'refresh_tags', ['back' => 'filters']);
$n = $notices();
ok('refresh tags: tag groups and group types cached', $n[0][0] === 'ok' && $pl->tag_map->cached('groups')['tags']['2']['name'] === 'Young Adults' && $pl->tag_map->cached_group_types()['gt2'] === 'Classes');

// ---------- Filters: church language ----------
if (!taxonomy_exists('ak_audience')) register_taxonomy('ak_audience', ['ak_group'], ['label' => 'Audience', 'public' => true]);
$post('pco_sync_save', 'filters', ['mode' => ['groups' => 'choose'], 'filters' => ['groups' => [
  'tag_group:10' => ['taxonomy' => 'ak_audience', 'label' => '', 'terms' => ['2' => '20s & 30s', '3' => '']],
  'tag_group:11' => ['taxonomy' => '__new', 'label' => 'Location', 'terms' => ['4' => 'North']],
  'group_type' => ['taxonomy' => '', 'terms' => ['gt1' => 'Groups']],
  'tag_group:../../x' => ['taxonomy' => 'evil'],
]]]);
$f = get_option(Settings::OPTION)['group_filters'];
ok('filters: tag group mapped to a site taxonomy, override stored by PCO name', $f[0] === ['source' => 'tag_group:10', 'taxonomy' => 'ak_audience', 'pco_name' => 'Life Stage', 'term_labels' => ['Young Adults' => '20s & 30s']], json_encode($f));
ok('filters: "new" taxonomy named after the PCO tag group; override equal to PCO name dropped', $f[1]['taxonomy'] === 'group_campus' && $f[1]['label'] === 'Location' && !isset($f[1]['term_labels']));
ok('filters: "not a filter" rows and malformed sources are not saved', count($f) === 2);
$post('pco_sync_save', 'filters', ['mode' => ['groups' => 'choose'], 'filters' => ['groups' => ['group_type' => ['taxonomy' => 'ak_audience', 'terms' => ['gt1' => 'Life Groups']]]]]);
$f = get_option(Settings::OPTION)['group_filters'];
ok('filters: group type as a filter, override keyed by the group type name', $f[0]['source'] === 'group_type' && $f[0]['term_labels'] === ['Small Groups' => 'Life Groups']);
[$html, $errs] = $render('filters');
ok('filters screen: renders PCO names and the saved override', !$errs && strpos($html, 'Life Stage') !== false && strpos($html, 'Young Adults') !== false && strpos($html, 'value="Life Groups"') !== false, implode(' | ', $errs));
t_settings(['app_id' => 'id', 'app_secret' => $SECRET, 'group_filters' => [['source' => 'tag_group:10', 'taxonomy' => 'group_life-stage']]]);
$post('pco_sync_save', 'filters', ['mode' => ['groups' => 'auto']]);
ok('filters (Legacy): "Automatic (1.x)" removes saved filters', !array_key_exists('group_filters', get_option(Settings::OPTION)));

// ---------- What to sync ----------
adm_reset(['app_id' => 'id', 'app_secret' => $SECRET]);
$post('pco_sync_save', 'content', ['engine' => 'v2', 'group_post_type' => 'AK Group!', 'event_post_type' => '', 'import_events' => '1', 'rule_visibility_public' => '1', 'group_types_include' => ['gt1', 'g"t2'], 'tags_none' => ['4'], 'event_window_months' => '12', 'event_visible' => '']);
$o = get_option(Settings::OPTION);
ok('content: engine and post types cleaned', $o['engine'] === 'v2' && $o['group_post_type'] === 'akgroup' && $o['event_post_type'] === 'events' && $o['import_events'] === 1);
ok('content: only the chosen rules (no hard-coded enrollment rule)', $o['group_rules'] === ['visibility_public' => true, 'group_types_include' => ['gt1', 'gt2'], 'tags_none' => ['4']], json_encode($o['group_rules']));
ok('content: window clamped to 6, Church Center rule off', $o['event_window_months'] === 6 && $o['event_rules'] === ['visible_in_church_center' => false]);
$post('pco_sync_save', 'content', ['engine' => 'legacy', 'event_window_months' => '1']);
ok('content: window minimum 3; engine back to 1.x', get_option(Settings::OPTION)['event_window_months'] === 3 && get_option(Settings::OPTION)['engine'] === 'legacy');

// ---------- Preview gate, preview, schedule ----------
$groups_routes = ['~groups/v2/tag_groups~' => ['body' => ['data' => []]], '~groups/v2/groups~' => ['body' => ['data' => [t_group_item('1', 'North <script>alert(1)<\/script> Men')], 'included' => [['type' => 'Enrollment', 'id' => 'e1', 'attributes' => ['status' => 'open']]]]]];
adm_reset(['app_id' => 'id', 'app_secret' => $SECRET, 'engine' => 'v2', 'sync_enabled' => 1, 'schedule_enabled' => 0, 'cleanup' => 'off']);
$post('pco_sync_save', 'schedule', ['sync_enabled' => '1', 'schedule_enabled' => '1', 'cleanup' => 'trash', 'reconcile_time' => '04:00', 'hourly_delta' => 'off']);
$o = get_option(Settings::OPTION); $n = $notices();
ok('schedule before any preview: schedule and cleanup refused with a notice', (int) $o['schedule_enabled'] === 0 && $o['cleanup'] === 'off' && $n[0][0] === 'error' && $o['reconcile_time'] === '04:00' && $o['hourly_delta'] === 'off');
[$html] = $render('schedule');
ok('schedule screen before preview: choices disabled, "Preview first" shown', strpos($html, 'Preview first') !== false && preg_match('/name="schedule_enabled"[^>]*disabled/', $html));
t_routes([]);
$post('pco_sync_action', 'preview', []);
$n = $notices();
ok('preview that cannot read Planning Center: error notice, gate stays locked', $n[0][0] === 'error' && $pl->state->cursor('preview_at') === '');
t_routes($groups_routes);
$post('pco_sync_action', 'preview', []);
ok('preview: wrote nothing, stored for this user, unlocked the gate', count(t_posts('groups')) === 0 && is_array($app->preview()) && $pl->state->cursor('preview_at') !== '' && !$pl->state->runs());
[$html, $errs] = $render('overview');
ok('overview: preview shows the change as a diff, title escaped', !$errs && strpos($html, 'asp-diff') !== false && strpos($html, '<script>alert(1)<\/script>') === false && strpos($html, '&lt;script&gt;') !== false, implode(' | ', $errs));
ok('overview: Sync now opens a native dialog; safe action autofocused', strpos($html, '<dialog class="asp-dialog" id="pco-dlg-sync-now"') !== false && strpos($html, 'commandfor="pco-dlg-sync-now"') !== false && preg_match('/command="close" commandfor="pco-dlg-sync-now" autofocus/', $html));
$post('pco_sync_save', 'schedule', ['sync_enabled' => '1', 'schedule_enabled' => '1', 'cleanup' => 'trash', 'reconcile_time' => '04:00', 'hourly_delta' => 'auto']);
$o = get_option(Settings::OPTION);
ok('schedule after preview: on, cleanup on, daily action scheduled', (int) $o['schedule_enabled'] === 1 && $o['cleanup'] === 'trash' && $pl->schedule->next_runs()['full'] !== false);
$post('pco_sync_action', 'clear_preview', []);
ok('clear preview', $app->preview() === null);

// ---------- Sync now / presets / lock ----------
$GLOBALS['as_calls'] = [];
$post('pco_sync_action', 'sync_now', []);
ok('sync now (2.0): one background full run queued, nothing inline', (bool) array_filter($GLOBALS['as_calls'], fn($c) => $c[0] === 'pco_sync_run' && $c[1] === ['all', 'full', 'manual']) && count(t_posts('groups')) === 0);
$post('pco_sync_action', 'apply_preset', ['preset' => 'ak', 'back' => 'content']);
$o = get_option(Settings::OPTION);
ok('apply preset AK: targets set, schedule/cleanup/credentials kept', $o['preset'] === 'ak' && $o['group_post_type'] === 'ak_group' && (int) $o['schedule_enabled'] === 1 && $o['app_secret'] === $SECRET);
add_option(State::LOCK, (string) time(), '', 'no');
[$html] = $render('schedule');
ok('schedule screen: stuck lock offered for clearing behind a danger dialog', strpos($html, 'asp-dialog is-danger') !== false && strpos($html, 'value="clear_lock"') !== false);
$post('pco_sync_action', 'clear_lock', ['back' => 'schedule']);
ok('clear lock', get_option(State::LOCK) === false);

// ---------- every screen renders ----------
$pl->state->log_run(['started' => gmdate('c'), 'trigger' => 'webhook', 'kind' => 'groups', 'mode' => 'full', 'status' => 'error', 'api_calls' => 3, 'errors' => ['Could not read Planning Center event instances.'], 'counts' => ['created' => 1]]);
t_settings(array_merge(get_option(Settings::OPTION), ['webhook_secret' => $HOOK, 'import_events' => 1]));
foreach (array_keys(App::PAGES) as $screen) {
  [$html, $errs] = $render($screen);
  $forms = substr_count($html, '<form ');
  ok("screen $screen: renders, no notices, no secrets, one nonce per form", !$errs && strpos($html, 'asp-masthead') !== false && strpos($html, $SECRET) === false && strpos($html, $HOOK) === false && substr_count($html, 'name="_wpnonce"') === $forms, implode(' | ', $errs) . " forms=$forms nonces=" . substr_count($html, 'name="_wpnonce"'));
}
ok('activity: run listed with its error', strpos($render('activity')[0], 'Could not read Planning Center event instances.') !== false);
ok('nav: six screens, current one marked', substr_count($render('filters')[0], 'asp-masthead__link') === 6 && strpos($render('filters')[0], 'asp-masthead__link is-active" href="' . esc_url(App::url('filters'))) !== false);

// ---------- wp-config constants ----------
define('PCO_SYNC_WEBHOOK_SECRET', 'HS-from-config');
$post('pco_sync_save', 'connection', ['webhook_secret' => 'typed', 'app_secret' => '']);
[$html] = $render('connection');
ok('constant set: saved option not changed by the form, value not shown', get_option(Settings::OPTION)['webhook_secret'] === $HOOK && strpos($html, 'HS-from-config') === false && strpos($html, 'PCO_SYNC_WEBHOOK_SECRET') !== false);

adm_reset([]); delete_option(Settings::OPTION); $_POST = []; $_REQUEST = []; $_GET = [];
t_done();
