<?php
namespace ArtSpeak\PcoSync\Store;

use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Writes posts, idempotent on the Planning Center id kept in the configured meta key
// (1.x keys groups-id / instance-id, or ak_source_id + ak_source_system).
final class Upserter {
  const STATUSES_WITH_TRASH = ['publish', 'draft', 'pending', 'private', 'future', 'trash']; // 'any' would skip trash
  const LIVE_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

  private $settings;

  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  // Find the post for a Planning Center id. Returns 0 when there is none.
  public function find_post_id(string $kind, $source_id): int {
    $source_id = (string) $source_id;
    if ($source_id === '') {
      return 0;
    }
    $posts = get_posts([
      'post_type' => $this->settings->post_type_for($kind),
      'post_status' => self::STATUSES_WITH_TRASH,
      'posts_per_page' => 1,
      'fields' => 'ids',
      'no_found_rows' => true,
      'meta_query' => array_merge([
        ['key' => $this->settings->source_id_key($kind), 'value' => $source_id],
      ], $this->settings->source_system_clauses($kind)),
    ]);
    return $posts ? (int) $posts[0] : 0;
  }

  // Insert or update the post for a Planning Center id. Returns the post id, or 0 when nothing was written.
  public function upsert(string $kind, $source_id, $title, $content): int {
    $source_id = (string) $source_id;
    $post_type = $this->settings->post_type_for($kind);

    if ($source_id === '') {
      error_log("Planning Center Importer: Skipping a {$kind} item with no id.");
      return 0;
    }
    if (!post_type_exists($post_type)) {
      error_log("Planning Center Importer: Post type '{$post_type}' does not exist. Skipping {$kind} item {$source_id}.");
      return 0;
    }

    $source_meta = $this->settings->use_source_meta();
    $post_id = $this->find_post_id($kind, $source_id);

    if ($post_id) {
      // ak_sync_lock stops the sync from touching a post that was edited by hand
      if ($source_meta && get_post_meta($post_id, $this->settings->prov_key($kind, 'ak_sync_lock'), true)) {
        error_log("Planning Center Importer: Post {$post_id} is locked (ak_sync_lock). Skipping {$kind} item {$source_id}.");
        return 0;
      }
      if (get_post_status($post_id) === 'trash') {
        wp_untrash_post($post_id);
      }
      $update = ['ID' => $post_id, 'post_title' => $title, 'post_content' => $content];
      if (!$source_meta) {
        $update['post_status'] = 'publish'; // 1.x: an updated post is always published
      }
      $result = wp_update_post($update, true);
    } else {
      $result = wp_insert_post([
        'post_type' => $post_type,
        'post_title' => $title,
        'post_content' => $content,
        'post_status' => 'publish',
      ], true);
      if ($result && !is_wp_error($result)) {
        update_post_meta($result, $this->settings->source_id_key($kind), $source_id);
        if ($source_meta) {
          update_post_meta($result, $this->settings->prov_key($kind, 'ak_source_system'), $this->settings->source_system());
        }
      }
    }

    if (!$result || is_wp_error($result)) {
      error_log("Planning Center Importer: Could not save {$kind} item {$source_id}.");
      if ($post_id && $source_meta) {
        update_post_meta($post_id, $this->settings->prov_key($kind, 'ak_sync_status'), 'error');
      }
      return 0;
    }
    return (int) $result;
  }

  // Writes an ACF field when ACF knows it for this post, otherwise plain post meta.
  public function write_field(int $post_id, string $field, $value): void {
    if (function_exists('acf_maybe_get_field') && function_exists('update_field') && acf_maybe_get_field($field, $post_id, false)) {
      update_field($field, $value, $post_id);
    } else {
      update_post_meta($post_id, $field, $value);
    }
  }

  public function write_meta(int $post_id, array $meta): void {
    foreach ($meta as $key => $value) {
      update_post_meta($post_id, $key, $value);
    }
  }

  public function write_fields(int $post_id, array $fields): void {
    foreach ($fields as $field => $value) {
      $this->write_field($post_id, $field, $value);
    }
  }

  // AK Provenance fields after a successful write (source-meta mode). Status values: '' | ok | error | stale.
  public function write_source_fields(string $kind, int $post_id, $source_url): void {
    update_post_meta($post_id, $this->settings->prov_key($kind, 'ak_source_system'), $this->settings->source_system());
    $this->write_field($post_id, $this->settings->prov_key($kind, 'ak_source_url'), (string) $source_url);
    $this->write_field($post_id, $this->settings->prov_key($kind, 'ak_synced_at'), current_time('mysql'));
    $this->write_field($post_id, $this->settings->prov_key($kind, 'ak_sync_status'), 'ok');
  }

  // Webhook "destroyed": trash the posts that carry exactly this id (an event id covers all its instances).
  public function trash_for_source(string $kind, $source_id): void {
    $source_id = (string) $source_id;
    if ($source_id === '') {
      return;
    }
    $post_ids = get_posts([
      'post_type' => $this->settings->post_type_for($kind),
      'post_status' => self::LIVE_STATUSES,
      'posts_per_page' => -1,
      'fields' => 'ids',
      'meta_query' => array_merge([
        ['key' => $this->settings->destroy_key($kind), 'value' => $source_id],
      ], $this->settings->source_system_clauses($kind)),
    ]);
    foreach ($post_ids as $post_id) {
      wp_trash_post($post_id);
    }
  }
}
