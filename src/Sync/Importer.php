<?php
namespace ArtSpeak\PcoSync\Sync;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Mapping\EventMapper;
use ArtSpeak\PcoSync\Mapping\GroupMapper;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Store\Upserter;
use ArtSpeak\PcoSync\Taxonomy\Tags;

if (!defined('ABSPATH')) exit;

// 1.x import flow, unchanged in behaviour: list => one Action Scheduler job per item => upsert.
// Phase 2 replaces the fan-out with batched, delta-aware runs.
final class Importer {
  const GROUPS_ENDPOINT = Client::BASE . '/groups/v2/groups?include=tags,enrollment&where[archive_status]=not_archived';
  const EVENTS_ENDPOINT = Client::BASE . '/calendar/v2/events?include=tags&filter=future&where[visible_in_church_center]=true';

  private $settings;
  private $client;
  private $upserter;
  private $tags;

  public function __construct(Settings $settings, Client $client, Upserter $upserter, Tags $tags) {
    $this->settings = $settings;
    $this->client = $client;
    $this->upserter = $upserter;
    $this->tags = $tags;
  }

  // Queues the import jobs. Action arguments are stored in plain text, so nothing secret is passed.
  // $ignore_switch: run even when automatic sync is off (an admin's explicit Sync now).
  public function queue_all(bool $ignore_switch = false): void {
    if ($this->settings->auth_mode() === 'oauth') {
      $st = $this->client->provider()->status();
      if (in_array($st['status'] ?? '', [TokenStore::STATUS_PAUSED_CLONE, TokenStore::STATUS_NEEDS_RECONNECT], true)) {
        error_log('Planning Center Importer: ' . (string) ($st['error_message'] ?: 'OAuth connection paused or needs reconnect.'));
        return;
      }
    }
    if (!$this->settings->has_credentials()) {
      error_log('Planning Center Importer: Missing API credentials.');
      return;
    }
    if (!$ignore_switch && !$this->settings->sync_enabled()) {
      error_log('Planning Center Importer: Sync is disabled. Skipping import.');
      return;
    }
    if (!function_exists('as_enqueue_async_action')) {
      error_log('Planning Center Importer: Action Scheduler is not available. Skipping import.');
      return;
    }
    error_log('Planning Center Importer: Starting data import.');
    as_enqueue_async_action('planning_center_import_groups');
    if (!empty($this->settings->raw()['import_events'])) {
      as_enqueue_async_action('planning_center_import_events');
    }
    if ($this->settings->get('cleanup', 'trash') === 'trash') {
      as_enqueue_async_action('planning_center_cleanup_missing_posts');
    }
    error_log('Planning Center Importer: Scheduled group, event imports, and cleanup.');
  }

  public function queue_groups(): void {
    error_log('Planning Center Importer: Starting group import.');
    $this->client->each_page_by_offset(self::GROUPS_ENDPOINT, function (array $page) {
      $statuses = GroupMapper::enrollment_statuses($page);
      foreach ($page['data'] as $item) {
        if (GroupMapper::is_importable($item, $statuses)) {
          as_enqueue_async_action('planning_center_import_single_group', [$item]);
        } else {
          $status = GroupMapper::enrollment_status($item, $statuses);
          error_log("Planning Center Importer: Skipping group with enrollment status '{$status}': " . ($item['attributes']['name'] ?? 'Unknown'));
        }
      }
    });
  }

  public function queue_events(): void {
    error_log('Planning Center Importer: Starting event import.');
    $this->client->each_page_by_offset(self::EVENTS_ENDPOINT, function (array $page) {
      foreach ($page['data'] as $item) {
        if ($this->settings->import_events()) {
          as_enqueue_async_action('planning_center_import_single_event', [$item]);
        }
      }
    });
  }

  public function process_group($item): void {
    $item = is_array($item) ? $item : [];
    $group_id = (string) ($item['id'] ?? '');
    if ($group_id === '') {
      error_log('Planning Center Importer: Skipping a group with no id.');
      return;
    }

    $post_id = $this->upserter->upsert('groups', $group_id, GroupMapper::title($item), GroupMapper::content($item));
    if (!$post_id) {
      return;
    }

    $this->tags->assign_group_tags($group_id, $post_id);

    if ($this->settings->use_source_meta()) {
      $this->upserter->write_source_fields('groups', $post_id, GroupMapper::source_url($item));
      $this->upserter->write_fields($post_id, GroupMapper::field_map_values($this->settings->group_field_map(), $item['attributes'] ?? []));
      return;
    }
    $this->upserter->write_meta($post_id, GroupMapper::legacy_meta($item));
  }

  public function process_event($item): void {
    $item = is_array($item) ? $item : [];
    $event_id = $item['id'] ?? null;
    $title = $item['attributes']['name'] ?? '';
    $event_meta = EventMapper::event_meta($item);
    $tags = $this->tags->event_tags($event_id);
    $this->import_instances((string) $event_id, (string) $title, $event_meta, $tags);
  }

  private function import_instances(string $event_id, string $title, array $event_meta, array $tags): void {
    $res = $this->client->get(Client::BASE . "/calendar/v2/events/{$event_id}/event_instances?include=tags&filter=future");
    if ($res->is_transport_error()) {
      error_log('Planning Center Importer: Error fetching event instances - ' . $res->error);
      return;
    }
    $instances = $res->items();
    if (!$instances) {
      error_log("Planning Center Importer: No event instances found for Event ID: {$event_id}");
      return;
    }
    $count = 0;
    foreach ($instances as $instance) {
      if ($count >= EventMapper::LEGACY_INSTANCE_LIMIT) {
        break;
      }
      $start = $instance['attributes']['starts_at'] ?? '';
      if ($start) {
        $this->save_instance($event_id, $instance, $title, $event_meta, $tags);
      }
      $count++;
    }
  }

  private function save_instance(string $event_id, array $instance, string $title, array $event_meta, array $tags): void {
    $instance_id = (string) ($instance['id'] ?? '');
    $attributes = $instance['attributes'] ?? [];
    $start = (string) ($attributes['starts_at'] ?? '');
    $end = (string) ($attributes['ends_at'] ?? '');

    $post_id = $this->upserter->upsert('events', $instance_id, $title, $attributes['recurrence_description'] ?? '');
    if (!$post_id) {
      return;
    }
    update_post_meta($post_id, $this->settings->event_id_key(), $event_id);

    if ($this->settings->use_source_meta()) {
      $this->upserter->write_fields($post_id, EventMapper::ak_instance_fields($attributes, $start, $end));
      // Event.registration_url is listed in the Calendar API reference; written only when PCO has one.
      if (($event_meta['sign-up-form--link'] ?? '') !== '') {
        $this->upserter->write_field($post_id, 'ak_event_registration_url', (string) $event_meta['sign-up-form--link']);
      }
      $this->upserter->write_source_fields('events', $post_id, $attributes['church_center_url'] ?? '');
    } else {
      $this->upserter->write_meta($post_id, EventMapper::legacy_instance_meta($instance_id, $start, $end, $event_meta));
    }
    $this->tags->apply_event_tags($post_id, $tags);
  }
}
