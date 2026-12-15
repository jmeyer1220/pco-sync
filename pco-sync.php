<?php
/*
Plugin Name: Planning Center Importer
Description: A lightweight plugin that integrates with the Planning Center Online API to import Events and Groups.
Version: 1.1.0
Author: Your Name
*/

if (!defined('ABSPATH')) exit;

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

class PlanningCenterImporter {
  private $option_name = 'planning_center_settings';
  private static $instance = null;

  // One shared instance so the hooks below are only added once.
  public static function instance() {
    if (self::$instance === null) {
      self::$instance = new self();
    }
    return self::$instance;
  }

  public function __construct() {
    add_action('admin_menu', [$this, 'add_settings_page']);
    add_action('admin_init', [$this, 'register_settings']);
    add_action('init', [$this, 'register_custom_post_types']);
    add_action('planning_center_import_event_groups', [$this, 'import_data']);

    add_action('planning_center_import_groups', [$this, 'import_groups']);
    add_action('planning_center_import_events', [$this, 'import_events']);
    add_action('planning_center_import_single_group', [$this, 'import_single_group']);
    add_action('planning_center_import_single_event', [$this, 'import_single_event']);
    add_action('planning_center_cleanup_missing_posts', [$this, 'cleanup_missing_posts']);
    add_action('planning_center_assign_tags_to_imported_items', [$this, 'assign_tags_to_imported_items']);
  }

  // Authorization header for the Planning Center API (read from the saved settings each time, never passed around).
  private function auth_header() {
    $options = get_option($this->option_name);
    $options = is_array($options) ? $options : [];
    return 'Basic ' . base64_encode(($options['app_id'] ?? '') . ':' . ($options['app_secret'] ?? ''));
  }

  // Value of ak_source_system on posts this plugin imports (Living Springs mode).
  const SOURCE_SYSTEM = 'planning_center';

  // Saved settings with the target defaults filled in. Defaults keep the original harvest.church behaviour.
  private function settings() {
    $options = get_option($this->option_name);
    $options = is_array($options) ? $options : [];
    return array_merge([
      'group_post_type' => 'groups',
      'event_post_type' => 'events',
      'use_source_meta' => 0,
      'import_events' => 0,
      'group_field_map' => '',
    ], $options);
  }

  // Keeps the saved settings (secrets included) as they are and cleans the new target fields.
  public function sanitize_settings($input) {
    $old = get_option($this->option_name);
    $old = is_array($old) ? $old : [];
    if (!is_array($input)) {
      return $old;
    }

    $clean = $old;
    foreach (['app_id', 'app_secret', 'webhook_secret'] as $key) {
      if (array_key_exists($key, $input)) {
        $clean[$key] = trim((string) $input[$key]);
      }
    }
    if (isset($input['frequency'])) {
      $clean['frequency'] = in_array($input['frequency'], ['hourly', 'twicedaily', 'daily'], true) ? $input['frequency'] : 'daily';
    }
    foreach (['sync_enabled', 'use_source_meta', 'import_events'] as $key) {
      $clean[$key] = !empty($input[$key]) ? 1 : 0;
    }
    $group_post_type = sanitize_key((string) ($input['group_post_type'] ?? ''));
    $event_post_type = sanitize_key((string) ($input['event_post_type'] ?? ''));
    $clean['group_post_type'] = $group_post_type !== '' ? $group_post_type : 'groups';
    $clean['event_post_type'] = $event_post_type !== '' ? $event_post_type : 'events';
    $clean['group_field_map'] = sanitize_textarea_field((string) ($input['group_field_map'] ?? ''));

    return $clean;
  }

  // $kind is 'groups' or 'events'. Returns the post type the imports write to.
  public function post_type_for($kind) {
    $key = $kind === 'groups' ? 'group_post_type' : 'event_post_type';
    $post_type = sanitize_key((string) ($this->settings()[$key] ?? ''));
    return $post_type !== '' ? $post_type : $kind;
  }

  // Living Springs mode: ids are kept in ak_source_system / ak_source_id instead of the original meta keys.
  private function use_source_meta() {
    return !empty($this->settings()['use_source_meta']);
  }

  // Meta key that holds the Planning Center id used to find an existing post (idempotency key).
  private function source_id_key($kind) {
    if ($this->use_source_meta()) {
      return 'ak_source_id';
    }
    return $kind === 'groups' ? 'groups-id' : 'instance-id';
  }

  // Extra meta_query clause that limits matches to posts imported from Planning Center (Living Springs mode only).
  private function source_system_clauses() {
    if (!$this->use_source_meta()) {
      return [];
    }
    return [['key' => 'ak_source_system', 'value' => self::SOURCE_SYSTEM]];
  }

  // Meta key that holds the Planning Center event id on an event instance post.
  private function event_id_key() {
    return $this->use_source_meta() ? 'pco_event_id' : 'event-id';
  }

  // Writes an ACF field when ACF knows it for this post, otherwise plain post meta.
  private function write_field($post_id, $field, $value) {
    if (function_exists('acf_maybe_get_field') && function_exists('update_field') && acf_maybe_get_field($field, $post_id, false)) {
      update_field($field, $value, $post_id);
    } else {
      update_post_meta($post_id, $field, $value);
    }
  }

  // Source fields shared by groups and events in Living Springs mode.
  // ASSUMPTION: ak_source_url and ak_synced_at exist on ak_event (seen in its template export); not confirmed for ak_group. ak_sync_status is not written because its values are unknown.
  private function write_source_fields($post_id, $source_url) {
    update_post_meta($post_id, 'ak_source_system', self::SOURCE_SYSTEM);
    $this->write_field($post_id, 'ak_source_url', (string) $source_url);
    $this->write_field($post_id, 'ak_synced_at', current_time('mysql'));
  }

  // Planning Center times are UTC ISO strings; the ak_event fields hold site-local 'Y-m-d H:i:s'.
  private function to_site_time($iso) {
    if (!$iso) {
      return '';
    }
    try {
      $date = new DateTimeImmutable($iso);
      return $date->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
    } catch (Exception $e) {
      return '';
    }
  }

  // UNVERIFIED STUB: the ak_group ACF field names have not been checked on Living Springs, so nothing is mapped by default.
  // Setting "Group field map": one "planning_center_attribute=field_name" per line (dots reach into nested values, e.g. header_image.medium=field).
  // Lines starting with # are ignored. Only plain values are written.
  private function apply_group_field_map($post_id, $attributes) {
    foreach (preg_split('/\R/', (string) ($this->settings()['group_field_map'] ?? '')) ?: [] as $line) {
      $line = trim($line);
      if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
        continue;
      }
      list($attribute, $field) = array_map('trim', explode('=', $line, 2));
      if ($attribute === '' || $field === '') {
        continue;
      }

      $value = $attributes;
      foreach (explode('.', $attribute) as $segment) {
        $value = (is_array($value) && array_key_exists($segment, $value)) ? $value[$segment] : null;
      }
      if ($value === null || is_array($value)) {
        continue;
      }
      $this->write_field($post_id, $field, $value);
    }
  }

  // Taxonomies this plugin may clear on a post before re-assigning tags.
  // Living Springs mode only touches its own group_* / event_* taxonomies so ak_campus, ak_audience etc. are kept.
  private function managed_taxonomies($post_type) {
    $taxonomies = get_object_taxonomies($post_type);
    if (!$this->use_source_meta()) {
      return $taxonomies;
    }
    return array_values(array_filter($taxonomies, function($taxonomy) {
      return strpos($taxonomy, 'group_') === 0 || strpos($taxonomy, 'event_') === 0;
    }));
  }

  public function add_settings_page() {
    add_options_page('Planning Center Importer', 'Planning Center Importer', 'manage_options', 'planning-center-importer', [$this, 'settings_page']);
  }

  public function register_settings() {
    register_setting('planning_center_settings', $this->option_name, [
      'sanitize_callback' => [$this, 'sanitize_settings'],
    ]);
  }

  public function settings_page() {
    ?>
      <div class="wrap">
        <h1>Planning Center Importer</h1>
        <form method="post" action="options.php">
          <?php
            settings_fields('planning_center_settings');
            $options = get_option($this->option_name);
            $settings = $this->settings();
          ?>
          <table class="form-table">
            <tr valign="top">
              <th scope="row">API Application ID</th>
              <td><input type="text" name="<?php echo $this->option_name; ?>[app_id]" value="<?php echo esc_attr($options['app_id'] ?? ''); ?>"/></td>
            </tr>
            <tr valign="top">
              <th scope="row">API Secret</th>
              <td><input type="password" name="<?php echo $this->option_name; ?>[app_secret]" value="<?php echo esc_attr($options['app_secret'] ?? ''); ?>"/></td>
            </tr>
            <tr valign="top">
              <th scope="row">Import Frequency</th>
              <td>
                <select name="<?php echo $this->option_name; ?>[frequency]">
                  <option value="hourly" <?php selected($options['frequency'] ?? 'hourly', 'hourly'); ?>>Hourly</option>
                  <option value="twicedaily" <?php selected($options['frequency'] ?? 'hourly', 'twicedaily'); ?>>Twice Daily</option>
                  <option value="daily" <?php selected($options['frequency'] ?? 'hourly', 'daily'); ?>>Daily</option>
                </select>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Webhook Secret</th>
              <td>
                <input type="password" 
                  name="<?php echo $this->option_name; ?>[webhook_secret]" 
                  value="<?php echo esc_attr($options['webhook_secret'] ?? ''); ?>"/>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Enable Sync</th>
              <td>
                <input type="checkbox" 
                  name="<?php echo $this->option_name; ?>[sync_enabled]" 
                  value="1" 
                  <?php checked($options['sync_enabled'] ?? false); ?>/>
                <span class="description">Enable automatic sync with Planning Center</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Group Post Type</th>
              <td>
                <input type="text" name="<?php echo $this->option_name; ?>[group_post_type]" value="<?php echo esc_attr($settings['group_post_type']); ?>"/>
                <span class="description">Default: groups. Living Springs: ak_group.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Event Post Type</th>
              <td>
                <input type="text" name="<?php echo $this->option_name; ?>[event_post_type]" value="<?php echo esc_attr($settings['event_post_type']); ?>"/>
                <span class="description">Default: events. Living Springs: ak_event.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Living Springs Fields</th>
              <td>
                <input type="checkbox"
                  name="<?php echo $this->option_name; ?>[use_source_meta]"
                  value="1"
                  <?php checked(!empty($settings['use_source_meta'])); ?>/>
                <span class="description">Match posts on ak_source_system / ak_source_id and write the ak_event_* and ak_source_* fields. Off keeps the original group-id, instance-id and start-time meta.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Import Events</th>
              <td>
                <input type="checkbox"
                  name="<?php echo $this->option_name; ?>[import_events]"
                  value="1"
                  <?php checked(!empty($settings['import_events'])); ?>/>
                <span class="description">Queue event imports with the group import. Off by default (the events import has been switched off in this plugin).</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Group Field Map</th>
              <td>
                <textarea rows="5" cols="50" name="<?php echo $this->option_name; ?>[group_field_map]"><?php echo esc_textarea($settings['group_field_map']); ?></textarea>
                <p class="description"><strong>UNVERIFIED.</strong> The ak_group field names have not been checked on Living Springs. One mapping per line: <code>planning_center_attribute=field_name</code>, for example <code>contact_email=your_field</code> or <code>header_image.medium=your_field</code>. Used only when Living Springs Fields is on.</p>
              </td>
            </tr>
          </table>
          <?php submit_button(); ?>
        </form>

        <h2>Create Taxonomies</h2>
        <form method="post">
          <input type="hidden" name="planning_center_create_taxonomies" value="1">
          <?php wp_nonce_field('planning_center_admin_action'); ?>
          <?php submit_button('Run Create Taxonomies'); ?>
        </form>

        <h2>Manual Import/Test</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_import" value="1">
          <?php wp_nonce_field('planning_center_admin_action'); ?>
          <?php submit_button('Run Manual Import'); ?>
        </form>

        <h2>Manual Tag Assignment</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_tag_assignment" value="1">
          <?php wp_nonce_field('planning_center_admin_action'); ?>
          <?php submit_button('Run Manual Tag Assignment'); ?>
        </form>

        <h2>Manual Tag Import</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_tag_import" value="1">
          <?php wp_nonce_field('planning_center_admin_action'); ?>
          <?php submit_button('Run Manual Tag Import'); ?>
        </form>

         <h2>Manual Event Import</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_event_import" value="1">
          <?php wp_nonce_field('planning_center_admin_action'); ?>
          <?php submit_button('Run Manual Event Import'); ?>
        </form>
      </div>
    <?php
  }


  public function import_data() {
    $options = get_option($this->option_name);
    if (!is_array($options) || empty($options['app_id']) || empty($options['app_secret'])) {
      error_log('Planning Center Importer: Missing API credentials.');
      return;
    }

    // Check if sync is enabled
    if (!isset($options['sync_enabled']) || !$options['sync_enabled']) {
      error_log('Planning Center Importer: Sync is disabled. Skipping import.');
      return;
    }

    if (!function_exists('as_enqueue_async_action')) {
      error_log('Planning Center Importer: Action Scheduler is not available. Skipping import.');
      return;
    }

    // Log import initiation
    error_log('Planning Center Importer: Starting data import.');

    // Action arguments are stored in the database in plain text, so no settings or credentials are passed.
    // Each action reads what it needs from the saved settings.

    // Schedule group import using Action Scheduler
    as_enqueue_async_action('planning_center_import_groups');

    // Schedule event import using Action Scheduler
    if (!empty($options['import_events'])) {
      as_enqueue_async_action('planning_center_import_events');
    }

    // Schedule cleanup of missing posts
    as_enqueue_async_action('planning_center_cleanup_missing_posts');

    error_log('Planning Center Importer: Scheduled group, event imports, and cleanup.');
  }

  public function register_custom_post_types() {
    // Register Events post type
    if ($this->post_type_for('events') === 'events' && !post_type_exists('events')) {
      register_post_type('events', [
        'label' => 'Events',
        'public' => true,
        'supports' => ['title', 'editor', 'thumbnail'],
        'has_archive' => true,
        'rewrite' => ['slug' => 'events'],
      ]);
    }

    // Register Groups post type
    if ($this->post_type_for('groups') === 'groups' && !post_type_exists('groups')) {
      register_post_type('groups', [
        'label' => 'Groups',
        'public' => true,
        'supports' => ['title', 'editor', 'thumbnail'],
        'has_archive' => true,
        'rewrite' => ['slug' => 'groups'],
      ]);
    }
  }

  // $legacy_args is ignored. Actions queued by v1.0 carried the settings array (with the secret) as an argument.
  public function import_groups($legacy_args = null) {
    error_log('Planning Center Importer: Starting group import.');
    $endpoint = "https://api.planningcenteronline.com/groups/v2/groups?include=tags,enrollment&where[archive_status]=not_archived";
    $this->fetch_and_enqueue_individual_items($endpoint, 'groups');
  }

  public function import_events($legacy_args = null) {
    error_log('Planning Center Importer: Starting event import.');
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/events?include=tags&filter=future&where[visible_in_church_center]=true";
    $this->fetch_and_enqueue_individual_items($endpoint, 'events');
  }

  private function fetch_and_enqueue_individual_items($endpoint, $type) {
    $offset = 0;
    $per_page = 100;
    $has_more = true;

    while ($has_more) {
      error_log("Planning Center Importer: Fetching data from endpoint: {$endpoint} (Offset: {$offset})");

      $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . 'offset=' . $offset . '&per_page=' . $per_page;
      $response = wp_remote_get($url, [
        'headers' => [
          'Authorization' => $this->auth_header(),
        ],
      ]);

      if (is_wp_error($response)) {
        error_log('Planning Center Importer: Error fetching data from API - ' . $response->get_error_message());
        return;
      }

      $code = (int) wp_remote_retrieve_response_code($response);
      if ($code !== 200) {
        error_log("Planning Center Importer: Unexpected HTTP status {$code} from {$endpoint}. Stopping.");
        return;
      }

      $data = json_decode(wp_remote_retrieve_body($response), true);

      if (empty($data) || !isset($data['data'])) {
        error_log('Planning Center Importer: No data found or invalid response format.');
        $has_more = false;
      } else {
        error_log("Planning Center Importer: Successfully fetched data from API (Offset: {$offset}).");

        // Enrollment status by enrollment id, from the JSON:API "included" list.
        // "included" mixes object types and is not in the same order as "data", so match on type and id.
        $enrollment_status = [];
        foreach (($data['included'] ?? []) as $included) {
          if (($included['type'] ?? '') === 'Enrollment' && isset($included['id'])) {
            $enrollment_status[(string) $included['id']] = $included['attributes']['status'] ?? '';
          }
        }

        foreach ($data['data'] as $item) {
          if ($type == 'groups') {
            // Group is importable only when its enrollment is open
            $enrollment_id = $item['relationships']['enrollment']['data']['id'] ?? null;
            $status = $enrollment_id !== null ? ($enrollment_status[(string) $enrollment_id] ?? '') : '';

            if ($status === 'open') {
              as_enqueue_async_action('planning_center_import_single_group', [$item]);
            } else {
              error_log("Planning Center Importer: Skipping group with enrollment status '{$status}': " . ($item['attributes']['name'] ?? 'Unknown'));
            }
          } elseif ($type == 'events') {
            if (!empty($this->settings()['import_events'])) {
              as_enqueue_async_action('planning_center_import_single_event', [$item]);
            }
          }
        }
        $offset += $per_page;
        $has_more = count($data['data']) == $per_page;
      }
    }
  }

  public function import_single_group($item) {
    $this->process_group($item);
  }

  public function import_single_event($item) {
    $this->process_event($item);
  }

  private function process_group($item) {
    $group_id = (string) ($item['id'] ?? '');
    if ($group_id === '') {
      error_log('Planning Center Importer: Skipping a group with no id.');
      return;
    }
    $group_title = $item['attributes']['name'] ?? '';
    $group_description = $item['attributes']['description'] ?? '';
    $contact_email = $item['attributes']['contact_email'] ?? '';
    $schedule = $item['attributes']['schedule'] ?? '';
    $memberships_count = $item['attributes']['memberships_count'] ?? '';
    $header_image = $item['attributes']['header_image']['medium'] ?? '';
    $registration_url = $item['attributes']['public_church_center_web_url'] ?? '';

    // Insert or update group post, matched on the Planning Center group id
    $post_id = $this->upsert_post('groups', $group_id, $group_title, $group_description);
    if (!$post_id) {
      return;
    }

    // Fetch and assign tags related to this group (hit the individual group's tags endpoint)
    $this->fetch_and_assign_group_tags($group_id, $post_id);

    if ($this->use_source_meta()) {
      // Living Springs: source id fields plus the (unverified) group field map
      $this->write_source_fields($post_id, $registration_url);
      $this->apply_group_field_map($post_id, $item['attributes'] ?? []);
      return;
    }

    // Update group meta fields
    update_post_meta($post_id, '_description', $group_description);
    update_post_meta($post_id, 'group-id', $group_id);
    update_post_meta($post_id, 'contact-email', $contact_email);
    update_post_meta($post_id, 'schedule', $schedule);
    update_post_meta($post_id, 'membership-count', $memberships_count);
    update_post_meta($post_id, 'header-image', $header_image);
    update_post_meta($post_id, 'sign-up-form--link', $registration_url);
  }

  private function process_event($item) {
    $event_id = $item['id'];
    $event_title = $item['attributes']['name'] ?? '';
    $event_description = $item['attributes']['description'] ?? '';
    $approval_status = $item['attributes']['approval_status'] ?? '';
    $sign_up_link = $item['attributes']['registration_url'] ?? '';
    $image_url = $item['attributes']['image_url'] ?? '';

    // Insert or update event post
    // $post_id = $this->insert_or_update_post('events', $event_id, $event_title, $event_description);

    // Fetch and assign tags related to this event
    // $this->fetch_and_assign_event_tags($event_id, $post_id);

    // Update event meta fields
    // update_post_meta($post_id, 'event-id', $event_id);
    // update_post_meta($post_id, 'approval-status', $approval_status);
    // update_post_meta($post_id, 'sign-up-form--link', $sign_up_link);
    // update_post_meta($post_id, 'image_url', $image_url);
    $meta_data = [
      'approval-status' => $approval_status,
      'sign-up-form--link' => $sign_up_link,
      'image_url' => $image_url,
    ];

    $tags = $this->fetch_event_tags($event_id);

    // Fetch event instances to get start and end times
    $this->fetch_event_instances($event_id, $event_title, $meta_data, $tags);
  }

  private function fetch_event_instances($event_id, $event_title, $meta_data, $tags) {
    $options = get_option($this->option_name);
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/event_instances?include=tags&filter=future";

    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    if (is_wp_error($response)) {
      error_log('Planning Center Importer: Error fetching event instances - ' . $response->get_error_message());
      return;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);

    if (!empty($data['data'])) {
      $instance_count = 0;

      foreach ($data['data'] as $instance) {
        if ($instance_count >= 8) {
          break; // Limit to 8 instances
        }

        // Fetch the important instance data
        $instance_id = $instance['id'];
        $start_time = $instance['attributes']['starts_at'] ?? '';
        $end_time = $instance['attributes']['ends_at'] ?? '';
        $instance_description = $instance['attributes']['recurrence_description'] ?? '';

        // Log the instance details for troubleshooting
        error_log("Instance Start Time: {$start_time}, End Time: {$end_time}, Description: {$instance_description}");

        // Create a new post for each instance, passing the event title
        if($start_time) {
          $this->create_new_event_instance($event_id, $instance_id, $start_time, $end_time, $instance_description, $event_title, $meta_data, $tags, $instance['attributes'] ?? []);
        }

        $instance_count++;
      }
    } else {
      error_log("Planning Center Importer: No event instances found for Event ID: {$event_id}");
    }
  }


  private function create_new_event_instance($event_id, $instance_id, $start_time, $end_time, $instance_description, $event_title, $meta_data, $tags, $instance_attributes = []) {
    // One post per event instance, matched on the Planning Center instance id (no duplicates on re-import)
    $post_id = $this->upsert_post('events', $instance_id, $event_title, $instance_description);
    if (!$post_id) {
      return;
    }

    update_post_meta($post_id, $this->event_id_key(), $event_id);

    if ($this->use_source_meta()) {
      // Living Springs: ak_event fields. Times are converted from UTC to the site timezone.
      // ak_event_registration_url is not filled: the Planning Center Event has no registration URL attribute.
      $this->write_field($post_id, 'ak_event_start', $this->to_site_time($start_time));
      $this->write_field($post_id, 'ak_event_end', $this->to_site_time($end_time));
      $this->write_field($post_id, 'ak_event_all_day', !empty($instance_attributes['all_day_event']) ? 1 : 0);
      $this->write_field($post_id, 'ak_event_location', (string) ($instance_attributes['location'] ?? ''));
      $this->write_source_fields($post_id, $instance_attributes['church_center_url'] ?? '');
    } else {
      // Store the event instance meta data (start and end times, instance id)
      update_post_meta($post_id, 'instance-id', $instance_id);
      update_post_meta($post_id, 'start-time', $start_time);  // Store the start time
      update_post_meta($post_id, 'end-time', $end_time);      // Store the end time
      update_post_meta($post_id, 'approval-status', $meta_data['approval-status']);
      update_post_meta($post_id, 'sign-up-form--link', $meta_data['sign-up-form--link']);
      update_post_meta($post_id, 'image_url', $meta_data['image_url']);
    }

    $this->apply_event_tags($post_id, $tags);
  }

  // Assign the Planning Center tags to an event post (appends, never removes)
  private function apply_event_tags($post_id, $tags) {
    foreach ((array) $tags as $tag) {
      $tag_name = $tag['attributes']['name'] ?? '';
      $tag_id = $tag['id'] ?? '';
      if ($tag_name === '' || $tag_id === '') {
        continue;
      }

      // Fetch corresponding taxonomy for the tag group
      $taxonomy = $this->get_taxonomy_for_tag_group($tag_id);

      // Assign tag to the event
      if ($taxonomy) {
        wp_set_object_terms($post_id, $tag_name, $taxonomy, true);  // Append the tag
      }
    }
  }

  // Find the post for a Planning Center id. Returns 0 when there is none.
  private function find_post_id($kind, $source_id) {
    $source_id = (string) $source_id;
    if ($source_id === '') {
      return 0;
    }

    $posts = get_posts([
      'post_type' => $this->post_type_for($kind),
      'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'], // 'any' would skip trash
      'posts_per_page' => 1,
      'fields' => 'ids',
      'no_found_rows' => true,
      'meta_query' => array_merge([
        [
          'key' => $this->source_id_key($kind),
          'value' => $source_id,
        ],
      ], $this->source_system_clauses()),
    ]);

    return $posts ? (int) $posts[0] : 0;
  }

  // Insert or update the post for a Planning Center id. Returns the post id, or 0 when nothing was written.
  private function upsert_post($kind, $source_id, $title, $content) {
    $source_id = (string) $source_id;
    $post_type = $this->post_type_for($kind);

    if ($source_id === '') {
      error_log("Planning Center Importer: Skipping a {$kind} item with no id.");
      return 0;
    }
    if (!post_type_exists($post_type)) {
      error_log("Planning Center Importer: Post type '{$post_type}' does not exist. Skipping {$kind} item {$source_id}.");
      return 0;
    }

    $post_id = $this->find_post_id($kind, $source_id);

    if ($post_id) {
      // Living Springs: ak_sync_lock stops the sync from touching a post that was edited by hand
      // ASSUMPTION: any non-empty ak_sync_lock value means locked (field seen on ak_event, meaning not documented).
      if ($this->use_source_meta() && get_post_meta($post_id, 'ak_sync_lock', true)) {
        error_log("Planning Center Importer: Post {$post_id} is locked (ak_sync_lock). Skipping {$kind} item {$source_id}.");
        return 0;
      }

      // Restore post if it is in trash
      if (get_post_status($post_id) === 'trash') {
        wp_untrash_post($post_id);
      }

      $update = [
        'ID' => $post_id,
        'post_title' => $title,
        'post_content' => $content,
      ];
      if (!$this->use_source_meta()) {
        $update['post_status'] = 'publish'; // Ensure it is published if updated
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
        update_post_meta($result, $this->source_id_key($kind), $source_id);
        if ($this->use_source_meta()) {
          update_post_meta($result, 'ak_source_system', self::SOURCE_SYSTEM);
        }
      }
    }

    if (!$result || is_wp_error($result)) {
      error_log("Planning Center Importer: Could not save {$kind} item {$source_id}.");
      return 0;
    }

    return (int) $result;
  }

  // Runs when Planning Center groups are no longer returned by the API. Imported posts are moved to the trash,
  // never deleted outright, and nothing happens at all unless the full ID list was fetched cleanly.
  public function cleanup_missing_posts($legacy_args = null) {
    error_log('Planning Center Importer: Starting cleanup of missing posts.');

    // Cleanup missing groups
    $group_endpoint = "https://api.planningcenteronline.com/groups/v2/groups";
    $group_ids = $this->fetch_ids_from_api($group_endpoint);

    if ($group_ids === null) {
      error_log('Planning Center Importer: Cleanup aborted. The group list could not be fetched.');
      return;
    }
    if (empty($group_ids)) {
      error_log('Planning Center Importer: Cleanup aborted. Planning Center returned no groups.');
      return;
    }

    $this->delete_missing_posts('groups', $group_ids);

    // Cleanup missing events
    /*$event_endpoint = "https://api.planningcenteronline.com/calendar/v2/events";
    $event_ids = $this->fetch_instance_ids($event_endpoint);
    if (!empty($event_ids)) {
      $this->delete_missing_posts('events', $event_ids);
    }*/
  }

  // Returns every id the endpoint lists, or null if any page failed (a partial list must never be used).
  private function fetch_ids_from_api($endpoint) {
    $per_page = 100;
    $max_pages = 500;
    $ids = [];
    $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . 'per_page=' . $per_page;

    for ($page = 1; $url && $page <= $max_pages; $page++) {
      error_log("Planning Center Importer: Fetching IDs from endpoint: {$endpoint} (Page: {$page})");

      $response = wp_remote_get($url, [
        'headers' => [
          'Authorization' => $this->auth_header(),
        ],
      ]);

      if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        return null;
      }

      $data = json_decode(wp_remote_retrieve_body($response), true);
      if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
        return null;
      }

      foreach ($data['data'] as $item) {
        if (isset($item['id'])) {
          $ids[] = (string) $item['id']; // Add the ID to the array
        }
      }

      // Follow the API's own next link until there is none
      $url = !empty($data['links']['next']) ? $data['links']['next'] : '';
    }

    // Ran out of pages before the API said it was done
    if ($url) {
      return null;
    }

    return $ids;
  }

  private function fetch_instance_ids($endpoint) {
    $event_ids = $this->fetch_ids_from_api($endpoint);
    if ($event_ids === null) {
      return null;
    }
    $instance_ids = [];

    foreach ($event_ids as $event_id) {
      $instance_endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/event_instances?include=tags&filter=future";
      $instanceResponse = $this->fetch_ids_from_api($instance_endpoint);
      if ($instanceResponse === null) {
        return null;
      }
      $instance_ids = array_merge($instance_ids, $instanceResponse);
    }

    return $instance_ids;
  }

  private function delete_missing_posts($kind, $api_ids) {
    $post_type = $this->post_type_for($kind);
    $meta_key = $this->source_id_key($kind);
    error_log("Planning Center Importer: Checking for missing posts of post type: {$post_type}");

    // Only posts that carry a Planning Center id are candidates. Posts made by hand have no such meta and are never touched.
    $imported = get_posts([
      'post_type'      => $post_type,
      'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
      'posts_per_page' => -1, // Get all posts
      'fields'         => 'ids', // Return only post IDs
      'meta_query'     => array_merge([
        [
          'key'     => $meta_key,
          'compare' => 'EXISTS',
        ],
      ], $this->source_system_clauses()),
    ]);

    $api_ids = array_map('strval', $api_ids);
    $missing_posts = [];
    foreach ($imported as $post_id) {
      $source_id = (string) get_post_meta($post_id, $meta_key, true);
      if ($source_id !== '' && !in_array($source_id, $api_ids, true)) {
        $missing_posts[] = $post_id;
      }
    }

    if (empty($missing_posts)) {
      return;
    }

    // Safety stop: if most imported posts look missing, something is wrong with the data, not with the posts.
    $max_fraction = (float) apply_filters('planning_center_cleanup_max_fraction', 0.5);
    if (count($imported) >= 4 && count($missing_posts) > count($imported) * $max_fraction) {
      error_log('Planning Center Importer: Cleanup aborted. ' . count($missing_posts) . ' of ' . count($imported) . " imported {$post_type} posts look missing, which is more than the safety limit.");
      return;
    }

    // Loop through and trash missing posts (recoverable; a re-import restores them)
    foreach ($missing_posts as $missing_post_id) {
      wp_trash_post($missing_post_id);
      error_log("Planning Center Importer: Trashed post ID {$missing_post_id} for post type: {$post_type}");
    }
  }

  // Webhook "destroyed": trash the posts that carry exactly this Planning Center id (an event id covers all its instances).
  public function trash_posts_for_source($kind, $source_id) {
    $source_id = (string) $source_id;
    if ($source_id === '') {
      return;
    }

    $meta_key = $kind === 'groups' ? ($this->use_source_meta() ? 'ak_source_id' : 'group-id') : $this->event_id_key();
    $post_ids = get_posts([
      'post_type'      => $this->post_type_for($kind),
      'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
      'posts_per_page' => -1, // Get all matching posts (important for event instances)
      'fields'         => 'ids',
      'meta_query'     => array_merge([
        [
          'key'   => $meta_key,
          'value' => $source_id,
        ],
      ], $this->source_system_clauses()),
    ]);

    foreach ($post_ids as $post_id) {
      wp_trash_post($post_id);
    }
  }

  public function manual_import() {
    $actions = [
      'planning_center_create_taxonomies',
      'planning_center_manual_import',
      'planning_center_manual_tag_assignment',
      'planning_center_manual_tag_import',
      'planning_center_manual_event_import',
    ];
    $requested = false;
    foreach ($actions as $action) {
      if (isset($_POST[$action])) {
        $requested = true;
        break;
      }
    }
    if (!$requested) {
      return;
    }

    // These buttons start imports and write posts: administrators only, and only from the settings page form.
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('You do not have permission to do this.'), '', ['response' => 403]);
    }
    check_admin_referer('planning_center_admin_action');

    if(isset($_POST['planning_center_create_taxonomies'])) {
      error_log('Planning Center Importer: Create taxonomies initiated.');
      $this->pull_group_tags();
      $this->pull_event_tags();
    }
    if (isset($_POST['planning_center_manual_import'])) {
      error_log('Planning Center Importer: Manual import initiated.');
      $this->import_data();
      add_action('admin_notices', function() {
        echo '<div class="notice notice-success is-dismissible"><p>Manual import completed successfully.</p></div>';
      });
    }

    if (isset($_POST['planning_center_manual_tag_assignment'])) {
      error_log('Planning Center Importer: Manual tag assignment initiated.');
      $this->assign_tags_to_imported_items();
      add_action('admin_notices', function() {
        echo '<div class="notice notice-success is-dismissible"><p>Manual tag assignment completed successfully.</p></div>';
      });
    }

    if (isset($_POST['planning_center_manual_tag_import'])) {
      error_log('Planning Center Importer: Manual tag import initiated.');
    
      add_action('admin_notices', function() {
        echo '<div class="notice notice-success is-dismissible"><p>Manual tag import completed successfully.</p></div>';
      });
    }

        // Add logic for manual event import
    if (isset($_POST['planning_center_manual_event_import'])) {
        error_log('Planning Center Importer: Manual event import initiated.');
        $this->import_events(); // Directly call the import_events method
        add_action('admin_notices', function() {
            echo '<div class="notice notice-success is-dismissible"><p>Manual event import completed successfully.</p></div>';
        });
    }
  }

  private function pull_group_tags() {
    $options = get_option($this->option_name);
    $endpoint = "https://api.planningcenteronline.com/groups/v2/tag_groups";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    if (!is_wp_error($response)) {
      $data = json_decode(wp_remote_retrieve_body($response), true);
      if (!empty($data['data'])) {
        foreach ($data['data'] as $tag_group) {
          $tag_group_name = $tag_group['attributes']['name'];
          $tag_group_id = $tag_group['id'];
          // Register taxonomy for each tag group
          $taxSlug = $this->map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, true);

          // Fetch and import tags for each group tag group
          $this->fetch_and_import_tags("https://api.planningcenteronline.com/groups/v2/tag_groups/{$tag_group_id}/tags", $taxSlug);
        }
      }
    }
  }

  private function pull_event_tags() {
    $options = get_option($this->option_name);
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/tag_groups";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    if (!is_wp_error($response)) {
      $data = json_decode(wp_remote_retrieve_body($response), true);
      if (!empty($data['data'])) {
        foreach ($data['data'] as $tag_group) {
          $tag_group_name = $tag_group['attributes']['name'];
          $tag_group_id = $tag_group['id'];
          // Create taxonomy for each tag group
          $taxSlug = $this->map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, false);

          // Fetch and import tags for each event tag group
          $this->fetch_and_import_tags("https://api.planningcenteronline.com/calendar/v2/tag_groups/{$tag_group_id}/tags", $taxSlug);
        }
        error_log('Planning Center Importer: Created taxonomies for event tags.');
      }
    }
  }

  private function fetch_and_assign_group_tags($group_id, $post_id) {
    $endpoint = "https://api.planningcenteronline.com/groups/v2/groups/{$group_id}/tags";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    // Keep the existing tags when the API call failed
    if (is_wp_error($response)) {
      error_log('Planning Center Importer: Error fetching group tags - ' . $response->get_error_message());
      return;
    }
    if ((int) wp_remote_retrieve_response_code($response) !== 200) {
      error_log('Planning Center Importer: Unexpected HTTP status fetching group tags for group ' . $group_id);
      return;
    }

    // Remove all taxonomies from the group
    $taxonomies = $this->managed_taxonomies($this->post_type_for('groups'));
    foreach ($taxonomies as $taxonomy) {
      wp_delete_object_term_relationships($post_id, $taxonomy);
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!empty($data['data'])) {
      foreach ($data['data'] as $tag) {
        $tag_name = $tag['attributes']['name'];
        $tag_id = $tag['id'];

        // Fetch corresponding taxonomy for the tag group
        $taxonomy = $this->get_taxonomy_for_tag_group($tag_id);

        // Assign tag to the group
        if ($taxonomy && $tag_name) {
          wp_set_object_terms($post_id, $tag_name, $taxonomy, true);  // Append the tag
        }
      }
    }
  }

  // Returns the event's tags, or an empty list when it has none or the call failed
  private function fetch_event_tags($event_id) {
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/tags";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    if (is_wp_error($response)) {
      error_log('Planning Center Importer: Error fetching event tags - ' . $response->get_error_message());
      return [];
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!empty($data['data'])) {
      return $data['data'];
    }

    return [];
  }

  private function map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, $is_group = false) {
    // Create taxonomy name based on the tag group
    $taxonomy = $is_group ? 'group_' . sanitize_title($tag_group_name) : 'event_' . sanitize_title($tag_group_name);

    // Check if the taxonomy already exists
    if (!taxonomy_exists($taxonomy)) {
      // Register new taxonomy
      register_taxonomy($taxonomy, $this->post_type_for($is_group ? 'groups' : 'events'), [
        'label' => $tag_group_name,
        'public' => true,
        'hierarchical' => false, // Change if hierarchical is needed
      ]);
    }

    return $taxonomy;
  }

  public function fetch_and_import_tags($tags_endpoint, $taxonomy) {
    $options = get_option($this->option_name);
    $response = wp_remote_get($tags_endpoint, [
      'headers' => [
        'Authorization' => $this->auth_header(),
      ],
    ]);

    if (is_wp_error($response)) {
      error_log('Planning Center Importer: Error fetching tags - ' . $response->get_error_message());
      return;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);

    if (!empty($data['data'])) {
      foreach ($data['data'] as $tag) {
        $tag_name = $tag['attributes']['name'];
        $tag_id = $tag['id'];

        // Check if the term exists in the taxonomy
        if (!term_exists($tag_name, $taxonomy)) {
          // Insert term into taxonomy
          $term_id = wp_insert_term($tag_name, $taxonomy, [
            'slug' => sanitize_title($tag_name),
            'description' => 'Imported from Planning Center',
          ]);
          if(!is_wp_error($term_id)) {
            // Add pco_id to term meta
            update_term_meta($term_id['term_id'], 'pco_id', $tag_id);
          }
        } else {
          $term = get_term_by('name', $tag_name, $taxonomy);
          if($term) {
            update_term_meta($term->term_id, 'pco_id', $tag_id);
          }
        }
      }
    }
  }


  // Fetch the tag name based on the tag ID
  private function fetch_tag_name($tag_id) {
    $options = get_option($this->option_name);
  $endpoint = "https://api.planningcenteronline.com/groups/v2/tags/{$tag_id}";  // Adjust for the correct endpoint

    $response = wp_remote_get($endpoint, [
      'headers' => [
          'Authorization' => $this->auth_header(),
      ],
    ]);

    if (!is_wp_error($response)) {
      $data = json_decode(wp_remote_retrieve_body($response), true);
      return $data['data']['attributes']['name'] ?? null;  // Return the tag name
    }

    return null;
  }


  public function assign_tags_to_imported_items() {
    // Fetch imported groups and assign tags
    $this->assign_tags_to_groups();

    // Fetch imported events and assign tags
    $this->assign_tags_to_events();
  }

  // Assign tags to groups
  public function assign_tags_to_groups() {
    $groups = get_posts([
      'post_type' => 'groups',
      'posts_per_page' => -1,
      'post_status' => 'publish',
      'fields' => 'ids',
    ]);

    foreach ($groups as $group_id) {
      $group_external_id = get_post_meta($group_id, 'group-id', true);
      if ($group_external_id) {
        $this->fetch_and_assign_group_tags($group_external_id, $group_id);  // Reuse the previous fetch and assign function
      }
    }

    error_log('Planning Center Importer: Completed assigning tags to groups.');
  }

  // Assign tags to events
  public function assign_tags_to_events() {
    $events = get_posts([
      'post_type' => $this->post_type_for('events'),
      'posts_per_page' => -1,
      'post_status' => 'publish',
      'fields' => 'ids',
    ]);

    $tags_by_event = [];
    foreach ($events as $post_id) {
      $event_external_id = get_post_meta($post_id, $this->event_id_key(), true);
      if ($event_external_id) {
        // One tag lookup per Planning Center event, shared by all of its instance posts
        if (!isset($tags_by_event[$event_external_id])) {
          $tags_by_event[$event_external_id] = $this->fetch_event_tags($event_external_id);
        }
        $this->apply_event_tags($post_id, $tags_by_event[$event_external_id]);
      }
    }

    error_log('Planning Center Importer: Completed assigning tags to events.');
  }


  private function get_taxonomy_for_tag_group($tag_id) {
    // Lookup the term_id from the database in the termmeta table where the meta_key is pco_id and meta_value is the tag_id
    global $wpdb;
    $term_id = $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = 'pco_id' AND meta_value = %s", $tag_id));
    if (!$term_id) {
      return null; // Tag has not been imported yet (run Create Taxonomies)
    }
    // Lookup the term by pco_id
    $term = get_term((int) $term_id);
    if (!$term || is_wp_error($term)) {
      return null;
    }
    return $term->taxonomy;
  }
}

PlanningCenterImporter::instance();

// Clear any existing scheduled cron events
if(wp_next_scheduled('planning_center_import_event_groups')) {
  wp_clear_scheduled_hook('planning_center_import_event_groups');
  error_log('Planning Center Importer: Cleared existing planning_center_import_event_groups cron event.');
}
if(wp_next_scheduled('planning_center_assign_tags_to_imported_items')) {
  wp_clear_scheduled_hook('planning_center_assign_tags_to_imported_items');
  error_log('Planning Center Importer: Cleared existing planning_center_assign_tags_to_imported_items cron event.');
}

// Cron scheduling disabled - uncomment below to re-enable
// Only schedule if sync is enabled
// $options = get_option('planning_center_settings');
// if (isset($options['sync_enabled']) && $options['sync_enabled'] && !wp_next_scheduled('planning_center_import_event_groups')) {
//   $frequency = $options['frequency'] ?? 'daily';
//   wp_schedule_event(time(), $frequency, 'planning_center_import_event_groups');
// }

// if(!wp_next_scheduled('planning_center_assign_tags_to_imported_items')) {
//   wp_schedule_event(time(), 'daily', 'planning_center_assign_tags_to_imported_items');
// }

// Clear cron event on deactivation
register_deactivation_hook(__FILE__, function() {
  wp_clear_scheduled_hook('planning_center_import_event_groups');
  wp_clear_scheduled_hook('planning_center_assign_tags_to_imported_items');
});

// Action Scheduler hooks
// (planning_center_import_groups/events and planning_center_assign_tags_to_imported_items are registered by the class constructor)
add_action('admin_init', function() {
  PlanningCenterImporter::instance()->manual_import();
});


// Add init hook to register all taxonomies that have group_ or event_ prefix
add_action('init', function() {
  // Get all distinct taxonomies from the wp_term_taxonomy table
  global $wpdb;
  $taxonomies = $wpdb->get_col("SELECT DISTINCT taxonomy FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE 'group_%' OR taxonomy LIKE 'event_%'");
  foreach ($taxonomies as $taxonomy) {
    if(strpos($taxonomy, 'group_') !== false) {
      $label = str_replace('group_', '', $taxonomy);
      $label = str_replace('-', ' ', $label);
      $label = ucwords($label);

      register_taxonomy($taxonomy, PlanningCenterImporter::instance()->post_type_for('groups'), [
        'label' => $label,
        'public' => true,
        'hierarchical' => false,  
      ]);
    }
    if(strpos($taxonomy, 'event_') !== false) {
      $label = str_replace('event_', '', $taxonomy);
      $label = str_replace('-', ' ', $label);
      $label = ucwords($label);

      register_taxonomy($taxonomy, PlanningCenterImporter::instance()->post_type_for('events'), [
        'label' => $label,
        'public' => true,
        'hierarchical' => false,  
      ]);
    }
  }


});


add_action('rest_api_init', function() {
  register_rest_route('planning-center/v1', '/webhook', [
    'methods'  => 'POST',
    'callback' => 'planning_center_webhook_handler',
    'permission_callback' => 'planning_center_webhook_permission',
  ]);
});

// Only requests signed by Planning Center get through. Everything else is rejected before the handler runs.
function planning_center_webhook_permission(WP_REST_Request $request) {
  $signature = (string) $request->get_header('X-PCO-Webhooks-Authenticity');

  if (!planning_center_verify_signature($request->get_body(), $signature)) {
    error_log('Planning Center Importer: Rejected a webhook request with a missing or invalid signature.');
    return new WP_Error('planning_center_invalid_signature', 'Invalid webhook signature.', ['status' => 401]);
  }

  return true;
}

function planning_center_webhook_handler(WP_REST_Request $request) {
  $body = $request->get_json_params();

  // Check if sync is enabled
  $options = get_option('planning_center_settings');
  if (!is_array($options) || empty($options['sync_enabled'])) {
    error_log('Planning Center Importer: Sync is disabled. Ignoring webhook.');
    return new WP_REST_Response('Sync disabled', 200);
  }

  $delivery = is_array($body) ? ($body['data'][0]['attributes'] ?? null) : null;
  $action = is_array($delivery) ? (string) ($delivery['name'] ?? '') : ''; // e.g., "groups.v2.events.group.updated"

  // Log the event name only, never the payload
  error_log('Planning Center Webhook Received: ' . $action);

  if ($action !== '' && isset($delivery['payload'])) {
    // Parse the payload JSON string into an array
    $payload = json_decode($delivery['payload'], true);

    if (!$payload || !isset($payload['data'])) {
      return new WP_REST_Response('Invalid payload format', 400);
    }

    $item = $payload['data'];

    $is_group = strpos($action, 'groups.v2') !== false;
    $importer = PlanningCenterImporter::instance();

    if (strpos($action, '.updated') !== false || strpos($action, '.created') !== false) {
      if ($is_group) {
        // Process group
        $importer->import_single_group($item);
      } else {
        // Process event
        $importer->import_single_event($item);
      }
    } elseif (strpos($action, '.destroyed') !== false) {
      // Handle deletion: only posts that carry this exact Planning Center id
      $importer->trash_posts_for_source($is_group ? 'groups' : 'events', (string) ($item['id'] ?? ''));
    }
  }

  return new WP_REST_Response('Webhook processed', 200);
}

// True only when the X-PCO-Webhooks-Authenticity header is the HMAC-SHA256 of the raw request body,
// keyed with the Webhook Secret setting. An empty secret or empty signature is always rejected.
function planning_center_verify_signature($raw_body, $signature) {
  $options = get_option('planning_center_settings');
  $webhook_secret = is_array($options) ? (string) ($options['webhook_secret'] ?? '') : '';

  if ($webhook_secret === '' || $signature === '') {
    return false;
  }

  $computed_signature = hash_hmac('sha256', (string) $raw_body, $webhook_secret);
  return hash_equals($computed_signature, strtolower(trim($signature)));
}
