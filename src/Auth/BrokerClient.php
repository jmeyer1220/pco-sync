<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// Server-to-server HTTP client for the stateless ArtSpeak OAuth broker.
// Holds no client_secret; ships only the broker base URL (overridable by constant or filter).
final class BrokerClient {
  const DEFAULT_BASE = 'https://connect.artspeakcreative.com';
  const TIMEOUT = 20;

  private $transport;
  private $base_override;

  // $transport: fn(string $url, array $args) => array|WP_Error, shaped like wp_remote_post.
  public function __construct(?callable $transport = null, string $base_override = '') {
    $this->transport = $transport ?: function (string $url, array $args) {
      return wp_remote_post($url, $args);
    };
    $this->base_override = $base_override;
  }

  public function base_url(): string {
    if ($this->base_override !== '') {
      $url = $this->base_override;
    } elseif (defined('PCO_SYNC_BROKER_URL') && (string) constant('PCO_SYNC_BROKER_URL') !== '') {
      $url = (string) constant('PCO_SYNC_BROKER_URL');
    } elseif (defined('PCO_SYNC_OAUTH_BROKER') && (string) constant('PCO_SYNC_OAUTH_BROKER') !== '') {
      $url = (string) constant('PCO_SYNC_OAUTH_BROKER');
    } else {
      $url = self::DEFAULT_BASE;
    }
    if (function_exists('apply_filters')) {
      $url = (string) apply_filters('pco_sync_broker_url', $url);
    }
    return rtrim($url, '/');
  }

  public function start_url(array $request): string {
    $json = wp_json_encode($request);
    return $this->base_url() . '/oauth/pco/start?req=' . self::base64url_encode((string) $json);
  }

  public function exchange(string $handoff, string $handoff_verifier, string $return_url): array {
    return $this->post('/oauth/pco/exchange', [
      'handoff' => $handoff,
      'handoff_verifier' => $handoff_verifier,
      'return_url' => $return_url,
    ]);
  }

  public function refresh(string $refresh_token): array {
    return $this->post('/oauth/pco/refresh', [
      'refresh_token' => $refresh_token,
    ]);
  }

  public function revoke(string $refresh_token): array {
    return $this->post('/oauth/pco/revoke', [
      'refresh_token' => $refresh_token,
      'token_type_hint' => 'refresh_token',
    ]);
  }

  public static function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

  private function post(string $path, array $body): array {
    $url = $this->base_url() . $path;
    $raw = call_user_func($this->transport, $url, [
      'timeout' => self::TIMEOUT,
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
      ],
      'body' => wp_json_encode($body),
    ]);

    if (is_wp_error($raw)) {
      return [
        'ok' => false,
        'code' => 0,
        'error' => 'transport_error',
        'transport_error' => true,
        'data' => null,
      ];
    }

    $code = (int) wp_remote_retrieve_response_code($raw);
    $decoded = json_decode((string) wp_remote_retrieve_body($raw), true);
    $data = is_array($decoded) ? $decoded : null;

    if ($code >= 200 && $code < 300) {
      return [
        'ok' => true,
        'code' => $code,
        'error' => '',
        'transport_error' => false,
        'data' => $data,
      ];
    }

    $err = '';
    if (is_array($data)) {
      $err = (string) ($data['error'] ?? ($data['code'] ?? ''));
    }
    if ($err === '') {
      $err = 'http_' . $code;
    }
    return [
      'ok' => false,
      'code' => $code,
      'error' => sanitize_key($err),
      'transport_error' => false,
      'data' => null,
    ];
  }
}
