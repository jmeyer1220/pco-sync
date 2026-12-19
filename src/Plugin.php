<?php
namespace ArtSpeak\PcoSync;

use ArtSpeak\PcoSync\Admin\App;
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\BrokerClient;
use ArtSpeak\PcoSync\Auth\ConnectController;
use ArtSpeak\PcoSync\Auth\Crypto;
use ArtSpeak\PcoSync\Auth\OAuthProvider;
use ArtSpeak\PcoSync\Auth\PatProvider;
use ArtSpeak\PcoSync\Auth\Provider;
use ArtSpeak\PcoSync\Auth\RefreshLock;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Store\Cleanup;
use ArtSpeak\PcoSync\Store\Upserter;
use ArtSpeak\PcoSync\Sync\Importer;
use ArtSpeak\PcoSync\Sync\Runner;
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;
use ArtSpeak\PcoSync\Taxonomy\Tags;
use ArtSpeak\PcoSync\Webhook\Controller;
use ArtSpeak\PcoSync\Webhook\Manager as WebhookManager;

if (!defined('ABSPATH')) exit;

// Builds the services once and wires the WordPress hooks. Hook names are the 1.x ones.
final class Plugin {
  public $settings;
  public $crypto;
  public $token_store;
  public $refresh_lock;
  public $broker;
  public $pat_provider;
  public $oauth_provider;
  public $connect;
  public $client;
  public $upserter;
  public $tags;
  public $importer;
  public $cleanup;
  public $webhooks;
  public $webhook;
  public $admin;
  public $tag_map;
  public $state;
  public $runner;
  public $schedule;
  public $migration;

  const RUN_HOOK = 'pco_sync_run';
  const WEBHOOK_DEBOUNCE = 60;

  public function __construct() {
    $this->crypto = new Crypto();
    $this->token_store = new TokenStore($this->crypto);
    $this->refresh_lock = new RefreshLock();
    $this->broker = new BrokerClient();
    $this->settings = new Settings($this->token_store);
    $this->pat_provider = new PatProvider($this->settings);
    $this->oauth_provider = new OAuthProvider($this->token_store, $this->broker, $this->refresh_lock);
    $plugin = $this;
    $dynamic_provider = new class($plugin) implements Provider {
      private $plugin;
      public function __construct(Plugin $plugin) { $this->plugin = $plugin; }
      public function authorization_header(): ?string { return $this->plugin->provider()->authorization_header(); }
      public function mode(): string { return $this->plugin->provider()->mode(); }
      public function is_connected(): bool { return $this->plugin->provider()->is_connected(); }
      public function status(): array { return $this->plugin->provider()->status(); }
      public function refresh_on_unauthorized(): bool { return $this->plugin->provider()->refresh_on_unauthorized(); }
    };
    $this->client = new Client($this->settings, null, null, $dynamic_provider);
    $this->upserter = new Upserter($this->settings);
    $this->tags = new Tags($this->settings, $this->client);
    $this->importer = new Importer($this->settings, $this->client, $this->upserter, $this->tags);
    $this->cleanup = new Cleanup($this->settings, $this->client);
    $this->tag_map = new TagMap($this->client);
    $this->state = new State();
    $this->runner = new Runner($this->settings, $this->client, $this->upserter, $this->tag_map, $this->state);
    $this->webhooks = new WebhookManager($this->settings, $this->client, $this->token_store);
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
      },
      $this->webhooks
    );
    $this->schedule = new Schedule($this->settings);
    $this->migration = new Migration($this->settings, $this->state, $this->schedule);
    // 2.0 admin screens. The five 1.x buttons (create taxonomies, manual import, tag assignment, tag import,
    // event import) are retired: Sync now and Preview changes replace them.
    $this->admin = new App($this);
    $this->connect = new ConnectController($this->settings, $this->token_store, $this->broker, function (string $type, string $text): void {
      $this->admin->notice($type, $text);
    }, $this->webhooks);
  }

  public function provider(): Provider {
    return $this->settings->auth_mode() === 'oauth' ? $this->oauth_provider : $this->pat_provider;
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

  // Every queued or scheduled run lands here. The master switch and the run lock always apply.
  public function handle_run_hook($kind = 'all', $mode = 'full', $trigger = 'schedule'): void {
    $kind = (string) $kind;
    $mode = (string) $mode;
    $trigger = (string) $trigger;
    if ($trigger !== 'manual' && !$this->settings->sync_enabled()) {
      return;
    }
    if ($this->settings->engine() !== 'v2') {
      // 1.x compatible engine: a full run queues the 1.x import (one job per item). It has no quick sync.
      if ($mode === 'full') {
        $this->legacy_queue($trigger);
      }
      return;
    }
    $report = $this->runner->run($kind, $mode, false, $trigger);
    if ($report['status'] === 'locked') {
      $this->state->log_run(['started' => gmdate('c'), 'finished' => gmdate('c'), 'trigger' => $trigger, 'kind' => $kind, 'mode' => $mode, 'dry_run' => false, 'status' => 'locked', 'api_calls' => 0, 'errors' => ['Skipped: another sync was running.'], 'counts' => []]);
      if (in_array($trigger, ['webhook', 'webhook_retry'], true) && function_exists('as_schedule_single_action')) {
        // Do not lose a webhook's change: try again after the running sync (the lock expires after 15 minutes).
        as_schedule_single_action(time() + self::WEBHOOK_DEBOUNCE, self::RUN_HOOK, [$kind, $mode, 'webhook_retry']);
      }
    }
  }

  private function legacy_queue(string $trigger): void {
    // Sync now is an explicit request, so it runs even when automatic sync is off (as the 1.x button did).
    $this->importer->queue_all($trigger === 'manual');
    $this->state->log_run(['started' => gmdate('c'), 'finished' => gmdate('c'), 'trigger' => $trigger, 'kind' => 'all', 'mode' => 'full', 'dry_run' => false, 'status' => 'queued', 'api_calls' => 0, 'errors' => [], 'counts' => [], 'engine' => 'legacy']);
  }

  // Sync now: 2.0 queues one full run right away (background); 1.x compatible queues the 1.x import.
  public function sync_now(): string {
    if ($this->settings->auth_mode() === 'oauth') {
      $st = $this->provider()->status();
      if (in_array($st['status'] ?? '', [TokenStore::STATUS_PAUSED_CLONE, TokenStore::STATUS_NEEDS_RECONNECT], true)) {
        return (string) ($st['error_message'] ?: 'Reconnect Planning Center on the Connection screen first.');
      }
    }
    if (!$this->settings->has_credentials()) {
      return 'Connect to Planning Center on the Connection screen first.';
    }
    if ($this->settings->engine() !== 'v2') {
      $this->legacy_queue('manual');
      return 'Import queued. Groups' . ($this->settings->import_events() ? ' and events' : '') . ' update in the background over the next few minutes.';
    }
    if (function_exists('as_enqueue_async_action')) {
      as_enqueue_async_action(self::RUN_HOOK, ['all', 'full', 'manual']);
      return 'Full sync queued. It runs in the background; Activity shows the result.';
    }
    $report = $this->runner->run('all', 'full', false, 'manual');
    return 'Sync finished: ' . $report['status'] . '.';
  }

  // Dry run of a full sync. Unlocks the schedule and cleanup settings only when Planning Center was read in full.
  public function preview(): array {
    $report = $this->runner->run('all', 'full', true, 'preview');
    if ($report['api_calls'] > 0 && empty($report['read_failed']) && $report['status'] !== 'locked') {
      $this->state->set_cursor('preview_at', gmdate('c'));
    }
    return $report;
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
