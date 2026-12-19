<?php
namespace ArtSpeak\PcoSync\Webhook;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Manages Planning Center Webhooks v2 subscriptions for this site.
// Stores each subscription's authenticity_secret in non-autoloaded option pco_sync_webhooks, keyed by subscription ID.
// Never logs or renders secrets. Refuses remote changes when a staging/clone site URL mismatches the connected site.
final class Manager {
  const OPTION = 'pco_sync_webhooks';
  const SUBSCRIPTIONS_URL = Client::BASE . '/webhooks/v2/webhook_subscriptions';

  // Only the events Controller::handle() acts on and PCO supports.
  // PCO Calendar has no event.* or event_instance.* webhooks (only event_request.*), so Events rely on hourly quick sync.
  const TARGET_EVENTS = [
    'groups.v2.events.group.created',
    'groups.v2.events.group.updated',
    'groups.v2.events.group.destroyed',
  ];

  private $settings;
  private $client;
  private $token_store;
  private $url_fn;

  public function __construct(Settings $settings, Client $client, TokenStore $token_store, ?callable $url_fn = null) {
    $this->settings = $settings;
    $this->client = $client;
    $this->token_store = $token_store;
    $this->url_fn = $url_fn ?: function () {
      return rest_url('planning-center/v1/webhook');
    };
  }

  public static function read_stored(): array {
    $raw = get_option(self::OPTION, []);
    if (!is_array($raw)) {
      return [];
    }
    $out = [];
    foreach ($raw as $id => $row) {
      if (!is_array($row)) {
        continue;
      }
      $sid = trim((string) ($row['id'] ?? $id));
      $name = trim((string) ($row['name'] ?? ''));
      if ($sid === '' || $name === '') {
        continue;
      }
      $out[$sid] = [
        'id' => $sid,
        'name' => $name,
        'url' => trim((string) ($row['url'] ?? '')),
        'active' => !empty($row['active']),
        'secret' => trim((string) ($row['secret'] ?? '')),
        'created_at' => (string) ($row['created_at'] ?? ''),
      ];
    }
    return $out;
  }

  // All non-empty authenticity secrets from active managed subscriptions.
  public static function stored_secrets(): array {
    $secrets = [];
    foreach (self::read_stored() as $sub) {
      if ($sub['active'] && $sub['secret'] !== '') {
        $secrets[] = $sub['secret'];
      }
    }
    return array_values(array_unique($secrets));
  }

  public static function has_active_stored(): bool {
    return count(self::stored_secrets()) > 0;
  }

  public function subscriptions(): array {
    return self::read_stored();
  }

  // Safe for UI / CLI / status output: never includes authenticity_secret.
  public function public_subscriptions(): array {
    $out = [];
    foreach ($this->subscriptions() as $id => $sub) {
      $out[$id] = [
        'id' => $sub['id'],
        'name' => $sub['name'],
        'url' => $sub['url'],
        'active' => $sub['active'],
        'created_at' => $sub['created_at'],
        'has_secret' => $sub['secret'] !== '',
      ];
    }
    return $out;
  }

  public function secrets(): array {
    return self::stored_secrets();
  }

  public function has_active(): bool {
    return self::has_active_stored();
  }

  public function endpoint_url(): string {
    return trim((string) call_user_func($this->url_fn));
  }

  // True when OAuth is active and the granted scope string includes 'webhooks'.
  public function oauth_has_webhooks_scope(): bool {
    if ($this->settings->auth_mode() !== 'oauth') {
      return true;
    }
    $meta = $this->token_store->meta();
    $scope = trim((string) ($meta['scope'] ?? ''));
    if ($scope === '') {
      return false;
    }
    $parts = preg_split('/\s+/', strtolower($scope)) ?: [];
    return in_array('webhooks', $parts, true);
  }

  // Staging / clone guardrail: refuse to register, modify, or delete PCO webhooks when this site
  // does not match the connected OAuth site URL (or is paused as a clone).
  public function guard_check(): array {
    if (!$this->settings->has_credentials()) {
      return [
        'ok' => false,
        'reason' => 'no_credentials',
        'message' => $this->settings->auth_mode() === 'oauth'
          ? 'Connect to Planning Center first before managing webhooks.'
          : 'Add Planning Center credentials first before managing webhooks.',
      ];
    }

    if ($this->settings->auth_mode() === 'oauth') {
      $binding = $this->token_store->check_binding();
      if (empty($binding['ok'])) {
        $reason = (string) ($binding['reason'] ?? 'site_mismatch');
        $bound = (string) ($binding['bound_home'] ?? '');
        $current = (string) ($binding['current_home'] ?? '');
        if ($reason === 'constant') {
          $msg = 'Planning Center webhook changes are blocked while PCO_SYNC_OAUTH_PAUSE is enabled in wp-config.php.';
        } elseif ($reason === 'home_mismatch' && $bound !== '') {
          $msg = "Refused: this site ({$current}) does not match the connected Planning Center site ({$bound}). Webhook changes are blocked here so a staging copy cannot modify live webhooks.";
        } else {
          $msg = 'Refused: this site appears to be a staging or copied site' . ($bound !== '' ? " of {$bound}" : '') . '. Webhook changes are blocked here so a copy cannot modify live webhooks.';
        }
        return ['ok' => false, 'reason' => $reason, 'message' => $msg];
      }

      // Also ensure the webhook endpoint URL itself belongs to the connected OAuth site origin.
      $meta = $this->token_store->meta();
      $bound_home = TokenStore::normalize_home((string) ($meta['bound_home'] ?? ''));
      $endpoint_origin = self::url_origin($this->endpoint_url());
      $bound_origin = self::url_origin($bound_home);
      if ($bound_origin !== '' && $endpoint_origin !== '' && $endpoint_origin !== $bound_origin) {
        return [
          'ok' => false,
          'reason' => 'endpoint_mismatch',
          'message' => "Refused: webhook URL origin ({$endpoint_origin}) does not match the connected site ({$bound_origin}).",
        ];
      }
    }

    return ['ok' => true, 'reason' => '', 'message' => ''];
  }

  // Reconciles TARGET_EVENTS subscriptions for this site's webhook URL on Planning Center.
  public function enable(): array {
    $guard = $this->guard_check();
    if (!$guard['ok']) {
      return $this->result(false, $guard['message']);
    }

    $target_url = $this->endpoint_url();
    if ($target_url === '') {
      return $this->result(false, 'Could not determine this site\'s webhook endpoint URL.');
    }

    [$remote_list, $list_err] = $this->list_remote_subscriptions();
    if ($list_err !== null) {
      return $this->result(false, $list_err);
    }

    $norm_target = self::normalize_url($target_url);
    $remote_by_event = [];
    foreach ($remote_list as $item) {
      $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
      $item_url = self::normalize_url((string) ($attrs['url'] ?? ''));
      $event_name = trim((string) ($attrs['name'] ?? ''));
      if ($item_url === $norm_target && $event_name !== '') {
        // Prefer an active subscription with a secret if duplicates exist for the same URL + event.
        if (!isset($remote_by_event[$event_name]) || (!empty($attrs['active']) && empty($remote_by_event[$event_name]['attributes']['active']))) {
          $remote_by_event[$event_name] = $item;
        }
      }
    }

    $local = $this->subscriptions();
    $saved = [];
    $created = 0;
    $adopted = 0;
    $rotated = 0;
    $activated = 0;
    $errors = [];

    foreach (self::TARGET_EVENTS as $event) {
      if (isset($remote_by_event[$event])) {
        $item = $remote_by_event[$event];
        $id = (string) ($item['id'] ?? '');
        $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        $active = !empty($attrs['active']);
        $secret = trim((string) ($attrs['authenticity_secret'] ?? ''));
        $created_at = (string) ($attrs['created_at'] ?? '');

        if (!$active) {
          $patch = $this->client->patch(self::SUBSCRIPTIONS_URL . '/' . rawurlencode($id), [
            'data' => [
              'type' => 'WebhookSubscription',
              'attributes' => ['active' => true],
            ],
          ]);
          if (!$patch->ok()) {
            $errors[] = "Could not reactivate {$event}: " . $this->api_error($patch);
            continue;
          }
          $p_attrs = is_array($patch->data['data']['attributes'] ?? null) ? $patch->data['data']['attributes'] : [];
          $active = true;
          $activated++;
          if ($secret === '' && !empty($p_attrs['authenticity_secret'])) {
            $secret = trim((string) $p_attrs['authenticity_secret']);
          }
        }

        if ($secret === '' && isset($local[$id]) && $local[$id]['secret'] !== '') {
          $secret = $local[$id]['secret'];
        }

        if ($secret === '') {
          // Existing subscription has no secret available locally or from GET: rotate its secret, or recreate cleanly.
          $rot = $this->client->post(self::SUBSCRIPTIONS_URL . '/' . rawurlencode($id) . '/rotate_secret');
          $rot_secret = is_array($rot->data['data']['attributes'] ?? null)
            ? trim((string) ($rot->data['data']['attributes']['authenticity_secret'] ?? ''))
            : '';
          if ($rot->ok() && $rot_secret !== '') {
            $secret = $rot_secret;
            $rotated++;
          } else {
            // Fallback: delete and recreate cleanly.
            $del = $this->client->delete(self::SUBSCRIPTIONS_URL . '/' . rawurlencode($id));
            if (!$del->ok() && $del->code !== 404) {
              $errors[] = "Could not rotate or replace {$event}: " . $this->api_error($rot);
              continue;
            }
            [$new_sub, $create_err] = $this->create_subscription($event, $target_url);
            if ($create_err !== null) {
              $errors[] = "Could not recreate {$event}: {$create_err}";
              continue;
            }
            $saved[$new_sub['id']] = $new_sub;
            $created++;
            continue;
          }
        } else {
          $adopted++;
        }

        $saved[$id] = [
          'id' => $id,
          'name' => $event,
          'url' => (string) ($attrs['url'] ?? $target_url),
          'active' => $active,
          'secret' => $secret,
          'created_at' => $created_at,
        ];
      } else {
        [$new_sub, $create_err] = $this->create_subscription($event, $target_url);
        if ($create_err !== null) {
          $errors[] = "Could not create {$event}: {$create_err}";
          continue;
        }
        $saved[$new_sub['id']] = $new_sub;
        $created++;
      }
    }

    if ($saved) {
      $this->write_stored($saved);
    }

    return $this->result(empty($errors), implode(' ', $errors), [
      'created' => $created,
      'adopted' => $adopted,
      'rotated' => $rotated,
      'activated' => $activated,
    ]);
  }

  public function sync(): array {
    return $this->enable();
  }

  // Deletes managed subscriptions on Planning Center and clears local pco_sync_webhooks.
  // When $best_effort is true (e.g. during OAuth disconnect), never blocks disconnect on PCO errors,
  // and on a staging/clone mismatch clears only local storage without calling PCO DELETE.
  public function disable(bool $best_effort = false): array {
    $local = $this->subscriptions();
    if (!$local) {
      delete_option(self::OPTION);
      return ['ok' => true, 'deleted' => 0, 'skipped_remote' => false, 'error' => ''];
    }

    $guard = $this->guard_check();
    if (!$guard['ok']) {
      if ($best_effort) {
        delete_option(self::OPTION);
        return ['ok' => true, 'deleted' => 0, 'skipped_remote' => true, 'error' => ''];
      }
      return ['ok' => false, 'deleted' => 0, 'skipped_remote' => true, 'error' => $guard['message']];
    }

    $deleted = 0;
    $remaining = [];
    $errors = [];

    foreach ($local as $id => $sub) {
      $res = $this->client->delete(self::SUBSCRIPTIONS_URL . '/' . rawurlencode($id));
      if ($res->ok() || $res->code === 404) {
        $deleted++;
      } else {
        $errors[] = "Could not delete {$sub['name']}: " . $this->api_error($res);
        if (!$best_effort) {
          $remaining[$id] = $sub;
        }
      }
    }

    if ($best_effort || empty($remaining)) {
      delete_option(self::OPTION);
    } else {
      $this->write_stored($remaining);
    }

    return [
      'ok' => $best_effort || empty($errors),
      'deleted' => $deleted,
      'skipped_remote' => false,
      'error' => implode(' ', $errors),
    ];
  }

  private function list_remote_subscriptions(): array {
    $items = [];
    $url = self::SUBSCRIPTIONS_URL . '?per_page=100';
    for ($page = 1; $url !== '' && $page <= 50; $page++) {
      $res = $this->client->get($url);
      if (!$res->ok()) {
        return [[], $this->api_error($res)];
      }
      if (!is_array($res->data) || !isset($res->data['data']) || !is_array($res->data['data'])) {
        return [[], 'Planning Center returned an unexpected response for webhook subscriptions.'];
      }
      foreach ($res->data['data'] as $item) {
        if (is_array($item)) {
          $items[] = $item;
        }
      }
      $url = !empty($res->data['links']['next']) ? (string) $res->data['links']['next'] : '';
    }
    return [$items, null];
  }

  private function create_subscription(string $event, string $target_url): array {
    $res = $this->client->post(self::SUBSCRIPTIONS_URL, [
      'data' => [
        'type' => 'WebhookSubscription',
        'attributes' => [
          'name' => $event,
          'url' => $target_url,
          'active' => true,
        ],
      ],
    ]);
    if (!$res->ok()) {
      return [null, $this->api_error($res)];
    }
    $data = is_array($res->data['data'] ?? null) ? $res->data['data'] : [];
    $id = trim((string) ($data['id'] ?? ''));
    $attrs = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
    $secret = trim((string) ($attrs['authenticity_secret'] ?? ''));
    if ($id === '' || $secret === '') {
      return [null, 'Planning Center did not return a subscription ID and authenticity secret.'];
    }
    return [[
      'id' => $id,
      'name' => (string) ($attrs['name'] ?? $event),
      'url' => (string) ($attrs['url'] ?? $target_url),
      'active' => !empty($attrs['active']),
      'secret' => $secret,
      'created_at' => (string) ($attrs['created_at'] ?? gmdate('c')),
    ], null];
  }

  private function api_error(\ArtSpeak\PcoSync\Api\Response $res): string {
    if ($res->is_transport_error()) {
      return 'Could not reach Planning Center.';
    }
    if ($res->code === 403) {
      return $this->settings->auth_mode() === 'oauth'
        ? 'Planning Center refused access to Webhooks (HTTP 403). Reconnect Planning Center on this screen to grant Webhooks access.'
        : 'Planning Center refused access to Webhooks (HTTP 403). Check that your Personal Access Token has Webhooks access.';
    }
    if ($res->code === 401) {
      return 'Planning Center refused the connection (HTTP 401). Reconnect or check credentials on this screen.';
    }
    return "Planning Center answered HTTP {$res->code}.";
  }

  private function result(bool $ok, string $error = '', array $counts = []): array {
    return [
      'ok' => $ok,
      'error' => $error,
      'created' => (int) ($counts['created'] ?? 0),
      'adopted' => (int) ($counts['adopted'] ?? 0),
      'rotated' => (int) ($counts['rotated'] ?? 0),
      'activated' => (int) ($counts['activated'] ?? 0),
      'subscriptions' => $this->public_subscriptions(),
    ];
  }

  private function write_stored(array $subs): bool {
    if (get_option(self::OPTION, null) === null) {
      if (function_exists('add_option') && add_option(self::OPTION, $subs, '', 'no')) {
        return true;
      }
    }
    return (bool) update_option(self::OPTION, $subs, false);
  }

  private static function normalize_url(string $url): string {
    $url = trim($url);
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
      return rtrim($url, '/');
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    return "{$scheme}://{$host}{$port}{$path}{$query}";
  }

  private static function url_origin(string $url): string {
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
      return '';
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    return "{$scheme}://{$host}{$port}";
  }
}
