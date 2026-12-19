<?php
namespace ArtSpeak\PcoSync\Auth;

use ArtSpeak\PcoSync\Admin\App;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Webhook\Manager as WebhookManager;

if (!defined('ABSPATH')) exit;

// Handles the browser-facing OAuth connect, callback return, disconnect, switch-to-PAT, and claim-site actions.
final class ConnectController {
  const PENDING_TTL = 600;
  const JTI_TTL = 600;
  // PCO Webhooks v2 endpoints need no OAuth scope (PCO Authentication guide; confirmed live on lifeatlsc.com).
  const SCOPES = 'groups calendar';

  private $settings;
  private $store;
  private $broker;
  private $notice_fn;
  private $webhooks;

  public function __construct(
    Settings $settings,
    TokenStore $store,
    BrokerClient $broker,
    callable $notice_fn,
    ?WebhookManager $webhooks = null
  ) {
    $this->settings = $settings;
    $this->store = $store;
    $this->broker = $broker;
    $this->notice_fn = $notice_fn;
    $this->webhooks = $webhooks;
  }

  public function hooks(): void {
    add_action('admin_post_pco_sync_oauth_connect', [$this, 'post_connect']);
    add_action('admin_post_pco_sync_oauth_return', [$this, 'post_return']);
    add_action('admin_post_pco_sync_oauth_disconnect', [$this, 'post_disconnect']);
    add_action('admin_post_pco_sync_oauth_use_pat', [$this, 'post_use_pat']);
    add_action('admin_post_pco_sync_oauth_claim_site', [$this, 'post_claim_site']);
  }

  public function post_connect(): void {
    $url = $this->start_connect(get_current_user_id(), wp_unslash($_POST));
    wp_redirect($url);
    exit;
  }

  public function post_return(): void {
    $url = $this->handle_return(get_current_user_id(), wp_unslash($_GET));
    wp_safe_redirect($url);
    exit;
  }

  public function post_disconnect(): void {
    $url = $this->handle_disconnect(get_current_user_id(), wp_unslash($_POST));
    wp_safe_redirect($url);
    exit;
  }

  public function post_use_pat(): void {
    $url = $this->handle_use_pat(get_current_user_id(), wp_unslash($_POST));
    wp_safe_redirect($url);
    exit;
  }

  public function post_claim_site(): void {
    $url = $this->handle_claim_site(get_current_user_id(), wp_unslash($_POST));
    wp_safe_redirect($url);
    exit;
  }

  // Starts the OAuth flow: creates verifier + nonce transient and returns the broker /start URL.
  public function start_connect(int $user_id, array $post, bool $check_nonce = true): string {
    $this->require_admin();
    if ($check_nonce) {
      check_admin_referer('pco_sync_oauth_connect');
    }

    $verifier = BrokerClient::base64url_encode(random_bytes(32));
    $wp_nonce = bin2hex(random_bytes(16));
    $return_url = admin_url('admin-post.php?action=pco_sync_oauth_return');
    $site = home_url();
    $challenge = hash('sha256', $verifier);

    set_transient(self::pending_key($user_id), [
      'handoff_verifier' => $verifier,
      'wp_nonce' => $wp_nonce,
      'return_url' => $return_url,
      'created_at' => time(),
    ], self::PENDING_TTL);

    return $this->broker->start_url([
      'v' => 1,
      'return_url' => $return_url,
      'site' => $site,
      'handoff_challenge' => $challenge,
      'wp_nonce' => $wp_nonce,
      'scopes' => self::SCOPES,
      'iat' => time(),
    ]);
  }

  // Completes the OAuth return: verifies user pending state + nonce, exchanges handoff server-to-server, saves tokens.
  public function handle_return(int $user_id, array $query): string {
    $this->require_admin();
    $pending_key = self::pending_key($user_id);
    $pending = get_transient($pending_key);

    if (!empty($query['oauth_error'])) {
      delete_transient($pending_key);
      $err = sanitize_key((string) $query['oauth_error']);
      if ($err === 'access_denied') {
        $this->notice('error', 'Connection canceled in Planning Center.');
      } elseif ($err === 'expired' || $err === 'handoff_expired') {
        $this->notice('error', 'The connection took too long. Click Connect again.');
      } else {
        $this->notice('error', 'Could not connect to Planning Center. Please try again.');
      }
      return App::url('connection');
    }

    if (!is_array($pending) || empty($pending['handoff_verifier']) || empty($pending['wp_nonce']) || empty($pending['return_url'])) {
      $this->notice('error', 'The connection session expired. Click Connect again.');
      return App::url('connection');
    }

    $returned_nonce = (string) ($query['nonce'] ?? '');
    $handoff = (string) ($query['handoff'] ?? '');
    if ($returned_nonce === '' || !hash_equals((string) $pending['wp_nonce'], $returned_nonce) || $handoff === '') {
      delete_transient($pending_key);
      $this->notice('error', 'Invalid Planning Center connection response. Click Connect again.');
      return App::url('connection');
    }

    $query_jti = sanitize_text_field((string) ($query['jti'] ?? ''));
    if ($query_jti !== '' && $this->is_jti_used($query_jti)) {
      delete_transient($pending_key);
      $this->notice('error', 'This Planning Center connection response was already used. Click Connect again.');
      return App::url('connection');
    }

    $res = $this->broker->exchange($handoff, (string) $pending['handoff_verifier'], (string) $pending['return_url']);
    delete_transient($pending_key);

    if (empty($res['ok']) || !is_array($res['data']) || empty($res['data']['access_token']) || empty($res['data']['refresh_token'])) {
      $err = (string) ($res['error'] ?? '');
      if ($err === 'expired' || $err === 'handoff_expired') {
        $this->notice('error', 'The connection took too long. Click Connect again.');
      } elseif (!empty($res['transport_error'])) {
        $this->notice('error', 'Could not reach the ArtSpeak connection service. Please try again.');
      } else {
        $this->notice('error', 'Could not complete the Planning Center connection. Please try again.');
      }
      return App::url('connection');
    }

    $data = $res['data'];
    $jti = sanitize_text_field((string) ($data['jti'] ?? $query_jti));
    if ($jti !== '') {
      if ($this->is_jti_used($jti)) {
        $this->notice('error', 'This Planning Center connection response was already used. Click Connect again.');
        return App::url('connection');
      }
      $this->mark_jti_used($jti);
    }

    $created_at = isset($data['created_at']) ? (int) $data['created_at'] : time();
    $expires_in = isset($data['expires_in']) ? (int) $data['expires_in'] : 7200;
    $org = is_array($data['org'] ?? null) ? $data['org'] : [];
    $person = is_array($data['person'] ?? null) ? $data['person'] : [];
    $connected_by = trim(((string) ($person['first_name'] ?? '')) . ' ' . ((string) ($person['last_name'] ?? '')));

    $this->store->save_connection([
      'access_token' => (string) $data['access_token'],
      'refresh_token' => (string) $data['refresh_token'],
      'expires_at' => $created_at + $expires_in,
      'scope' => (string) ($data['scope'] ?? self::SCOPES),
    ], [
      'org_name' => (string) ($org['name'] ?? ''),
      'org_subdomain' => (string) ($org['subdomain'] ?? ''),
      'connected_by' => $connected_by,
      'connected_at' => gmdate('c'),
    ]);

    // Switch auth_mode to oauth (unless wp-config PAT constants force pat).
    $raw = $this->settings->raw();
    $raw['auth_mode'] = 'oauth';
    $this->settings->save($raw);

    $org_name = trim((string) ($org['name'] ?? ''));
    $this->notice('ok', $org_name !== '' ? "Connected to Planning Center ({$org_name})." : 'Connected to Planning Center.');
    return App::url('connection');
  }

  // Revokes refresh token through the broker (best effort) and removes local OAuth tokens.
  public function handle_disconnect(int $user_id, array $post, bool $check_nonce = true): string {
    $this->require_admin();
    if ($check_nonce) {
      check_admin_referer('pco_sync_oauth_disconnect');
    }

    if ($this->webhooks) {
      $this->webhooks->disable(true);
    }

    $tokens = $this->store->read_tokens();
    $revoked_remotely = true;
    if ($tokens && ($tokens['refresh_token'] ?? '') !== '') {
      $res = $this->broker->revoke((string) $tokens['refresh_token']);
      $revoked_remotely = !empty($res['ok']);
    }

    $this->store->clear();

    $raw = $this->settings->raw();
    if ($this->settings->has_pat_credentials()) {
      $raw['auth_mode'] = 'pat';
    } else {
      unset($raw['auth_mode']);
    }
    $this->settings->save($raw);

    if ($revoked_remotely) {
      $this->notice('ok', 'Disconnected from Planning Center. Imported posts were left alone.');
    } else {
      $this->notice('ok', 'Disconnected from this site. Could not reach the connection service to revoke remotely; you can also remove ArtSpeak Planning Center Sync in your Planning Center account.');
    }
    return App::url('connection');
  }

  // Switches back to Personal Access Token mode without deleting stored OAuth tokens.
  public function handle_use_pat(int $user_id, array $post, bool $check_nonce = true): string {
    $this->require_admin();
    if ($check_nonce) {
      check_admin_referer('pco_sync_oauth_use_pat');
    }

    $raw = $this->settings->raw();
    $raw['auth_mode'] = 'pat';
    $this->settings->save($raw);

    $this->notice('ok', 'Switched to Personal Access Token mode.');
    return App::url('connection');
  }

  // Rebinds a paused connection to this site's current home_url() and environment without refreshing first.
  public function handle_claim_site(int $user_id, array $post, bool $check_nonce = true): string {
    $this->require_admin();
    if ($check_nonce) {
      check_admin_referer('pco_sync_oauth_claim_site');
    }

    if ($this->store->claim_site()) {
      $this->notice('ok', 'This site is now marked as the active Planning Center connection.');
    } else {
      $this->notice('error', 'No Planning Center OAuth connection found to rebind.');
    }
    return App::url('connection');
  }

  public static function pending_key(int $user_id): string {
    return 'pco_sync_oauth_pending_' . $user_id;
  }

  private function is_jti_used(string $jti): bool {
    return (bool) get_transient('pco_sync_oauth_jti_' . md5($jti));
  }

  private function mark_jti_used(string $jti): void {
    set_transient('pco_sync_oauth_jti_' . md5($jti), 1, self::JTI_TTL);
  }

  private function notice(string $type, string $text): void {
    call_user_func($this->notice_fn, $type, $text);
  }

  private function require_admin(): void {
    if (!current_user_can(App::CAP)) {
      wp_die(esc_html__('Sorry, you are not allowed to manage Planning Center sync.'), 403);
    }
  }
}
