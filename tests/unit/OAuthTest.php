<?php
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\BrokerClient;
use ArtSpeak\PcoSync\Auth\Crypto;
use ArtSpeak\PcoSync\Auth\OAuthProvider;
use ArtSpeak\PcoSync\Auth\PatProvider;
use ArtSpeak\PcoSync\Auth\RefreshLock;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Settings;

// ---------- Crypto ----------
$c1 = new Crypto('salt-alpha');
$payload = ['access_token' => 'at_123', 'refresh_token' => 'rt_456', 'expires_at' => 1900000000, 'scope' => 'groups calendar'];
$blob = $c1->encrypt($payload);
ok('crypto: encrypt produces prefixed non-plaintext blob', strpos($blob, 'at_123') === false && strpos($blob, 'rt_456') === false && (strncmp($blob, 's1:', 3) === 0 || strncmp($blob, 'o1:', 3) === 0));
ok('crypto: decrypt round-trip matches payload', $c1->decrypt($blob) === $payload);

// Tamper detection
$tampered = substr($blob, 0, -4) . (substr($blob, -4) === 'AAAA' ? 'BBBB' : 'AAAA');
ok('crypto: tampered ciphertext returns null', $c1->decrypt($tampered) === null);
ok('crypto: malformed prefix returns null', $c1->decrypt('x9:notvalid') === null);

// Salt change invalidates decryption
$c2 = new Crypto('salt-beta');
ok('crypto: wrong salt returns null', $c2->decrypt($blob) === null);

// OpenSSL AES-256-GCM fallback path
$c_ssl = new Crypto('salt-alpha', false);
$blob_ssl = $c_ssl->encrypt($payload);
ok('crypto: openssl path encrypts with o1: and decrypts cleanly', strncmp($blob_ssl, 'o1:', 3) === 0 && $c_ssl->decrypt($blob_ssl) === $payload);
ok('crypto: openssl tamper returns null', $c_ssl->decrypt(substr($blob_ssl, 0, -3) . 'xyz') === null);

// ---------- TokenStore ----------
$home = 'https://Church.Example.org/';
$env = 'production';
$paused_const = false;
$store = new TokenStore(
  $c1,
  function () use (&$home) { return $home; },
  function () use (&$env) { return $env; },
  function () use (&$paused_const) { return $paused_const; }
);
$store->clear();
ok('token_store: normalize_home lowercases host and strips trailing slash', TokenStore::normalize_home('HTTPS://Church.Example.ORG/Sub/') === 'https://church.example.org/Sub');
ok('token_store: empty initially', $store->read_raw() === null && !$store->has_connection());

$store->save_connection($payload, ['org_name' => 'Grace Church', 'org_subdomain' => 'grace', 'connected_by' => 'Jane Doe']);
ok('token_store: saved as non-autoloaded', ($GLOBALS['wp_options_autoload'][TokenStore::OPTION] ?? null) === 'no' && ($GLOBALS['wp_options_autoload'][TokenStore::FP_OPTION] ?? null) === 'no');
ok('token_store: read_tokens returns decrypted tokens', $store->read_tokens() === $payload);
ok('token_store: has_connection is true', $store->has_connection());
$meta = $store->meta();
ok('token_store: meta contains org info and no secrets', $meta['org_name'] === 'Grace Church' && $meta['connected_by'] === 'Jane Doe' && !isset($meta['enc']) && !isset($meta['access_token']) && !isset($meta['refresh_token']) && !isset($meta['bound_fingerprint']));

// update_tokens rotates and keeps prev_refresh_enc
$payload2 = ['access_token' => 'at_new', 'refresh_token' => 'rt_new', 'expires_at' => 1900007200, 'scope' => 'groups calendar'];
$store->update_tokens($payload2);
$raw_after = $store->read_raw();
ok('token_store: update_tokens saves new tokens and encrypted prev_refresh_enc', $store->read_tokens()['access_token'] === 'at_new' && !empty($raw_after['prev_refresh_enc']) && $c1->decrypt($raw_after['prev_refresh_enc'])['refresh_token'] === 'rt_456');

// Binding checks
ok('token_store: binding ok on matching home + production + fingerprint', $store->check_binding()['ok'] === true);
$home = 'https://staging.example.org';
$b_home = $store->check_binding();
ok('token_store: home_url mismatch pauses', !$b_home['ok'] && $b_home['reason'] === 'home_mismatch');
$home = 'https://church.example.org';
$env = 'staging';
$b_env = $store->check_binding();
ok('token_store: non-production env pauses production-bound connection', !$b_env['ok'] && $b_env['reason'] === 'non_production');
$env = 'production';
$saved_fp = get_option(TokenStore::FP_OPTION);
update_option(TokenStore::FP_OPTION, 'wrong-fp', false);
$b_fp = $store->check_binding();
ok('token_store: fingerprint mismatch pauses', !$b_fp['ok'] && $b_fp['reason'] === 'fingerprint_mismatch');
update_option(TokenStore::FP_OPTION, $saved_fp, false);
$paused_const = true;
$b_const = $store->check_binding();
ok('token_store: PCO_SYNC_OAUTH_PAUSE forces pause', !$b_const['ok'] && $b_const['reason'] === 'constant');
$paused_const = false;

// claim_site rebinds without refreshing
$home = 'https://newdomain.example.org';
$store->set_status(TokenStore::STATUS_PAUSED_CLONE, 'home_mismatch');
$store->claim_site();
ok('token_store: claim_site rebinds home and clears paused_clone', $store->check_binding()['ok'] === true && $store->meta()['bound_home'] === 'https://newdomain.example.org' && $store->meta()['status'] === TokenStore::STATUS_OK);

// ---------- Settings auth_mode & PatProvider ----------
update_option(Settings::OPTION, ['app_id' => 'pat_id', 'app_secret' => 'pat_secret']);
$settings = new Settings($store);
ok('settings: missing auth_mode defaults to pat', $settings->auth_mode() === 'pat' && $settings->has_credentials());
$pat = new PatProvider($settings);
ok('pat_provider: Basic auth header and status', $pat->mode() === 'pat' && $pat->is_connected() && $pat->authorization_header() === 'Basic ' . base64_encode('pat_id:pat_secret') && !$pat->refresh_on_unauthorized());

update_option(Settings::OPTION, ['auth_mode' => 'oauth']);
ok('settings: oauth mode uses TokenStore::has_connection()', $settings->auth_mode() === 'oauth' && $settings->has_credentials());
$store->set_status(TokenStore::STATUS_REVOKED, 'revoked');
ok('settings: revoked oauth connection has_credentials() === false', !$settings->has_credentials());
$store->clear();
ok('token_store: clear removes both options', get_option(TokenStore::OPTION, null) === null && get_option(TokenStore::FP_OPTION, null) === null);

// ---------- BrokerClient ----------
$broker_default = new BrokerClient();
ok('broker: default base URL is connect.artspeakcreative.com', $broker_default->base_url() === 'https://connect.artspeakcreative.com');
$GLOBALS['wp_filters']['pco_sync_broker_url'] = [function () { return 'https://broker.test/'; }];
ok('broker: pco_sync_broker_url filter overrides base URL', $broker_default->base_url() === 'https://broker.test');
unset($GLOBALS['wp_filters']['pco_sync_broker_url']);
$start = $broker_default->start_url(['v' => 1, 'scopes' => 'groups calendar']);
ok('broker: start_url encodes req as base64url', strpos($start, 'https://connect.artspeakcreative.com/oauth/pco/start?req=') === 0);

// ---------- OAuthProvider + RefreshLock + Client ----------
$now = 1700000000;
$clock = function () use (&$now) { return $now; };
$home = 'https://church.example.org';
$env = 'production';
$paused_const = false;
$store->save_connection([
  'access_token' => 'at_initial',
  'refresh_token' => 'rt_initial',
  'expires_at' => $now + 3600,
  'scope' => 'groups calendar',
], ['org_name' => 'Grace Church']);

$broker_calls = [];
$broker_handler = function ($url, $args) use (&$broker_calls, &$now) {
  $broker_calls[] = ['url' => $url, 'body' => json_decode($args['body'], true)];
  return [
    'response' => ['code' => 200],
    'headers' => [],
    'body' => json_encode([
      'access_token' => 'at_refreshed_' . count($broker_calls),
      'refresh_token' => 'rt_refreshed_' . count($broker_calls),
      'created_at' => $now,
      'expires_in' => 7200,
      'scope' => 'groups calendar',
    ]),
  ];
};
$broker = new BrokerClient($broker_handler, 'https://broker.local');
$lock = new RefreshLock($clock, function () {});
$oauth = new OAuthProvider($store, $broker, $lock, $clock);

ok('oauth: returns Bearer token when fresh without calling broker', $oauth->authorization_header() === 'Bearer at_initial' && count($broker_calls) === 0);

// Proactive refresh when < 5 min left
$now = 1700003350; // 250s left (< 300s)
$hdr = $oauth->authorization_header();
ok('oauth: proactive refresh triggers under 300s and saves new token pair', $hdr === 'Bearer at_refreshed_1' && count($broker_calls) === 1 && $store->read_tokens()['refresh_token'] === 'rt_refreshed_1');

// 401 single-retry through Api\Client
$pco_log = [];
$pco_n = 0;
$pco_transport = function ($url, $args) use (&$pco_log, &$pco_n) {
  $pco_n++;
  $pco_log[] = ['url' => $url, 'auth' => $args['headers']['Authorization'] ?? ''];
  if ($pco_n === 1) {
    return ['response' => ['code' => 401], 'headers' => [], 'body' => '{}'];
  }
  return ['response' => ['code' => 200], 'headers' => [], 'body' => json_encode(['data' => [['id' => 'g1']]])];
};
$client = new Client($settings, $pco_transport, function () {}, $oauth);
$res = $client->get(Client::BASE . '/groups/v2/groups');
ok('oauth + client: 401 triggers one refresh and retries with new Bearer token', $res->ok() && count($pco_log) === 2 && $pco_log[0]['auth'] === 'Bearer at_refreshed_1' && $pco_log[1]['auth'] === 'Bearer at_refreshed_2' && count($broker_calls) === 2);

// Double-401 stops after single retry (no infinite loop)
$pco_log2 = [];
$always401 = function ($url, $args) use (&$pco_log2) {
  $pco_log2[] = $args['headers']['Authorization'] ?? '';
  return ['response' => ['code' => 401], 'headers' => [], 'body' => '{}'];
};
$client401 = new Client($settings, $always401, function () {}, $oauth);
$res401 = $client401->get(Client::BASE . '/groups/v2/groups');
ok('oauth + client: persistent 401 retries only once', $res401->code === 401 && count($pco_log2) === 2 && count($broker_calls) === 3);

// RefreshLock double-checked re-read: simulate another process refreshing while we acquire lock
$store->update_tokens(['access_token' => 'at_stale', 'refresh_token' => 'rt_stale', 'expires_at' => $now + 100, 'scope' => 'groups calendar']);
$calls_before = count($broker_calls);
// Pre-acquire lock by another worker, then release and write fresh tokens during wait
$lock->acquire();
$wait_steps = 0;
$lock2 = new RefreshLock($clock, function () use (&$wait_steps, $lock, $store, $now) {
  $wait_steps++;
  if ($wait_steps === 1) {
    $store->update_tokens(['access_token' => 'at_other_worker', 'refresh_token' => 'rt_other_worker', 'expires_at' => $now + 7200, 'scope' => 'groups calendar']);
    $lock->release();
  }
});
$oauth2 = new OAuthProvider($store, $broker, $lock2, $clock);
$hdr2 = $oauth2->authorization_header();
ok('refresh_lock: contending worker waits and uses other worker refreshed token without extra broker call', $hdr2 === 'Bearer at_other_worker' && count($broker_calls) === $calls_before);

// Stale lock (> 60s) recovery
delete_option(RefreshLock::LOCK);
add_option(RefreshLock::LOCK, (string) ($now - 120), '', 'no');
ok('refresh_lock: stale lock > 60s is reclaimed', $lock->acquire() === true);
$lock->release();

// invalid_grant -> needs_reconnect
$err_broker = new BrokerClient(function () {
  return ['response' => ['code' => 400], 'headers' => [], 'body' => json_encode(['error' => 'invalid_grant'])];
}, 'https://broker.local');
$store->update_tokens(['access_token' => 'at_exp', 'refresh_token' => 'rt_bad', 'expires_at' => $now - 10, 'scope' => 'groups calendar']);
$oauth_err = new OAuthProvider($store, $err_broker, $lock, $clock);
ok('oauth: invalid_grant marks needs_reconnect and returns null', $oauth_err->authorization_header() === null && $store->meta()['status'] === TokenStore::STATUS_NEEDS_RECONNECT);

// 5xx / transport error -> broker_unreachable, tokens preserved
$down_broker = new BrokerClient(function () {
  return new WP_Error('http_request_failed', 'Connection timed out');
}, 'https://broker.local');
$store->update_tokens(['access_token' => 'at_exp2', 'refresh_token' => 'rt_keep', 'expires_at' => $now - 10, 'scope' => 'groups calendar']);
$oauth_down = new OAuthProvider($store, $down_broker, $lock, $clock);
ok('oauth: broker down marks broker_unreachable and keeps tokens', $oauth_down->authorization_header() === null && $store->meta()['status'] === TokenStore::STATUS_BROKER_UNREACHABLE && $store->read_tokens()['refresh_token'] === 'rt_keep');

// Staging clone pause: does NOT call broker
$home = 'https://cloned-staging.example.org';
$store->update_tokens(['access_token' => 'at_live', 'refresh_token' => 'rt_live', 'expires_at' => $now - 10, 'scope' => 'groups calendar']);
$broker_called_on_clone = 0;
$clone_broker = new BrokerClient(function () use (&$broker_called_on_clone) {
  $broker_called_on_clone++;
  return ['response' => ['code' => 200], 'headers' => [], 'body' => '{}'];
}, 'https://broker.local');
$oauth_clone = new OAuthProvider($store, $clone_broker, $lock, $clock);
ok('oauth: cloned site pauses and never calls broker', $oauth_clone->authorization_header() === null && $broker_called_on_clone === 0 && $store->meta()['status'] === TokenStore::STATUS_PAUSED_CLONE);

// Cleanup unit test state
$store->clear();
update_option(Settings::OPTION, []);
