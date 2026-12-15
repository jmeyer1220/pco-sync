<?php
namespace ArtSpeak\PcoSync\Taxonomy;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Planning Center tag groups => taxonomies (group_* / event_*), tags => terms carrying term meta pco_id.
final class Tags {
  private $settings;
  private $client;

  public function __construct(Settings $settings, Client $client) {
    $this->settings = $settings;
    $this->client = $client;
  }

  public function taxonomy_slug(string $tag_group_name, bool $is_group): string {
    return ($is_group ? 'group_' : 'event_') . sanitize_title($tag_group_name);
  }

  public function map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, $is_group = false): string {
    $taxonomy = $this->taxonomy_slug((string) $tag_group_name, (bool) $is_group);
    if (!taxonomy_exists($taxonomy)) {
      register_taxonomy($taxonomy, $this->settings->post_type_for($is_group ? 'groups' : 'events'), [
        'label' => $tag_group_name,
        'public' => true,
        'hierarchical' => false,
      ]);
    }
    return $taxonomy;
  }

  // "Create Taxonomies": every tag group of the app becomes a taxonomy and its tags become terms.
  public function pull(string $app): void {
    $is_group = $app === 'groups';
    $res = $this->client->get(Client::BASE . "/{$app}/v2/tag_groups");
    if ($res->is_transport_error()) {
      return;
    }
    foreach ($res->items() as $tag_group) {
      $name = $tag_group['attributes']['name'] ?? '';
      $id = $tag_group['id'] ?? '';
      $taxonomy = $this->map_tag_group_to_taxonomy($id, $name, $is_group);
      $this->import_terms(Client::BASE . "/{$app}/v2/tag_groups/{$id}/tags", $taxonomy);
    }
    if (!$is_group && $res->items()) {
      error_log('Planning Center Importer: Created taxonomies for event tags.');
    }
  }

  public function import_terms(string $tags_endpoint, string $taxonomy): void {
    $res = $this->client->get($tags_endpoint);
    if ($res->is_transport_error()) {
      error_log('Planning Center Importer: Error fetching tags - ' . $res->error);
      return;
    }
    foreach ($res->items() as $tag) {
      $tag_name = $tag['attributes']['name'] ?? '';
      $tag_id = $tag['id'] ?? '';
      if (!term_exists($tag_name, $taxonomy)) {
        $term = wp_insert_term($tag_name, $taxonomy, [
          'slug' => sanitize_title($tag_name),
          'description' => 'Imported from Planning Center',
        ]);
        if (!is_wp_error($term)) {
          update_term_meta($term['term_id'], 'pco_id', $tag_id);
        }
      } else {
        $term = get_term_by('name', $tag_name, $taxonomy);
        if ($term) {
          update_term_meta($term->term_id, 'pco_id', $tag_id);
        }
      }
    }
  }

  // Taxonomy of the imported term carrying pco_id = $tag_id, or null (tag not imported yet).
  public function taxonomy_for_tag($tag_id): ?string {
    global $wpdb;
    $term_id = $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = 'pco_id' AND meta_value = %s", $tag_id));
    if (!$term_id) {
      return null;
    }
    $term = get_term((int) $term_id);
    if (!$term || is_wp_error($term)) {
      return null;
    }
    return $term->taxonomy;
  }

  // Taxonomies the plugin may clear before re-tagging. Source-meta mode only touches group_* / event_*.
  public function managed_taxonomies(string $post_type): array {
    $taxonomies = get_object_taxonomies($post_type);
    if (!$this->settings->use_source_meta()) {
      return $taxonomies;
    }
    return array_values(array_filter($taxonomies, function ($taxonomy) {
      return strpos($taxonomy, 'group_') === 0 || strpos($taxonomy, 'event_') === 0;
    }));
  }

  // Replace a group post's tags with the group's current PCO tags. A failed call keeps the existing tags.
  public function assign_group_tags($group_id, int $post_id): void {
    $res = $this->client->get(Client::BASE . "/groups/v2/groups/{$group_id}/tags");
    if ($res->is_transport_error()) {
      error_log('Planning Center Importer: Error fetching group tags - ' . $res->error);
      return;
    }
    if ($res->code !== 200) {
      error_log('Planning Center Importer: Unexpected HTTP status fetching group tags for group ' . $group_id);
      return;
    }
    foreach ($this->managed_taxonomies($this->settings->post_type_for('groups')) as $taxonomy) {
      wp_delete_object_term_relationships($post_id, $taxonomy);
    }
    foreach ($res->items() as $tag) {
      $tag_name = $tag['attributes']['name'] ?? '';
      $taxonomy = $this->taxonomy_for_tag($tag['id'] ?? '');
      if ($taxonomy && $tag_name) {
        wp_set_object_terms($post_id, $tag_name, $taxonomy, true);
      }
    }
  }

  // The event's tags, or [] when it has none or the call failed.
  public function event_tags($event_id): array {
    $res = $this->client->get(Client::BASE . "/calendar/v2/events/{$event_id}/tags");
    if ($res->is_transport_error()) {
      error_log('Planning Center Importer: Error fetching event tags - ' . $res->error);
      return [];
    }
    return $res->items();
  }

  // Append the PCO tags to an event post (never removes).
  public function apply_event_tags(int $post_id, $tags): void {
    foreach ((array) $tags as $tag) {
      $tag_name = $tag['attributes']['name'] ?? '';
      $tag_id = $tag['id'] ?? '';
      if ($tag_name === '' || $tag_id === '') {
        continue;
      }
      $taxonomy = $this->taxonomy_for_tag($tag_id);
      if ($taxonomy) {
        wp_set_object_terms($post_id, $tag_name, $taxonomy, true);
      }
    }
  }

  // 1.x "Manual Tag Assignment" for groups: only the legacy groups type and group-id meta (unchanged from 1.x).
  public function assign_tags_to_groups(): void {
    $groups = get_posts(['post_type' => 'groups', 'posts_per_page' => -1, 'post_status' => 'publish', 'fields' => 'ids']);
    foreach ($groups as $post_id) {
      $external_id = get_post_meta($post_id, 'group-id', true);
      if ($external_id) {
        $this->assign_group_tags($external_id, (int) $post_id);
      }
    }
    error_log('Planning Center Importer: Completed assigning tags to groups.');
  }

  public function assign_tags_to_events(): void {
    $events = get_posts(['post_type' => $this->settings->post_type_for('events'), 'posts_per_page' => -1, 'post_status' => 'publish', 'fields' => 'ids']);
    $tags_by_event = [];
    foreach ($events as $post_id) {
      $external_id = get_post_meta($post_id, $this->settings->event_id_key(), true);
      if ($external_id) {
        if (!isset($tags_by_event[$external_id])) {
          $tags_by_event[$external_id] = $this->event_tags($external_id);
        }
        $this->apply_event_tags((int) $post_id, $tags_by_event[$external_id]);
      }
    }
    error_log('Planning Center Importer: Completed assigning tags to events.');
  }

  // On init: register every group_* / event_* taxonomy that has terms in the database.
  public function register_saved_taxonomies(): void {
    global $wpdb;
    $taxonomies = $wpdb->get_col("SELECT DISTINCT taxonomy FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE 'group_%' OR taxonomy LIKE 'event_%'");
    foreach ($taxonomies as $taxonomy) {
      foreach (['group_' => 'groups', 'event_' => 'events'] as $prefix => $kind) {
        if (strpos($taxonomy, $prefix) !== false) {
          $label = ucwords(str_replace('-', ' ', str_replace($prefix, '', $taxonomy)));
          register_taxonomy($taxonomy, $this->settings->post_type_for($kind), [
            'label' => $label,
            'public' => true,
            'hierarchical' => false,
          ]);
        }
      }
    }
  }
}
