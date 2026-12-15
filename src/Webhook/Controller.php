<?php
namespace ArtSpeak\PcoSync\Webhook;

use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// POST /wp-json/planning-center/v1/webhook. Only deliveries signed with the subscription's
// authenticity secret (X-PCO-Webhooks-Authenticity = HMAC-SHA256 of the raw body) get past the permission check.
final class Controller {
  const ROUTE_NAMESPACE = 'planning-center/v1';
  const ROUTE = '/webhook';

  private $settings;
  private $on_upsert;
  private $on_destroy;

  // $on_upsert(string $kind, array $item), $on_destroy(string $kind, string $id)
  public function __construct(Settings $settings, callable $on_upsert, callable $on_destroy) {
    $this->settings = $settings;
    $this->on_upsert = $on_upsert;
    $this->on_destroy = $on_destroy;
  }

  public function register_routes(): void {
    register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
      'methods' => 'POST',
      'callback' => 'planning_center_webhook_handler',
      'permission_callback' => 'planning_center_webhook_permission',
    ]);
  }

  public function verify($raw_body, $signature): bool {
    $secret = $this->settings->webhook_secret();
    $signature = (string) $signature;
    if ($secret === '' || $signature === '') {
      return false;
    }
    return hash_equals(hash_hmac('sha256', (string) $raw_body, $secret), strtolower(trim($signature)));
  }

  public function permission(\WP_REST_Request $request) {
    if (!$this->verify($request->get_body(), (string) $request->get_header('X-PCO-Webhooks-Authenticity'))) {
      error_log('Planning Center Importer: Rejected a webhook request with a missing or invalid signature.');
      return new \WP_Error('planning_center_invalid_signature', 'Invalid webhook signature.', ['status' => 401]);
    }
    return true;
  }

  public function handle(\WP_REST_Request $request) {
    if (!$this->settings->sync_enabled()) {
      error_log('Planning Center Importer: Sync is disabled. Ignoring webhook.');
      return new \WP_REST_Response('Sync disabled', 200);
    }

    $body = $request->get_json_params();
    $delivery = is_array($body) ? ($body['data'][0]['attributes'] ?? null) : null;
    $action = is_array($delivery) ? (string) ($delivery['name'] ?? '') : '';
    error_log('Planning Center Webhook Received: ' . $action); // event name only, never the payload

    if ($action !== '' && isset($delivery['payload'])) {
      $payload = json_decode($delivery['payload'], true);
      if (!$payload || !isset($payload['data'])) {
        return new \WP_REST_Response('Invalid payload format', 400);
      }
      $item = $payload['data'];
      $kind = strpos($action, 'groups.v2') !== false ? 'groups' : 'events';

      if (strpos($action, '.updated') !== false || strpos($action, '.created') !== false) {
        call_user_func($this->on_upsert, $kind, $item);
      } elseif (strpos($action, '.destroyed') !== false) {
        call_user_func($this->on_destroy, $kind, (string) ($item['id'] ?? ''));
      }
    }
    return new \WP_REST_Response('Webhook processed', 200);
  }
}
