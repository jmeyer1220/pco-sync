<?php
/*
Plugin Name: Planning Center Importer
Description: Imports Planning Center Groups and Calendar events into WordPress posts.
Version: 2.0.0-beta.4
Author: ArtSpeak Creative
Requires PHP: 7.4
*/

if (!defined('ABSPATH')) exit;

define('PCO_SYNC_FILE', __FILE__);
define('PCO_SYNC_VERSION', '2.0.0-beta.4');

// Include Action Scheduler library if not already included.
// The bundled copy may sit in a versioned folder, so accept either layout.
if (!class_exists('ActionScheduler')) {
  foreach ([
    'includes/action-scheduler/action-scheduler.php',
    'includes/action-scheduler/action-scheduler-3.8.2/action-scheduler.php',
  ] as $planning_center_as_file) {
    if (file_exists(plugin_dir_path(__FILE__) . $planning_center_as_file)) {
      require_once plugin_dir_path(__FILE__) . $planning_center_as_file;
      break;
    }
  }
}

require_once __DIR__ . '/src/autoload.php';

// 1.x entry point, kept as a thin facade so existing hooks, Action Scheduler jobs and callers keep working.
// The work lives in src/ (ArtSpeak\PcoSync\*).
class PlanningCenterImporter {
  private static $instance = null;
  private $plugin;

  public static function instance() {
    if (self::$instance === null) {
      self::$instance = new self();
    }
    return self::$instance;
  }

  public function __construct() {
    $this->plugin = new \ArtSpeak\PcoSync\Plugin();

    add_action('init', [$this, 'register_custom_post_types']);
    add_action('planning_center_import_event_groups', [$this, 'import_data']);

    add_action('planning_center_import_groups', [$this, 'import_groups']);
    add_action('planning_center_import_events', [$this, 'import_events']);
    add_action('planning_center_import_single_group', [$this, 'import_single_group']);
    add_action('planning_center_import_single_event', [$this, 'import_single_event']);
    add_action('planning_center_cleanup_missing_posts', [$this, 'cleanup_missing_posts']);
    add_action('planning_center_assign_tags_to_imported_items', [$this, 'assign_tags_to_imported_items']);
  }

  public function plugin() { return $this->plugin; }

  public function sanitize_settings($input) { return $this->plugin->settings->sanitize($input); }
  public function post_type_for($kind) { return $this->plugin->settings->post_type_for((string) $kind); }
  public function add_settings_page() { $this->plugin->admin->menu(); }
  public function register_settings() { $this->plugin->admin->register_setting(); }
  public function settings_page() { $this->plugin->admin->render(); }
  // The five 1.x admin buttons are retired in 2.0 (Sync now / Preview changes replace them). Kept as a no-op.
  public function manual_import() {}
  public function register_custom_post_types() { $this->plugin->register_post_types(); }
  public function import_data() { $this->plugin->importer->queue_all(); }

  // $legacy_args is ignored. Actions queued by v1.0 carried the settings array (with the secret) as an argument.
  public function import_groups($legacy_args = null) { $this->plugin->importer->queue_groups(); }
  public function import_events($legacy_args = null) { $this->plugin->importer->queue_events(); }
  public function import_single_group($item) { $this->plugin->importer->process_group($item); }
  public function import_single_event($item) { $this->plugin->importer->process_event($item); }
  public function cleanup_missing_posts($legacy_args = null) { $this->plugin->cleanup->run(); }
  public function trash_posts_for_source($kind, $source_id) { $this->plugin->upserter->trash_for_source((string) $kind, $source_id); }
  public function fetch_and_import_tags($tags_endpoint, $taxonomy) { $this->plugin->tags->import_terms((string) $tags_endpoint, (string) $taxonomy); }

  public function assign_tags_to_imported_items() {
    $this->plugin->tags->assign_tags_to_groups();
    $this->plugin->tags->assign_tags_to_events();
  }
  public function assign_tags_to_groups() { $this->plugin->tags->assign_tags_to_groups(); }
  public function assign_tags_to_events() { $this->plugin->tags->assign_tags_to_events(); }

  private function map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, $is_group = false) {
    return $this->plugin->tags->map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, $is_group);
  }
}

PlanningCenterImporter::instance();

if (is_admin()) {
  PlanningCenterImporter::instance()->plugin()->admin->hooks(__FILE__);
}

// 1.x -> 2.0 settings upgrade (once), then keep the safety-net schedule in step with the settings.
register_activation_hook(__FILE__, function () {
  $plugin = PlanningCenterImporter::instance()->plugin();
  $plugin->migration->maybe_run();
  $plugin->schedule->ensure();
});
add_action('init', function () {
  PlanningCenterImporter::instance()->plugin()->migration->maybe_run();
}, 1);

// 1.x left WP-Cron hooks behind; they are cleared on load (2.0 schedules through Action Scheduler, Sync\Schedule).
if (wp_next_scheduled('planning_center_import_event_groups')) {
  wp_clear_scheduled_hook('planning_center_import_event_groups');
}
if (wp_next_scheduled('planning_center_assign_tags_to_imported_items')) {
  wp_clear_scheduled_hook('planning_center_assign_tags_to_imported_items');
}

register_deactivation_hook(__FILE__, function () {
  wp_clear_scheduled_hook('planning_center_import_event_groups');
  wp_clear_scheduled_hook('planning_center_assign_tags_to_imported_items');
  PlanningCenterImporter::instance()->plugin()->schedule->clear();
});

// Register every group_* / event_* taxonomy that has terms.
add_action('init', function () {
  PlanningCenterImporter::instance()->plugin()->tags->register_saved_taxonomies();
});

add_action('init', function () {
  PlanningCenterImporter::instance()->plugin()->register_filter_taxonomies();
}, 20);

add_action(\ArtSpeak\PcoSync\Plugin::RUN_HOOK, function ($kind = 'all', $mode = 'full', $trigger = 'schedule') {
  PlanningCenterImporter::instance()->plugin()->handle_run_hook($kind, $mode, $trigger);
}, 10, 3);

if (defined('WP_CLI') && WP_CLI) {
  WP_CLI::add_command('pco', new \ArtSpeak\PcoSync\Cli\Command(PlanningCenterImporter::instance()->plugin()));
}

add_action('rest_api_init', function () {
  PlanningCenterImporter::instance()->plugin()->webhook->register_routes();
});

// Global callbacks kept for the REST route and any 1.x callers.
function planning_center_webhook_permission(WP_REST_Request $request) {
  return PlanningCenterImporter::instance()->plugin()->webhook->permission($request);
}

function planning_center_webhook_handler(WP_REST_Request $request) {
  return PlanningCenterImporter::instance()->plugin()->webhook->handle($request);
}

// True only when the signature is the HMAC-SHA256 of the raw body keyed with the webhook secret.
function planning_center_verify_signature($raw_body, $signature) {
  return PlanningCenterImporter::instance()->plugin()->webhook->verify($raw_body, (string) $signature);
}
