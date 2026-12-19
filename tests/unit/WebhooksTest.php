<?php
// Unit tests for multi-secret webhook verification, Schedule events hourly-delta rule, and WebhookManager reconciliation + staging guard.
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\Crypto;
use ArtSpeak\PcoSync\Auth\OAuthProvider;
use ArtSpeak\PcoSync\Auth\PatProvider;
use ArtSpeak\PcoSync\Auth\RefreshLock;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Auth\BrokerClient;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Webhook\Controller;
use ArtSpeak\PcoSync\Webhook\Manager;

// Reset options before tests.
$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options_autoload'] = [];

// ---------------- 1. Multi-secret HMAC verification ----------------
$settings = new Settings();
$ctrl = new Controller($settings, function () {}, function () {});
$body = '{"data":[{"type":"EventDelivery","attributes":{"name":"groups.v2.events.group.updated"}}]}';

// Empty secrets => false.
ok('webhook verify: rejects when no secrets stored', !$ctrl->verify($body, hash_hmac('sha256', $body, 'any')));
ok('webhook verify: rejects empty signature', !$ctrl->verify($body, ''));

// Store two active managed subscriptions + one inactive + legacy secret.
$GLOBALS['wp_options'][Manager::OPTION] = [
  '101' => ['id' => '101', 'name' => 'groups.v2.events.group.created', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => true, 'secret' => 'sec_one_64chars', 'created_at' => '2026-12-19T00:00:00Z'],
  '102' => ['id' => '102', 'name' => 'groups.v2.events.group.updated', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => true, 'secret' => 'sec_two_64chars', 'created_at' => '2026-12-19T00:00:00Z'],
  '103' => ['id' => '103', 'name' => 'groups.v2.events.group.destroyed', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => false, 'secret' => 'sec_inactive', 'created_at' => '2026-12-19T00:00:00Z'],
];
$GLOBALS['wp_options']['planning_center_settings'] = ['webhook_secret' => 'sec_legacy_pat'];

ok('webhook verify: accepts managed secret #1', $ctrl->verify($body, hash_hmac('sha256', $body, 'sec_one_64chars')));
ok('webhook verify: accepts managed secret #2 (uppercase/whitespace trimmed)', $ctrl->verify($body, '  ' . strtoupper(hash_hmac('sha256', $body, 'sec_two_64chars')) . '  '));
ok('webhook verify: accepts legacy PAT webhook_secret', $ctrl->verify($body, hash_hmac('sha256', $body, 'sec_legacy_pat')));
ok('webhook verify: rejects inactive managed subscription secret', !$ctrl->verify($body, hash_hmac('sha256', $body, 'sec_inactive')));
ok('webhook verify: rejects invalid signature', !$ctrl->verify($body, hash_hmac('sha256', $body, 'wrong_secret')));

// ---------------- 2. Schedule logic ----------------
$sch = new Schedule($settings);
$base_v2 = ['sync_enabled' => 1, 'schedule_enabled' => 1, 'engine' => 'v2', 'hourly_delta' => 'auto'];

// Managed webhooks on (no legacy secret), events OFF => webhooks_on true, delta false.
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 0];
ok('schedule: webhooks_on true with managed webhooks only', $sch->webhooks_on() === true);
ok('schedule: managed webhooks + events OFF => full only, no hourly delta', $sch->wants() === ['full' => true, 'delta' => false] && $sch->delta_kind() === '');

// Managed webhooks on, events ON => hourly delta stays active for EVENTS!
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 1];
ok('schedule: managed webhooks + events ON => hourly delta stays active for events', $sch->wants() === ['full' => true, 'delta' => true] && $sch->delta_kind() === 'events');

// Legacy secret only + events ON => hourly delta stays active for events!
unset($GLOBALS['wp_options'][Manager::OPTION]);
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 1, 'webhook_secret' => 'legacy_sec'];
ok('schedule: legacy webhook + events ON => hourly delta stays active for events', $sch->webhooks_on() === true && $sch->wants() === ['full' => true, 'delta' => true] && $sch->delta_kind() === 'events');

// Webhooks OFF + events ON => hourly delta covers ALL.
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 1];
ok('schedule: webhooks OFF + events ON => hourly delta covers all', $sch->webhooks_on() === false && $sch->wants() === ['full' => true, 'delta' => true] && $sch->delta_kind() === 'all');

// hourly_delta = 'off' disables delta even when events ON.
$GLOBALS['wp_options']['planning_center_settings'] = array_merge($base_v2, ['import_events' => 1, 'hourly_delta' => 'off']);
ok('schedule: hourly_delta off disables delta', $sch->wants() === ['full' => true, 'delta' => false] && $sch->delta_kind() === '');

// Signature changes when toggling events on with webhooks active.
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 0, 'webhook_secret' => 'legacy_sec'];
$sig_no_events = $sch->signature();
$GLOBALS['wp_options']['planning_center_settings'] = $base_v2 + ['import_events' => 1, 'webhook_secret' => 'legacy_sec'];
ok('schedule: signature changes when import_events toggles under active webhooks', $sig_no_events !== $sch->signature());

// ---------------- 3. Manager reconciliation + staging guard ----------------
$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options_autoload'] = [];

$make_http_log_transport = function (callable $handler, array &$log): callable {
  return function ($url, $args) use ($handler, &$log) {
    $method = strtoupper((string) ($args['method'] ?? 'GET'));
    $body = isset($args['body']) ? json_decode((string) $args['body'], true) : null;
    $log[] = ['method' => $method, 'url' => $url, 'body' => $body];
    $res = $handler($method, $url, $body);
    if ($res instanceof WP_Error) return $res;
    return [
      'response' => ['code' => $res['code'] ?? 200],
      'headers' => $res['headers'] ?? [],
      'body' => isset($res['body']) ? (is_string($res['body']) ? $res['body'] : json_encode($res['body'])) : '',
    ];
  };
};

// 3a. Fresh enable() in PAT mode creates all 3 target subscriptions and saves non-autoloaded option.
$GLOBALS['wp_options']['planning_center_settings'] = ['app_id' => 'pat_id', 'app_secret' => 'pat_sec'];
$log = [];
$seq = 200;
$transport = $make_http_log_transport(function ($method, $url, $body) use (&$seq) {
  if ($method === 'GET' && strpos($url, '/webhooks/v2/webhook_subscriptions') !== false) {
    return ['code' => 200, 'body' => ['data' => []]];
  }
  if ($method === 'POST' && preg_match('#/webhooks/v2/webhook_subscriptions$#', $url)) {
    $seq++;
    $attrs = $body['data']['attributes'] ?? [];
    return ['code' => 201, 'body' => ['data' => [
      'id' => (string) $seq,
      'type' => 'WebhookSubscription',
      'attributes' => [
        'name' => $attrs['name'] ?? '',
        'url' => $attrs['url'] ?? '',
        'active' => true,
        'authenticity_secret' => 'secret_' . $seq,
        'created_at' => '2026-12-19T12:00:00Z',
      ],
    ]]];
  }
  return ['code' => 500, 'body' => []];
}, $log);

$store = new TokenStore(new Crypto());
$client = new Client($settings, $transport, function () {}, new PatProvider($settings));
$mgr = new Manager($settings, $client, $store, function () { return 'https://church.example.org/wp-json/planning-center/v1/webhook'; });

$res = $mgr->enable();
ok('manager enable: creates 3 target subscriptions cleanly', $res['ok'] === true && $res['created'] === 3 && count($mgr->subscriptions()) === 3);
ok('manager enable: option stored non-autoloaded', ($GLOBALS['wp_options_autoload'][Manager::OPTION] ?? null) === 'no');
ok('manager enable: public_subscriptions never leaks secret', !array_key_exists('secret', $res['subscriptions']['201']) && $res['subscriptions']['201']['has_secret'] === true);
ok('manager enable: Controller verifies deliveries for all 3 created subscriptions',
  $ctrl->verify($body, hash_hmac('sha256', $body, 'secret_201')) &&
  $ctrl->verify($body, hash_hmac('sha256', $body, 'secret_202')) &&
  $ctrl->verify($body, hash_hmac('sha256', $body, 'secret_203'))
);

// 3b. Reconcile: adopts #1 (has secret), reactivates #2 (inactive -> PATCH), rotates #3 (missing secret -> POST rotate_secret).
$GLOBALS['wp_options'][Manager::OPTION] = [];
$log2 = [];
$transport2 = $make_http_log_transport(function ($method, $url, $body) {
  if ($method === 'GET' && strpos($url, '/webhooks/v2/webhook_subscriptions') !== false) {
    return ['code' => 200, 'body' => ['data' => [
      ['id' => '301', 'type' => 'WebhookSubscription', 'attributes' => ['name' => 'groups.v2.events.group.created', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => true, 'authenticity_secret' => 'sec_301', 'created_at' => '2026-12-19T00:00:00Z']],
      ['id' => '302', 'type' => 'WebhookSubscription', 'attributes' => ['name' => 'groups.v2.events.group.updated', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => false, 'authenticity_secret' => 'sec_302', 'created_at' => '2026-12-19T00:00:00Z']],
      ['id' => '303', 'type' => 'WebhookSubscription', 'attributes' => ['name' => 'groups.v2.events.group.destroyed', 'url' => 'https://church.example.org/wp-json/planning-center/v1/webhook', 'active' => true, 'authenticity_secret' => '', 'created_at' => '2026-12-19T00:00:00Z']],
      // Unrelated URL must be ignored.
      ['id' => '999', 'type' => 'WebhookSubscription', 'attributes' => ['name' => 'groups.v2.events.group.created', 'url' => 'https://other.example.org/hook', 'active' => true, 'authenticity_secret' => 'sec_999']],
    ]]];
  }
  if ($method === 'PATCH' && preg_match('#/webhook_subscriptions/302$#', $url)) {
    return ['code' => 200, 'body' => ['data' => ['id' => '302', 'type' => 'WebhookSubscription', 'attributes' => ['active' => true, 'authenticity_secret' => 'sec_302']]]];
  }
  if ($method === 'POST' && preg_match('#/webhook_subscriptions/303/rotate_secret$#', $url)) {
    return ['code' => 201, 'body' => ['data' => ['id' => '303', 'type' => 'WebhookSubscription', 'attributes' => ['active' => true, 'authenticity_secret' => 'sec_303_rotated']]]];
  }
  return ['code' => 500, 'body' => []];
}, $log2);

$client2 = new Client($settings, $transport2, function () {}, new PatProvider($settings));
$mgr2 = new Manager($settings, $client2, $store, function () { return 'https://church.example.org/wp-json/planning-center/v1/webhook'; });
$res2 = $mgr2->enable();
$subs2 = $mgr2->subscriptions();
ok('manager reconcile: adopts, reactivates, rotates secret, ignores other URLs',
  $res2['ok'] === true && $res2['adopted'] === 2 && $res2['activated'] === 1 && $res2['rotated'] === 1 &&
  count($subs2) === 3 && !isset($subs2['999']) && $subs2['303']['secret'] === 'sec_303_rotated' && $subs2['302']['active'] === true
);

// 3c. disable() deletes all 3 on PCO (204 and 404 both ok) and clears local option.
$del_log = [];
$del_transport = $make_http_log_transport(function ($method, $url) {
  if ($method === 'DELETE' && strpos($url, '/303') !== false) return ['code' => 404];
  if ($method === 'DELETE') return ['code' => 204];
  return ['code' => 500];
}, $del_log);
$mgr_del = new Manager($settings, new Client($settings, $del_transport, function () {}, new PatProvider($settings)), $store, function () { return 'https://church.example.org/wp-json/planning-center/v1/webhook'; });
$dres = $mgr_del->disable();
ok('manager disable: deletes all 3 (204 + 404) and clears local option',
  $dres['ok'] === true && $dres['deleted'] === 3 && count($del_log) === 3 && empty($mgr_del->subscriptions())
);

// 3d. Staging/clone guard: OAuth bound to live.example.org, current site is staging.example.org => refuses enable & disable with 0 API calls.
$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options']['planning_center_settings'] = ['auth_mode' => 'oauth'];
$live_store = new TokenStore(new Crypto(), function () { return 'https://live.example.org'; }, function () { return 'production'; });
$live_store->save_connection([
  'access_token' => 'at_live',
  'refresh_token' => 'rt_live',
  'expires_at' => time() + 3600,
  'scope' => 'groups calendar webhooks',
], ['org_name' => 'Live Church']);

// Now simulate a staging copy of the database running on https://staging.example.org.
$staging_store = new TokenStore(new Crypto(), function () { return 'https://staging.example.org'; }, function () { return 'production'; });
$GLOBALS['wp_options'][Manager::OPTION] = [
  '501' => ['id' => '501', 'name' => 'groups.v2.events.group.created', 'url' => 'https://live.example.org/wp-json/planning-center/v1/webhook', 'active' => true, 'secret' => 'live_sec', 'created_at' => '2026-12-19T00:00:00Z'],
];
$staging_calls = [];
$staging_transport = $make_http_log_transport(function () { return ['code' => 200, 'body' => []]; }, $staging_calls);
$staging_settings = new Settings($staging_store);
$staging_oauth = new OAuthProvider($staging_store, new BrokerClient(), new RefreshLock());
$staging_client = new Client($staging_settings, $staging_transport, function () {}, $staging_oauth);
$staging_mgr = new Manager($staging_settings, $staging_client, $staging_store, function () { return 'https://staging.example.org/wp-json/planning-center/v1/webhook'; });

$st_en = $staging_mgr->enable();
ok('staging guard: refuses enable() on URL mismatch with 0 API calls', $st_en['ok'] === false && count($staging_calls) === 0 && strpos($st_en['error'], 'live.example.org') !== false);

$st_dis = $staging_mgr->disable(false);
ok('staging guard: refuses disable(false) on URL mismatch with 0 API calls and preserves option', $st_dis['ok'] === false && count($staging_calls) === 0 && count($staging_mgr->subscriptions()) === 1);

$st_best = $staging_mgr->disable(true);
ok('staging guard: disable(true) during disconnect clears local option with 0 remote DELETE calls', $st_best['ok'] === true && $st_best['skipped_remote'] === true && count($staging_calls) === 0 && empty($staging_mgr->subscriptions()));

// 3e. 403 / 401 errors explain Developer Terms / permission, and never tell the user to reconnect for a webhooks scope.
$live_calls = [];
$forbid_transport = $make_http_log_transport(function () { return ['code' => 403, 'body' => ['errors' => [['detail' => 'Forbidden']]]]; }, $live_calls);
$live_settings = new Settings($live_store);
$live_oauth = new OAuthProvider($live_store, new BrokerClient(), new RefreshLock());
$live_mgr = new Manager($live_settings, new Client($live_settings, $forbid_transport, function () {}, $live_oauth), $live_store, function () { return 'https://live.example.org/wp-json/planning-center/v1/webhook'; });
$f_res = $live_mgr->enable();
ok('manager enable: 403 explains Developer Terms / permission, no webhooks-scope reconnect advice',
  $f_res['ok'] === false && strpos($f_res['error'], '403') !== false && strpos($f_res['error'], 'Developer & API Terms') !== false
  && stripos($f_res['error'], 'scope') === false && strpos($f_res['error'], 'grant Webhooks access') === false
);

$unauth_calls = [];
$unauth_transport = $make_http_log_transport(function () { return ['code' => 401, 'body' => ['errors' => [['detail' => 'Unauthorized']]]]; }, $unauth_calls);
// PAT mode: an OAuth 401 first triggers a broker token refresh, which is out of scope for this unit test.
$GLOBALS['wp_options']['planning_center_settings'] = ['app_id' => 'pat_id', 'app_secret' => 'pat_sec'];
$unauth_settings = new Settings($live_store);
$unauth_mgr = new Manager($unauth_settings, new Client($unauth_settings, $unauth_transport, function () {}, new PatProvider($unauth_settings)), $live_store, function () { return 'https://live.example.org/wp-json/planning-center/v1/webhook'; });
$u_res = $unauth_mgr->enable();
ok('manager enable: 401 explains Developer Terms / permission, no webhooks-scope reconnect advice',
  $u_res['ok'] === false && strpos($u_res['error'], '401') !== false && strpos($u_res['error'], 'Developer & API Terms') !== false && stripos($u_res['error'], 'scope') === false
);

// 3f. A plain 'groups calendar' OAuth token (no webhooks scope) can enable automatic webhooks.
$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options']['planning_center_settings'] = ['auth_mode' => 'oauth'];
$gc_store = new TokenStore(new Crypto(), function () { return 'https://live.example.org'; }, function () { return 'production'; });
$gc_store->save_connection([
  'access_token' => 'at_gc',
  'refresh_token' => 'rt_gc',
  'expires_at' => time() + 3600,
  'scope' => 'groups calendar',
], ['org_name' => 'Live Church']);
$gc_calls = [];
$gc_seq = 700;
$gc_transport = $make_http_log_transport(function ($method, $url, $body) use (&$gc_seq) {
  if ($method === 'GET') return ['code' => 200, 'body' => ['data' => []]];
  if ($method === 'POST') {
    $gc_seq++;
    $attrs = $body['data']['attributes'] ?? [];
    return ['code' => 201, 'body' => ['data' => ['type' => 'WebhookSubscription', 'id' => (string) $gc_seq, 'attributes' => ['name' => $attrs['name'] ?? '', 'url' => $attrs['url'] ?? '', 'active' => true, 'authenticity_secret' => 'sec_' . $gc_seq]]]];
  }
  return ['code' => 500, 'body' => []];
}, $gc_calls);
$gc_settings = new Settings($gc_store);
$gc_oauth = new OAuthProvider($gc_store, new BrokerClient(), new RefreshLock());
$gc_mgr = new Manager($gc_settings, new Client($gc_settings, $gc_transport, function () {}, $gc_oauth), $gc_store, function () { return 'https://live.example.org/wp-json/planning-center/v1/webhook'; });
$gc_res = $gc_mgr->enable();
ok('manager enable: groups calendar token registers 3 subscriptions without a webhooks scope', $gc_res['ok'] === true && $gc_res['created'] === 3 && count($gc_mgr->subscriptions()) === 3);
ok('scope check removed: Manager has no oauth_has_webhooks_scope()', !method_exists(Manager::class, 'oauth_has_webhooks_scope'));
ok('connect scopes: SCOPES is groups calendar (no webhooks)', \ArtSpeak\PcoSync\Auth\ConnectController::SCOPES === 'groups calendar');

$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options_autoload'] = [];
