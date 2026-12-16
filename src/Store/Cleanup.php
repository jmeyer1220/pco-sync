<?php
namespace ArtSpeak\PcoSync\Store;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Trashes imported posts whose Planning Center record is gone. Never deletes; does nothing unless the
// complete id list was fetched cleanly; stops when more than the safety fraction would go.
final class Cleanup {
  private $settings;
  private $client;

  public function __construct(Settings $settings, Client $client) {
    $this->settings = $settings;
    $this->client = $client;
  }

  public function run(): void {
    if ($this->settings->get('cleanup', 'trash') !== 'trash') {
      return; // cleanup is off (2.0 setting; off after the upgrade until a preview has run)
    }
    error_log('Planning Center Importer: Starting cleanup of missing posts.');

    $groups = $this->client->all_by_links(Client::BASE . '/groups/v2/groups');
    if ($groups === null) {
      error_log('Planning Center Importer: Cleanup aborted. The group list could not be fetched.');
      return;
    }
    $ids = [];
    foreach ($groups as $item) {
      if (isset($item['id'])) {
        $ids[] = (string) $item['id'];
      }
    }
    if (empty($ids)) {
      error_log('Planning Center Importer: Cleanup aborted. Planning Center returned no groups.');
      return;
    }

    $this->trash_missing('groups', $ids);
    // Event cleanup: not in 1.x (commented out there). Phase 2 adds it with the rolling window.
  }

  public function trash_missing(string $kind, array $api_ids): void {
    $post_type = $this->settings->post_type_for($kind);
    $meta_key = $this->settings->source_id_key($kind);
    error_log("Planning Center Importer: Checking for missing posts of post type: {$post_type}");

    // Only posts that carry a Planning Center id are candidates. Hand-made posts are never touched.
    $imported = get_posts([
      'post_type' => $post_type,
      'post_status' => Upserter::LIVE_STATUSES,
      'posts_per_page' => -1,
      'fields' => 'ids',
      'meta_query' => array_merge([
        ['key' => $meta_key, 'compare' => 'EXISTS'],
      ], $this->settings->source_system_clauses($kind)),
    ]);

    $missing = self::missing($imported, function ($post_id) use ($meta_key) {
      return (string) get_post_meta($post_id, $meta_key, true);
    }, $api_ids);
    if (empty($missing)) {
      return;
    }

    $max_fraction = (float) apply_filters('planning_center_cleanup_max_fraction', 0.5);
    if (!self::within_guard(count($imported), count($missing), $max_fraction)) {
      error_log('Planning Center Importer: Cleanup aborted. ' . count($missing) . ' of ' . count($imported) . " imported {$post_type} posts look missing, which is more than the safety limit.");
      return;
    }

    foreach ($missing as $post_id) {
      wp_trash_post($post_id);
      error_log("Planning Center Importer: Trashed post ID {$post_id} for post type: {$post_type}");
    }
  }

  // Post ids whose source id is set and absent from $api_ids. Pure.
  public static function missing(array $post_ids, callable $source_id_of, array $api_ids): array {
    $api = array_flip(array_map('strval', $api_ids));
    $out = [];
    foreach ($post_ids as $post_id) {
      $source_id = (string) $source_id_of($post_id);
      if ($source_id !== '' && !isset($api[$source_id])) {
        $out[] = $post_id;
      }
    }
    return $out;
  }

  // 1.x guard: with 4+ imported posts, never remove more than the fraction. Pure.
  public static function within_guard(int $imported, int $missing, float $max_fraction): bool {
    return !($imported >= 4 && $missing > $imported * $max_fraction);
  }
}
