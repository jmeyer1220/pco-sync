<?php
namespace ArtSpeak\PcoSync;

use ArtSpeak\PcoSync\Admin\SettingsPage;
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Store\Cleanup;
use ArtSpeak\PcoSync\Store\Upserter;
use ArtSpeak\PcoSync\Sync\Importer;
use ArtSpeak\PcoSync\Sync\Runner;
use ArtSpeak\PcoSync\Sync\State;
use ArtSpeak\PcoSync\Taxonomy\Tags;
use ArtSpeak\PcoSync\Webhook\Controller;

if (!defined('ABSPATH')) exit;

// Builds the services once and wires the WordPress hooks. Hook names are the 1.x ones.
final class Plugin {
  public $settings;
  public $client;
  public $upserter;
  public $tags;
  public $importer;
  public $cleanup;
  public $webhook;
  public $admin;
  public $tag_map;
  public $state;
  public $runner;

  const RUN_HOOK = 'pco_sync_run';
  const WEBHOOK_DEBOUNCE = 60;

  public function __construct() {
    $this->settings = new Settings();
    $this->client = new Client($this->settings);
    $this->upserter = new Upserter($this->settings);
    $this->tags = new Tags($this->settings, $this->client);
    $this->importer = new Importer($this->settings, $this->client, $this->upserter, $this->tags);
    $this->cleanup = new Cleanup($this->settings, $this->client);
    $this->tag_map = new TagMap($this->client);
    $this->state = new State();
    $this->runner = new Runner($this->settings, $this->client, $this->upserter, $this->tag_map, $this->state);
    $this->webhook = new Controller(
      $this->settings,
      function ($kind, $item) {
        $this->state->set_cursor('webhook_last', gmdate('c'));
        if ($this->settings->engine() === 'v2') {
          // Webhooks are the primary trigger, but never import inline: queue one debounced quick sync.
          $this->queue_run($kind, $kind === 'events' ? 'delta' : 'full', 'webhook');
          return;
        }
        $kind === 'groups' ? $this->importer->process_group($item) : $this->importer->process_event($item);
      },
      function ($kind, $id) {
        $this->state->set_cursor('webhook_last', gmdate('c'));
        $this->upserter->trash_for_source($kind, $id);
      }
    );
    $this->admin = new SettingsPage($this->settings, [
      'planning_center_create_taxonomies' => function () {
        $this->tags->pull('groups');
        $this->tags->pull('calendar');
      },
      'planning_center_manual_import' => [$this->importer, 'queue_all'],
      'planning_center_manual_tag_assignment' => function () {
        $this->tags->assign_tags_to_groups();
        $this->tags->assign_tags_to_events();
      },
      'planning_center_manual_tag_import' => function () {},
      'planning_center_manual_event_import' => [$this->importer, 'queue_events'],
    ]);
  }

  // One pending run per (kind, mode, trigger); a burst of deliveries collapses into one sync.
  public function queue_run(string $kind, string $mode, string $trigger): bool {
    $args = [$kind, $mode, $trigger];
    if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::RUN_HOOK, $args)) {
      return false;
    }
    if (function_exists('as_schedule_single_action')) {
      as_schedule_single_action(time() + self::WEBHOOK_DEBOUNCE, self::RUN_HOOK, $args);
      return true;
    }
    if (function_exists('as_enqueue_async_action')) {
      as_enqueue_async_action(self::RUN_HOOK, $args);
      return true;
    }
    return false;
  }

  public function handle_run_hook($kind = 'all', $mode = 'full', $trigger = 'schedule'): void {
    if (!$this->settings->sync_enabled()) {
      return;
    }
    $this->runner->run((string) $kind, (string) $mode, false, (string) $trigger);
  }

  // Register configured filter taxonomies that the site does not already have (label override, else PCO name).
  public function register_filter_taxonomies(): void {
    foreach (['groups' => 'group_filters', 'events' => 'event_filters'] as $kind => $key) {
      $filters = $this->settings->get($key, null);
      foreach (is_array($filters) ? $filters : [] as $filter) {
        $taxonomy = sanitize_key((string) ($filter['taxonomy'] ?? ''));
        if ($taxonomy === '' || taxonomy_exists($taxonomy)) {
          continue;
        }
        $label = trim((string) ($filter['label'] ?? '')) ?: trim((string) ($filter['pco_name'] ?? '')) ?: $taxonomy;
        register_taxonomy($taxonomy, $this->settings->post_type_for($kind), ['label' => $label, 'public' => true, 'hierarchical' => false, 'show_in_rest' => true]);
      }
    }
  }

  public function register_post_types(): void {
    foreach (['events' => 'Events', 'groups' => 'Groups'] as $type => $label) {
      if ($this->settings->post_type_for($type) === $type && !post_type_exists($type)) {
        register_post_type($type, [
          'label' => $label,
          'public' => true,
          'supports' => ['title', 'editor', 'thumbnail'],
          'has_archive' => true,
          'rewrite' => ['slug' => $type],
        ]);
      }
    }
  }
}
