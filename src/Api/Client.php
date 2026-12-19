<?php
namespace ArtSpeak\PcoSync\Api;

use ArtSpeak\PcoSync\Auth\PatProvider;
use ArtSpeak\PcoSync\Auth\Provider;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Planning Center HTTP client: auth from Provider, optional X-PCO-API-Version pin, rate-limit aware.
// PCO documents 100 requests / 20 s per user but says never to hard-code it, so pacing reads the
// X-PCO-API-Request-Rate-Count / -Limit headers and a 429 waits Retry-After before retrying.
final class Client {
  const BASE = 'https://api.planningcenteronline.com';
  const MAX_RETRIES = 5;
  const SLOWDOWN_AT = 0.8;
  const MAX_WAIT = 60;

  private $settings;
  private $transport;
  private $sleeper;
  private $provider;
  private $calls = 0;

  // $transport: fn(string $url, array $args) => array|WP_Error, shaped like wp_remote_request. $sleeper: fn(int $seconds).
  public function __construct(Settings $settings, ?callable $transport = null, ?callable $sleeper = null, ?Provider $provider = null) {
    $this->settings = $settings;
    $this->transport = $transport ?: function ($url, $args) { return wp_remote_request($url, $args); };
    $this->sleeper = $sleeper ?: function ($seconds) { sleep((int) $seconds); };
    $this->provider = $provider ?: new PatProvider($settings);
  }

  public function provider(): Provider {
    return $this->provider;
  }

  // Requests made through this client (retries included).
  public function calls(): int {
    return $this->calls;
  }

  public function auth_header(): string {
    return (string) ($this->provider->authorization_header() ?? '');
  }

  public function get(string $url): Response {
    return $this->request('GET', $url);
  }

  public function post(string $url, ?array $body = null): Response {
    return $this->request('POST', $url, $body);
  }

  public function patch(string $url, array $body): Response {
    return $this->request('PATCH', $url, $body);
  }

  public function delete(string $url): Response {
    return $this->request('DELETE', $url);
  }

  public function request(string $method, string $url, ?array $body = null): Response {
    $auth = $this->provider->authorization_header();
    if ($auth === null) {
      $status = $this->provider->status();
      $msg = (string) ($status['error_message'] ?? 'Missing Planning Center authorization.');
      return new Response(0, null, $msg);
    }
    $headers = ['Authorization' => $auth];
    $version = $this->settings->api_version(self::app_of($url));
    if ($version !== '') {
      $headers['X-PCO-API-Version'] = $version;
    }
    $encoded_body = null;
    if ($body !== null) {
      $headers['Content-Type'] = 'application/json';
      $encoded_body = wp_json_encode($body);
    }

    $retried_auth = false;
    for ($attempt = 0; ; $attempt++) {
      $this->calls++;
      $args = ['method' => strtoupper($method), 'headers' => $headers];
      if ($encoded_body !== null) {
        $args['body'] = $encoded_body;
      }
      $raw = call_user_func($this->transport, $url, $args);
      if (is_wp_error($raw)) {
        return new Response(0, null, $raw->get_error_message());
      }

      $code = (int) wp_remote_retrieve_response_code($raw);
      if ($code === 401 && !$retried_auth && $this->provider->refresh_on_unauthorized()) {
        $retried_auth = true;
        $next_auth = $this->provider->authorization_header();
        if ($next_auth !== null) {
          $headers['Authorization'] = $next_auth;
          continue;
        }
      }
      if ($code === 429 && $attempt < self::MAX_RETRIES) {
        $wait = (int) self::header($raw, 'retry-after');
        call_user_func($this->sleeper, min(self::MAX_WAIT, max(1, $wait)));
        continue;
      }

      $limit = (int) self::header($raw, 'x-pco-api-request-rate-limit');
      $count = (int) self::header($raw, 'x-pco-api-request-rate-count');
      if ($limit > 0 && $count >= $limit * self::SLOWDOWN_AT) {
        call_user_func($this->sleeper, 1);
      }

      $raw_body = (string) wp_remote_retrieve_body($raw);
      $data = $raw_body !== '' ? json_decode($raw_body, true) : null;
      return new Response($code, is_array($data) ? $data : null);
    }
  }

  // Every item behind $url following links.next, or null if any page failed or the page cap was hit
  // (a partial list must never be used for cleanup).
  public function all_by_links(string $url, int $per_page = 100, int $max_pages = 500): ?array {
    $pages = $this->pages_by_links($url, $per_page, $max_pages);
    if ($pages === null) {
      return null;
    }
    $items = [];
    foreach ($pages as $page) {
      foreach ($page['data'] as $item) {
        $items[] = $item;
      }
    }
    return $items;
  }

  // Every page (whole JSON:API document, so "included" is kept), or null on any failure / page cap.
  public function pages_by_links(string $url, int $per_page = 100, int $max_pages = 500): ?array {
    $pages = [];
    $url .= (strpos($url, '?') === false ? '?' : '&') . 'per_page=' . $per_page;
    for ($page = 1; $url && $page <= $max_pages; $page++) {
      $res = $this->get($url);
      if (!$res->ok() || !is_array($res->data) || !isset($res->data['data']) || !is_array($res->data['data'])) {
        return null;
      }
      $pages[] = $res->data;
      $url = !empty($res->data['links']['next']) ? (string) $res->data['links']['next'] : '';
    }
    return $url ? null : $pages;
  }

  // Offset paging as 1.x did it: calls $on_page(array $data) per page until a short page, an error, or no data.
  // Returns false when a page failed (transport error or non-200), true otherwise.
  public function each_page_by_offset(string $endpoint, callable $on_page, int $per_page = 100): bool {
    $offset = 0;
    while (true) {
      $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . 'offset=' . $offset . '&per_page=' . $per_page;
      $res = $this->get($url);
      if ($res->is_transport_error()) {
        error_log('Planning Center Importer: Error fetching data from API - ' . $res->error);
        return false;
      }
      if ($res->code !== 200) {
        error_log("Planning Center Importer: Unexpected HTTP status {$res->code} from {$endpoint}. Stopping.");
        return false;
      }
      if (empty($res->data) || !isset($res->data['data'])) {
        error_log('Planning Center Importer: No data found or invalid response format.');
        return true;
      }
      $on_page($res->data);
      if (count($res->data['data']) != $per_page) {
        return true;
      }
      $offset += $per_page;
    }
  }

  // 'groups', 'calendar', ... from https://api.planningcenteronline.com/{app}/v2/...
  public static function app_of(string $url): string {
    $path = (string) parse_url($url, PHP_URL_PATH);
    $parts = explode('/', trim($path, '/'));
    return $parts[0] ?? '';
  }

  // Case-insensitive header read that works for arrays and Requests' header dictionary.
  private static function header($raw, string $name): string {
    $value = function_exists('wp_remote_retrieve_header') ? wp_remote_retrieve_header($raw, $name) : '';
    if (($value === '' || $value === null) && isset($raw['headers']) && is_array($raw['headers'])) {
      foreach ($raw['headers'] as $key => $v) {
        if (strtolower((string) $key) === $name) {
          $value = $v;
        }
      }
    }
    return is_array($value) ? (string) end($value) : (string) $value;
  }
}
