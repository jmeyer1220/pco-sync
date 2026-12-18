<?php
// OAuth 2.0 end-to-end scratch WordPress test: ConnectController, mock broker, TokenStore DB autoload,
// OAuthProvider refresh/401, Runner guardrails, and Connection screen rendering in all 5 states.
// Run: tests/scratch/run.sh oauth
require __DIR__ . '/lib.php';

use ArtSpeak\PcoSync\Admin\Kit;
use ArtSpeak\PcoSync\Auth\ConnectController;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Settings;

$pl = PlanningCenterImporter::instance()->plugin();
$app = $pl->admin;
Kit::load(PCO_SYNC_FILE);

// Ensure admin user is logged in for controller/screen checks
$admin_id = 1;
wp_set_current_user($admin_id);
$u = wp_get_current_user();
if (!user_can($u, 'manage_options')) {
  $u->set_role('administrator');
}

// Clean slate
$pl->token_store->clear();
$pl->settings->save(['engine' => 'v2', 'import_events' => 0]);
$app->take_notices();

// Mock broker HTTP responses via pre_http_request
$broker_log = [];
$broker_responder = null;
add_filter('pre_http_request', function ($pre, $args, $url) use (&$broker_log, &$broker_responder) {
  if (strpos($url, 'connect.artspeakcreative.com') === false) {
    return $pre;
  }
  $body = json_decode((string) ($args['body'] ?? ''), true);
  $broker_log[] = ['url' => $url, 'body' => $body];
  if ($broker_responder) {
    return $broker_responder($url, $body);
  }
  return new WP_Error('mock_broker_unhandled', 'No broker responder for ' . $url);
}, 5, 3);

$render = function (string $screen) use ($app): array {
  $_GET['page'] = \ArtSpeak\PcoSync\Admin\App::PAGES[$screen][0];
  $errs = [];
  set_error_handler(function ($no, $str, $file, $line) use (&$errs) {
    $errs[] = "{$str} ({$file}:{$line})";
    return true;
  });
  ob_start();
  $app->render();
  $html = (string) ob_get_clean();
  restore_error_handler();
  return [$html, $errs];
};

// ---------- 1. Disconnected screen ----------
[$html, $errs] = $render('connection');
ok('screen disconnected: renders cleanly with Connect button and collapsed PAT',
  !$errs
  && strpos($html, 'Connect with Planning Center') !== false
  && strpos($html, '<details><summary>Advanced: use a Personal Access Token</summary>') !== false
  && strpos($html, 'pco_sync_oauth_connect') !== false,
  implode(' | ', $errs)
);

// ---------- 2. ConnectController::start_connect ----------
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_connect')];
$_REQUEST = $_POST;
$start_url = $pl->connect->start_connect($admin_id, $_POST, true);
$pending = get_transient(ConnectController::pending_key($admin_id));
$parsed_q = [];
parse_str((string) parse_url($start_url, PHP_URL_QUERY), $parsed_q);
$req_json = base64_decode(strtr((string) ($parsed_q['req'] ?? ''), '-_', '+/'));
$req = json_decode($req_json, true);

ok('connect start: creates pending transient with verifier + nonce',
  is_array($pending) && !empty($pending['handoff_verifier']) && !empty($pending['wp_nonce'])
);
ok('connect start: broker URL carries sha256(verifier) challenge and scopes',
  strpos($start_url, 'https://connect.artspeakcreative.com/oauth/pco/start?req=') === 0
  && is_array($req)
  && ($req['handoff_challenge'] ?? '') === hash('sha256', (string) $pending['handoff_verifier'])
  && ($req['wp_nonce'] ?? '') === $pending['wp_nonce']
  && ($req['scopes'] ?? '') === 'groups calendar'
);

// ---------- 3. Denial & invalid nonce ----------
$pl->connect->handle_return($admin_id, ['oauth_error' => 'access_denied']);
$n = $app->take_notices();
ok('connect return: access_denied shows notice and clears pending transient',
  !empty($n) && $n[0][0] === 'error' && strpos($n[0][1], 'canceled') !== false && get_transient(ConnectController::pending_key($admin_id)) === false
);

// Start fresh flow and test invalid nonce
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_connect')];
$_REQUEST = $_POST;
$pl->connect->start_connect($admin_id, $_POST, true);
$pl->connect->handle_return($admin_id, ['handoff' => 'blob', 'nonce' => 'wrong-nonce']);
$n = $app->take_notices();
ok('connect return: bad nonce rejected', !empty($n) && $n[0][0] === 'error' && !$pl->token_store->has_connection());

// ---------- 4. Happy-path callback exchange ----------
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_connect')];
$_REQUEST = $_POST;
$pl->connect->start_connect($admin_id, $_POST, true);
$pending = get_transient(ConnectController::pending_key($admin_id));

$JTI_RUN = 'jti-' . uniqid('', true);
$ACCESS_SECRET = 'pco_at_super_secret_token_999';
$REFRESH_SECRET = 'pco_rt_super_secret_token_888';

$broker_responder = function ($url, $body) use ($pending, $ACCESS_SECRET, $REFRESH_SECRET, $JTI_RUN) {
  if (strpos($url, '/oauth/pco/exchange') !== false) {
    if (($body['handoff_verifier'] ?? '') !== $pending['handoff_verifier']) {
      return ['response' => ['code' => 400], 'headers' => [], 'body' => json_encode(['error' => 'bad_verifier'])];
    }
    return [
      'response' => ['code' => 200],
      'headers' => [],
      'body' => json_encode([
        'access_token' => $ACCESS_SECRET,
        'refresh_token' => $REFRESH_SECRET,
        'created_at' => time(),
        'expires_in' => 7200,
        'scope' => 'groups calendar',
        'jti' => $JTI_RUN,
        'org' => ['name' => 'Living Springs Church', 'subdomain' => 'livingsprings'],
        'person' => ['first_name' => 'Jonathan', 'last_name' => 'Meyer'],
      ]),
    ];
  }
  return ['response' => ['code' => 404], 'headers' => [], 'body' => '{}'];
};

$ret = $pl->connect->handle_return($admin_id, ['handoff' => 'sealed-handoff-1', 'nonce' => $pending['wp_nonce']]);
$n = $app->take_notices();
ok('connect return: happy path exchanges handoff, saves tokens, switches to oauth',
  strpos($ret, 'page=artspeak-pco-sync-connection') !== false
  && !empty($n) && $n[0][0] === 'ok'
  && $pl->settings->auth_mode() === 'oauth'
  && $pl->settings->has_credentials()
  && $pl->token_store->read_tokens()['access_token'] === $ACCESS_SECRET
);

// Verify non-autoloaded in wp_options DB
global $wpdb;
$al_oauth = (string) $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", TokenStore::OPTION));
$al_fp = (string) $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", TokenStore::FP_OPTION));
ok('db: pco_sync_oauth and pco_sync_oauth_fp are non-autoloaded',
  in_array($al_oauth, ['no', 'off'], true) && in_array($al_fp, ['no', 'off'], true),
  "oauth={$al_oauth} fp={$al_fp}"
);

// jti replay protection
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_connect')];
$_REQUEST = $_POST;
$pl->connect->start_connect($admin_id, $_POST, true);
$pending2 = get_transient(ConnectController::pending_key($admin_id));
$broker_responder = function ($url, $body) use ($JTI_RUN) {
  return [
    'response' => ['code' => 200],
    'headers' => [],
    'body' => json_encode([
      'access_token' => 'replay_at', 'refresh_token' => 'replay_rt',
      'created_at' => time(), 'expires_in' => 7200, 'jti' => $JTI_RUN,
    ]),
  ];
};
$pl->connect->handle_return($admin_id, ['handoff' => 'sealed-handoff-1', 'nonce' => $pending2['wp_nonce']]);
$n = $app->take_notices();
ok('connect return: jti replay rejected and original tokens untouched',
  !empty($n) && $n[0][0] === 'error' && strpos($n[0][1], 'already used') !== false
  && $pl->token_store->read_tokens()['access_token'] === $ACCESS_SECRET
);

// ---------- 5. Connected (OAuth) screen + zero token leakage ----------
[$html, $errs] = $render('connection');
ok('screen connected oauth: renders org, person, health pill ok, actions, zero tokens',
  !$errs
  && strpos($html, 'Living Springs Church (livingsprings)') !== false
  && strpos($html, 'Jonathan Meyer') !== false
  && strpos($html, 'Access renews automatically') !== false
  && strpos($html, 'Test connection') !== false
  && strpos($html, 'Reconnect') !== false
  && strpos($html, 'Disconnect') !== false
  && strpos($html, $ACCESS_SECRET) === false
  && strpos($html, $REFRESH_SECRET) === false,
  implode(' | ', $errs)
);

// ---------- 6. Test connection in OAuth mode (200, 401 -> refresh -> 200, 403) ----------
$GLOBALS['http_log'] = [];
$GLOBALS['pco_mock'] = function ($url) { return ['code' => 200, 'body' => ['data' => []]]; };
$tc = $app->test_connection();
ok('test connection oauth: sends Bearer header and reports connected',
  $tc[0][0] === 'ok' && ($GLOBALS['http_log'][0]['auth'] ?? '') === 'Bearer ' . $ACCESS_SECRET
);

// 401 triggers refresh via broker and succeeds on retry
$NEW_ACCESS = 'pco_at_rotated_222';
$NEW_REFRESH = 'pco_rt_rotated_333';
$pco_tries = 0;
$GLOBALS['http_log'] = [];
$GLOBALS['pco_mock'] = function ($url) use (&$pco_tries) {
  $pco_tries++;
  return $pco_tries === 1 ? ['code' => 401, 'body' => []] : ['code' => 200, 'body' => ['data' => []]];
};
$broker_responder = function ($url, $body) use ($NEW_ACCESS, $NEW_REFRESH) {
  if (strpos($url, '/oauth/pco/refresh') !== false) {
    return [
      'response' => ['code' => 200],
      'headers' => [],
      'body' => json_encode([
        'access_token' => $NEW_ACCESS, 'refresh_token' => $NEW_REFRESH,
        'created_at' => time(), 'expires_in' => 7200, 'scope' => 'groups calendar',
      ]),
    ];
  }
  return ['response' => ['code' => 404], 'headers' => [], 'body' => '{}'];
};
$tc = $app->test_connection();
ok('test connection oauth: 401 refreshes via broker, rotates stored token, and succeeds',
  $tc[0][0] === 'ok' && $pco_tries === 2 && $pl->token_store->read_tokens()['refresh_token'] === $NEW_REFRESH
);

// 403 reports permission error
$GLOBALS['pco_mock'] = function ($url) { return ['code' => 403, 'body' => []]; };
$tc = $app->test_connection();
ok('test connection oauth: 403 reports permission error', $tc[0][0] === 'error' && strpos($tc[0][1], 'HTTP 403') !== false);

// ---------- 7. Needs reconnect state + Runner + Screen ----------
$pl->token_store->set_status(TokenStore::STATUS_NEEDS_RECONNECT, 'invalid_grant');
$GLOBALS['http_log'] = [];
$rep = $pl->runner->run('groups', 'full', false, 'schedule');
ok('runner needs_reconnect: fails safely with message and 0 API calls',
  $rep['status'] === 'error' && $rep['api_calls'] === 0 && strpos($rep['errors'][0] ?? '', 'expired or was removed') !== false && count($GLOBALS['http_log']) === 0
);
[$html, $errs] = $render('connection');
ok('screen needs_reconnect: renders finding and Reconnect button cleanly',
  !$errs && strpos($html, 'Planning Center access has expired or was removed') !== false && strpos($html, 'needs reconnect') !== false && strpos($html, $NEW_ACCESS) === false
);

// ---------- 8. Paused (copied site) state + Runner + Screen + claim_site ----------
$raw_oauth = get_option(TokenStore::OPTION);
$raw_oauth['status'] = TokenStore::STATUS_OK;
$raw_oauth['bound_home'] = 'https://live-church.example.org';
update_option(TokenStore::OPTION, $raw_oauth, false);

$GLOBALS['http_log'] = [];
$broker_log_before = count($broker_log);
$rep = $pl->runner->run('groups', 'full', false, 'schedule');
ok('runner paused_clone: logs skipped message, 0 PCO calls, 0 broker calls',
  $rep['status'] === 'error'
  && strpos($rep['errors'][0] ?? '', 'Skipped: this Planning Center connection belongs to https://live-church.example.org') !== false
  && count($GLOBALS['http_log']) === 0
  && count($broker_log) === $broker_log_before
);

[$html, $errs] = $render('connection');
ok('screen paused_clone: renders copy warning, Connect separately, and Mark live dialog',
  !$errs
  && strpos($html, 'This site is a copy of https://live-church.example.org') !== false
  && strpos($html, 'paused (copied site)') !== false
  && strpos($html, 'Connect this site separately') !== false
  && strpos($html, 'This is the live site (it moved)') !== false
  && strpos($html, 'pco_sync_oauth_claim_site') !== false
  && strpos($html, $NEW_ACCESS) === false
);

[$ov_html, $ov_errs] = $render('overview');
ok('overview paused_clone: shows paused notice cleanly',
  !$ov_errs && strpos($ov_html, 'Sync paused (copied site)') !== false
);

// Mark this site as live (claim_site)
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_claim_site')];
$_REQUEST = $_POST;
$pl->connect->handle_claim_site($admin_id, $_POST, true);
$n = $app->take_notices();
ok('claim_site: rebinds to current home_url without calling broker and restores ok status',
  !empty($n) && $n[0][0] === 'ok'
  && $pl->token_store->check_binding()['ok'] === true
  && $pl->oauth_provider->status()['status'] === TokenStore::STATUS_OK
  && count($broker_log) === $broker_log_before
);

// ---------- 9. Switch to PAT (keeps OAuth tokens) + Connected (PAT) screen ----------
$raw_s = $pl->settings->raw();
$raw_s['app_id'] = 'pat-id-1';
$raw_s['app_secret'] = 'pat-sec-1';
$pl->settings->save($raw_s);

$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_use_pat')];
$_REQUEST = $_POST;
$pl->connect->handle_use_pat($admin_id, $_POST, true);
$app->take_notices();
ok('use_pat: switches auth_mode to pat without deleting OAuth tokens',
  $pl->settings->auth_mode() === 'pat' && $pl->token_store->has_connection()
);
[$html, $errs] = $render('connection');
ok('screen connected pat: shows PAT status, Switch to Connect button, and open PAT details',
  !$errs
  && strpos($html, 'Connected with a Personal Access Token') !== false
  && strpos($html, 'Switch to Connect with Planning Center') !== false
  && strpos($html, '<details open><summary>Advanced: use a Personal Access Token</summary>') !== false
  && strpos($html, 'pat-sec-1') === false
);

// ---------- 10. Disconnect (broker revoke + local clear; also broker-down fallback) ----------
$revoked_token = '';
$broker_responder = function ($url, $body) use (&$revoked_token) {
  if (strpos($url, '/oauth/pco/revoke') !== false) {
    $revoked_token = (string) ($body['refresh_token'] ?? '');
    return ['response' => ['code' => 200], 'headers' => [], 'body' => '{}'];
  }
  return ['response' => ['code' => 404], 'headers' => [], 'body' => '{}'];
};
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_disconnect')];
$_REQUEST = $_POST;
$pl->connect->handle_disconnect($admin_id, $_POST, true);
$n = $app->take_notices();
ok('disconnect: revokes refresh token via broker and clears local store',
  $revoked_token === $NEW_REFRESH && !$pl->token_store->has_connection() && get_option(TokenStore::OPTION, null) === null && !empty($n) && $n[0][0] === 'ok'
);

// Disconnect when broker is unreachable still clears local tokens
$pl->token_store->save_connection(['access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => time() + 3600, 'scope' => 'groups calendar']);
$broker_responder = function () { return new WP_Error('down', 'Broker unreachable'); };
$_POST = ['_wpnonce' => wp_create_nonce('pco_sync_oauth_disconnect')];
$_REQUEST = $_POST;
$pl->connect->handle_disconnect($admin_id, $_POST, true);
$n = $app->take_notices();
ok('disconnect broker down: still clears local tokens and informs admin',
  !$pl->token_store->has_connection() && !empty($n) && strpos($n[0][1], 'remove ArtSpeak Planning Center Sync') !== false
);

// ---------- 11. wp-config.php PAT constants force pat mode ----------
$pl->settings->save(['auth_mode' => 'oauth']);
define('PCO_SYNC_APP_ID', 'const-app-id');
define('PCO_SYNC_SECRET', 'const-app-secret');
ok('constants: PCO_SYNC_APP_ID forces pat mode even when auth_mode=oauth',
  $pl->settings->auth_mode() === 'pat' && $pl->settings->has_credentials()
);
[$html, $errs] = $render('connection');
ok('screen constants pat: shows wp-config.php notice and hides Switch to OAuth',
  !$errs && strpos($html, 'set in wp-config.php') !== false && strpos($html, 'Switch to Connect with Planning Center') === false && strpos($html, 'const-app-secret') === false
);

$pl->token_store->clear(); delete_option(Settings::OPTION); $_POST = []; $_REQUEST = []; $_GET = [];
t_done();
