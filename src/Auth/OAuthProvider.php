<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// OAuth 2.0 Bearer authentication with proactive refresh, 401 retry, refresh mutex, and clone guardrail.
final class OAuthProvider implements Provider {
  const REFRESH_MARGIN = 300;

  private $store;
  private $broker;
  private $lock;
  private $clock;
  private $last_access_token = '';

  public function __construct(
    TokenStore $store,
    BrokerClient $broker,
    RefreshLock $lock,
    ?callable $clock = null
  ) {
    $this->store = $store;
    $this->broker = $broker;
    $this->lock = $lock;
    $this->clock = $clock ?: function (): int { return time(); };
  }

  public function mode(): string {
    return 'oauth';
  }

  public function is_connected(): bool {
    return $this->store->has_connection();
  }

  public function status(): array {
    $raw = $this->store->read_raw();
    if (!$raw) {
      return [
        'mode' => 'oauth',
        'connected' => false,
        'status' => 'disconnected',
        'error_message' => 'Not connected to Planning Center.',
      ];
    }

    $meta = $this->store->meta();
    $binding = $this->store->check_binding();
    $effective_status = (string) ($meta['status'] ?? TokenStore::STATUS_OK);
    $pause_reason = '';

    if (!$binding['ok'] && $effective_status !== TokenStore::STATUS_REVOKED) {
      $effective_status = TokenStore::STATUS_PAUSED_CLONE;
      $pause_reason = (string) $binding['reason'];
    } elseif ($effective_status !== TokenStore::STATUS_REVOKED && $this->store->read_tokens() === null) {
      $effective_status = TokenStore::STATUS_NEEDS_RECONNECT;
    }

    $error_message = '';
    if ($effective_status === TokenStore::STATUS_PAUSED_CLONE) {
      $bound = $meta['bound_home'] !== '' ? $meta['bound_home'] : 'another site';
      $error_message = 'Skipped: this Planning Center connection belongs to ' . $bound . '.';
    } elseif ($effective_status === TokenStore::STATUS_NEEDS_RECONNECT) {
      $error_message = 'Planning Center access has expired or was removed. Reconnect to resume syncing.';
    } elseif ($effective_status === TokenStore::STATUS_BROKER_UNREACHABLE) {
      $error_message = 'Could not reach the ArtSpeak connection service.';
    } elseif ($effective_status === TokenStore::STATUS_REVOKED) {
      $error_message = 'Not connected to Planning Center.';
    }

    return [
      'mode' => 'oauth',
      'connected' => $this->is_connected(),
      'status' => $effective_status,
      'pause_reason' => $pause_reason,
      'org_name' => $meta['org_name'],
      'org_subdomain' => $meta['org_subdomain'],
      'connected_by' => $meta['connected_by'],
      'connected_at' => $meta['connected_at'],
      'refreshed_at' => $meta['refreshed_at'],
      'expires_at' => $meta['expires_at'],
      'scope' => $meta['scope'],
      'bound_home' => $meta['bound_home'],
      'last_error' => $meta['last_error'],
      'error_message' => $error_message,
    ];
  }

  public function authorization_header(): ?string {
    $raw = $this->store->read_raw();
    if (!$raw) {
      return null;
    }

    $binding = $this->store->check_binding();
    if (!$binding['ok']) {
      if (($raw['status'] ?? '') !== TokenStore::STATUS_PAUSED_CLONE) {
        $this->store->set_status(TokenStore::STATUS_PAUSED_CLONE, (string) $binding['reason']);
      }
      return null;
    }

    $stored_status = (string) ($raw['status'] ?? TokenStore::STATUS_OK);
    if (in_array($stored_status, [TokenStore::STATUS_NEEDS_RECONNECT, TokenStore::STATUS_REVOKED], true)) {
      return null;
    }

    $tokens = $this->store->read_tokens();
    if (!$tokens || ($tokens['access_token'] ?? '') === '') {
      $this->store->set_status(TokenStore::STATUS_NEEDS_RECONNECT, 'decrypt_failed');
      return null;
    }

    $now = (int) call_user_func($this->clock);
    if (($tokens['expires_at'] ?? 0) - $now >= self::REFRESH_MARGIN) {
      $this->last_access_token = (string) $tokens['access_token'];
      return 'Bearer ' . $this->last_access_token;
    }

    $refreshed = $this->refresh_tokens(false);
    if (!$refreshed || ($refreshed['access_token'] ?? '') === '') {
      return null;
    }
    $this->last_access_token = (string) $refreshed['access_token'];
    return 'Bearer ' . $this->last_access_token;
  }

  public function refresh_on_unauthorized(): bool {
    $raw = $this->store->read_raw();
    if (!$raw) {
      return false;
    }
    $binding = $this->store->check_binding();
    if (!$binding['ok']) {
      $this->store->set_status(TokenStore::STATUS_PAUSED_CLONE, (string) $binding['reason']);
      return false;
    }
    $refreshed = $this->refresh_tokens(true, $this->last_access_token);
    if ($refreshed && ($refreshed['access_token'] ?? '') !== '') {
      $this->last_access_token = (string) $refreshed['access_token'];
      return true;
    }
    return false;
  }

  // Serialized token refresh with double-checked re-read after acquiring RefreshLock.
  // Saves the new rotating token pair to TokenStore before returning.
  public function refresh_tokens(bool $force = false, string $failed_access_token = ''): ?array {
    $binding = $this->store->check_binding();
    if (!$binding['ok']) {
      $this->store->set_status(TokenStore::STATUS_PAUSED_CLONE, (string) $binding['reason']);
      return null;
    }

    $before = $this->store->read_tokens();
    if (!$before || ($before['refresh_token'] ?? '') === '') {
      $this->store->set_status(TokenStore::STATUS_NEEDS_RECONNECT, 'missing_refresh_token');
      return null;
    }
    $before_access = $failed_access_token !== '' ? $failed_access_token : (string) ($before['access_token'] ?? '');

    if ($this->lock->acquire()) {
      try {
        // Re-read after acquiring lock in case another process already rotated the token pair.
        $current = $this->store->read_tokens();
        if (!$current || ($current['refresh_token'] ?? '') === '') {
          $this->store->set_status(TokenStore::STATUS_NEEDS_RECONNECT, 'missing_refresh_token');
          return null;
        }
        $now = (int) call_user_func($this->clock);
        if (!$force && (($current['expires_at'] ?? 0) - $now >= self::REFRESH_MARGIN)) {
          return $current;
        }
        if ($before_access !== '' && ($current['access_token'] ?? '') !== $before_access) {
          return $current;
        }

        $res = $this->broker->refresh((string) $current['refresh_token']);
        if (!empty($res['ok']) && is_array($res['data']) && !empty($res['data']['access_token']) && !empty($res['data']['refresh_token'])) {
          $d = $res['data'];
          $created = isset($d['created_at']) ? (int) $d['created_at'] : $now;
          $expires_in = isset($d['expires_in']) ? (int) $d['expires_in'] : 7200;
          $next = [
            'access_token' => (string) $d['access_token'],
            'refresh_token' => (string) $d['refresh_token'],
            'expires_at' => $created + $expires_in,
            'scope' => (string) ($d['scope'] ?? ($current['scope'] ?? '')),
          ];
          $this->store->update_tokens($next);
          return $next;
        }

        $err = (string) ($res['error'] ?? '');
        $code = (int) ($res['code'] ?? 0);
        if ($err === 'invalid_grant' || $code === 400 || $code === 401) {
          $this->store->set_status(TokenStore::STATUS_NEEDS_RECONNECT, $err !== '' ? $err : 'invalid_grant');
        } else {
          $this->store->set_status(TokenStore::STATUS_BROKER_UNREACHABLE, $err !== '' ? $err : 'broker_error');
        }
        return null;
      } finally {
        $this->lock->release();
      }
    }

    // Another process holds the refresh lock; wait briefly and re-read the store.
    $this->lock->wait_for_release();
    $after = $this->store->read_tokens();
    if (!$after || ($after['access_token'] ?? '') === '') {
      return null;
    }
    $now = (int) call_user_func($this->clock);
    if (($after['access_token'] ?? '') !== $before_access || (!$force && (($after['expires_at'] ?? 0) - $now >= self::REFRESH_MARGIN))) {
      return $after;
    }
    return null;
  }
}
