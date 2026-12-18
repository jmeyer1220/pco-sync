<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// Stores encrypted OAuth tokens and non-secret connection metadata in pco_sync_oauth (autoload = no).
// Keeps a separate fingerprint option (pco_sync_oauth_fp) and site/environment binding to pause cloned sites.
final class TokenStore {
  const OPTION = 'pco_sync_oauth';
  const FP_OPTION = 'pco_sync_oauth_fp';

  const STATUS_OK = 'ok';
  const STATUS_NEEDS_RECONNECT = 'needs_reconnect';
  const STATUS_REVOKED = 'revoked';
  const STATUS_PAUSED_CLONE = 'paused_clone';
  const STATUS_BROKER_UNREACHABLE = 'broker_unreachable';

  private $crypto;
  private $home_url_fn;
  private $env_type_fn;
  private $pause_const_fn;

  public function __construct(
    Crypto $crypto,
    ?callable $home_url_fn = null,
    ?callable $env_type_fn = null,
    ?callable $pause_const_fn = null
  ) {
    $this->crypto = $crypto;
    $this->home_url_fn = $home_url_fn ?: function (): string {
      return function_exists('home_url') ? (string) home_url() : '';
    };
    $this->env_type_fn = $env_type_fn ?: function (): string {
      return function_exists('wp_get_environment_type') ? (string) wp_get_environment_type() : 'production';
    };
    $this->pause_const_fn = $pause_const_fn ?: function (): bool {
      return defined('PCO_SYNC_OAUTH_PAUSE') && (bool) constant('PCO_SYNC_OAUTH_PAUSE');
    };
  }

  public static function normalize_home(string $url): string {
    $url = trim($url);
    if ($url === '') {
      return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
      return rtrim(strtolower($url), '/');
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    $host = strtolower((string) $parts['host']);
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
    return $scheme . '://' . $host . $port . $path;
  }

  public function current_home(): string {
    return self::normalize_home((string) call_user_func($this->home_url_fn));
  }

  public function current_env(): string {
    $env = strtolower(trim((string) call_user_func($this->env_type_fn)));
    return $env !== '' ? $env : 'production';
  }

  public function read_raw(): ?array {
    $raw = get_option(self::OPTION, null);
    return is_array($raw) ? $raw : null;
  }

  public function read_tokens(): ?array {
    $raw = $this->read_raw();
    if (!$raw || empty($raw['enc']) || !is_string($raw['enc'])) {
      return null;
    }
    $tokens = $this->crypto->decrypt($raw['enc']);
    if (!is_array($tokens)) {
      return null;
    }
    return [
      'access_token' => (string) ($tokens['access_token'] ?? ''),
      'refresh_token' => (string) ($tokens['refresh_token'] ?? ''),
      'expires_at' => (int) ($tokens['expires_at'] ?? 0),
      'scope' => (string) ($tokens['scope'] ?? ''),
    ];
  }

  // Saves a brand-new OAuth connection and binds it to the current site URL and environment.
  public function save_connection(array $tokens, array $meta = []): bool {
    $now = gmdate('c');
    $fp = bin2hex(random_bytes(32));
    $home = $this->current_home();
    $env = $this->current_env();

    $payload = [
      'access_token' => (string) ($tokens['access_token'] ?? ''),
      'refresh_token' => (string) ($tokens['refresh_token'] ?? ''),
      'expires_at' => (int) ($tokens['expires_at'] ?? 0),
      'scope' => (string) ($tokens['scope'] ?? ''),
    ];

    $record = [
      'v' => 1,
      'enc' => $this->crypto->encrypt($payload),
      'org_name' => sanitize_text_field((string) ($meta['org_name'] ?? '')),
      'org_subdomain' => sanitize_text_field((string) ($meta['org_subdomain'] ?? '')),
      'connected_by' => sanitize_text_field((string) ($meta['connected_by'] ?? '')),
      'connected_at' => (string) ($meta['connected_at'] ?? $now),
      'refreshed_at' => $now,
      'expires_at' => $payload['expires_at'],
      'scope' => sanitize_text_field($payload['scope']),
      'bound_home' => $home,
      'bound_env' => $env,
      'allow_non_production' => $env !== 'production',
      'bound_fingerprint' => $fp,
      'status' => self::STATUS_OK,
      'last_error' => null,
    ];

    $this->write_non_autoload(self::FP_OPTION, $fp);
    return $this->write_non_autoload(self::OPTION, $record);
  }

  // Replaces the encrypted token pair after a refresh while preserving binding and org metadata.
  public function update_tokens(array $tokens): bool {
    $raw = $this->read_raw();
    if (!$raw) {
      return false;
    }

    $old = $this->read_tokens();
    if ($old && ($old['refresh_token'] ?? '') !== '') {
      $raw['prev_refresh_enc'] = $this->crypto->encrypt([
        'refresh_token' => (string) $old['refresh_token'],
        'replaced_at' => gmdate('c'),
      ]);
    }

    $payload = [
      'access_token' => (string) ($tokens['access_token'] ?? ''),
      'refresh_token' => (string) ($tokens['refresh_token'] ?? ''),
      'expires_at' => (int) ($tokens['expires_at'] ?? 0),
      'scope' => (string) ($tokens['scope'] ?? ($raw['scope'] ?? '')),
    ];

    $raw['enc'] = $this->crypto->encrypt($payload);
    $raw['refreshed_at'] = gmdate('c');
    $raw['expires_at'] = $payload['expires_at'];
    $raw['scope'] = sanitize_text_field($payload['scope']);
    $raw['status'] = self::STATUS_OK;
    $raw['last_error'] = null;

    return $this->write_non_autoload(self::OPTION, $raw);
  }

  public function set_status(string $status, string $error_code = ''): bool {
    $raw = $this->read_raw();
    if (!$raw) {
      return false;
    }
    $raw['status'] = $status;
    $raw['last_error'] = $error_code !== '' ? ['code' => sanitize_key($error_code), 'at' => gmdate('c')] : null;
    return $this->write_non_autoload(self::OPTION, $raw);
  }

  // Rebinds an existing connection to this site's current home_url() and environment (after a domain move).
  public function claim_site(): bool {
    $raw = $this->read_raw();
    if (!$raw) {
      return false;
    }
    $fp = bin2hex(random_bytes(32));
    $env = $this->current_env();
    $raw['bound_home'] = $this->current_home();
    $raw['bound_env'] = $env;
    $raw['allow_non_production'] = $env !== 'production';
    $raw['bound_fingerprint'] = $fp;
    if (($raw['status'] ?? '') === self::STATUS_PAUSED_CLONE) {
      $raw['status'] = self::STATUS_OK;
      $raw['last_error'] = null;
    }
    $this->write_non_autoload(self::FP_OPTION, $fp);
    return $this->write_non_autoload(self::OPTION, $raw);
  }

  // Verifies that this site matches the bound URL, environment, fingerprint, and pause constant.
  public function check_binding(): array {
    $raw = $this->read_raw();
    $current_home = $this->current_home();
    $current_env = $this->current_env();
    $bound_home = is_array($raw) ? self::normalize_home((string) ($raw['bound_home'] ?? '')) : '';

    if ((bool) call_user_func($this->pause_const_fn)) {
      return [
        'ok' => false,
        'reason' => 'constant',
        'bound_home' => $bound_home,
        'current_home' => $current_home,
        'env' => $current_env,
      ];
    }

    if (!$raw) {
      return [
        'ok' => false,
        'reason' => 'missing',
        'bound_home' => '',
        'current_home' => $current_home,
        'env' => $current_env,
      ];
    }

    if ($bound_home !== '' && $current_home !== '' && $bound_home !== $current_home) {
      return [
        'ok' => false,
        'reason' => 'home_mismatch',
        'bound_home' => $bound_home,
        'current_home' => $current_home,
        'env' => $current_env,
      ];
    }

    $stored_fp = (string) ($raw['bound_fingerprint'] ?? '');
    $option_fp = (string) get_option(self::FP_OPTION, '');
    if ($stored_fp === '' || $option_fp === '' || !hash_equals($stored_fp, $option_fp)) {
      return [
        'ok' => false,
        'reason' => 'fingerprint_mismatch',
        'bound_home' => $bound_home,
        'current_home' => $current_home,
        'env' => $current_env,
      ];
    }

    if ($current_env !== 'production') {
      $allowed = !empty($raw['allow_non_production']) && ((string) ($raw['bound_env'] ?? 'production')) === $current_env;
      if (!$allowed) {
        return [
          'ok' => false,
          'reason' => 'non_production',
          'bound_home' => $bound_home,
          'current_home' => $current_home,
          'env' => $current_env,
        ];
      }
    }

    return [
      'ok' => true,
      'reason' => '',
      'bound_home' => $bound_home,
      'current_home' => $current_home,
      'env' => $current_env,
    ];
  }

  public function clear(): void {
    delete_option(self::OPTION);
    delete_option(self::FP_OPTION);
  }

  // True when stored tokens decrypt, contain a refresh token, and the connection is not revoked.
  public function has_connection(): bool {
    $raw = $this->read_raw();
    if (!$raw || ($raw['status'] ?? '') === self::STATUS_REVOKED) {
      return false;
    }
    $tokens = $this->read_tokens();
    return is_array($tokens) && ($tokens['refresh_token'] ?? '') !== '';
  }

  // Non-secret metadata only; never includes access_token, refresh_token, enc, or bound_fingerprint.
  public function meta(): array {
    $raw = $this->read_raw();
    if (!$raw) {
      return [];
    }
    return [
      'org_name' => (string) ($raw['org_name'] ?? ''),
      'org_subdomain' => (string) ($raw['org_subdomain'] ?? ''),
      'connected_by' => (string) ($raw['connected_by'] ?? ''),
      'connected_at' => (string) ($raw['connected_at'] ?? ''),
      'refreshed_at' => (string) ($raw['refreshed_at'] ?? ''),
      'expires_at' => (int) ($raw['expires_at'] ?? 0),
      'scope' => (string) ($raw['scope'] ?? ''),
      'bound_home' => (string) ($raw['bound_home'] ?? ''),
      'bound_env' => (string) ($raw['bound_env'] ?? 'production'),
      'status' => (string) ($raw['status'] ?? self::STATUS_OK),
      'last_error' => is_array($raw['last_error'] ?? null) ? $raw['last_error'] : null,
    ];
  }

  private function write_non_autoload(string $option, $value): bool {
    // Delete-free update with autoload = false. If option doesn't exist yet, add_option sets autoload = no.
    if (get_option($option, null) === null) {
      if (function_exists('add_option') && add_option($option, $value, '', 'no')) {
        return true;
      }
    }
    return (bool) update_option($option, $value, false);
  }
}
