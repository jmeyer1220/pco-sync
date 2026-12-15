<?php
/*
Plugin Name: Planning Center Importer
Description: A lightweight plugin that integrates with the Planning Center Online API to import Events and Groups.
Version: 1.0
Author: Your Name
*/

if (!defined('ABSPATH')) exit;

// Include Action Scheduler library if not already included
if (!class_exists('ActionScheduler')) {
  require_once plugin_dir_path(__FILE__) . 'includes/action-scheduler/action-scheduler.php';
}

class PlanningCenterImporter {
  private $option_name = 'planning_center_settings';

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
  }

  public function add_settings_page() {
    add_options_page('Planning Center Importer', 'Planning Center Importer', 'manage_options', 'planning-center-importer', [$this, 'settings_page']);
  }

  public function register_settings() {
    register_setting('planning_center_settings', $this->option_name);
  }

  public function settings_page() {
    ?>
      <div class="wrap">
        <h1>Planning Center Importer</h1>
        <form method="post" action="options.php">
          <?php
            settings_fields('planning_center_settings');
            $options = get_option($this->option_name);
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
                  <option value="hourly" <?php selected($options['frequency'], 'hourly'); ?>>Hourly</option>
                  <option value="twicedaily" <?php selected($options['frequency'], 'twicedaily'); ?>>Twice Daily</option>
                  <option value="daily" <?php selected($options['frequency'], 'daily'); ?>>Daily</option>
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
          </table>
          <?php submit_button(); ?>
        </form>

        <h2>Create Taxonomies</h2>
        <form method="post">
          <input type="hidden" name="planning_center_create_taxonomies" value="1">
          <?php submit_button('Run Create Taxonomies'); ?>
        </form>

        <h2>Manual Import/Test</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_import" value="1">
          <?php submit_button('Run Manual Import'); ?>
        </form>

        <h2>Manual Tag Assignment</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_tag_assignment" value="1">
          <?php submit_button('Run Manual Tag Assignment'); ?>
        </form>

        <h2>Manual Tag Import</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_tag_import" value="1">
          <?php submit_button('Run Manual Tag Import'); ?>
        </form>

         <h2>Manual Event Import</h2>
        <form method="post">
          <input type="hidden" name="planning_center_manual_event_import" value="1">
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

    // Log import initiation
    error_log('Planning Center Importer: Starting data import.');
    error_log('Planning Center Importer: Options used - ' . print_r($options, true));
      
    // Schedule group import using Action Scheduler
    as_enqueue_async_action('planning_center_import_groups', [$options]);

    // Schedule event import using Action Scheduler
    // as_enqueue_async_action('planning_center_import_events', [$options]);

    // Schedule cleanup of missing posts
    as_enqueue_async_action('planning_center_cleanup_missing_posts', [$options]);

    error_log('Planning Center Importer: Scheduled group, event imports, and cleanup.');
  }

  public function register_custom_post_types() {
    // Register Events post type
    if (!post_type_exists('events')) {
      register_post_type('events', [
        'label' => 'Events',
        'public' => true,
        'supports' => ['title', 'editor', 'thumbnail'],
        'has_archive' => true,
        'rewrite' => ['slug' => 'events'],
      ]);
    }

    // Register Groups post type
    if (!post_type_exists('groups')) {
      register_post_type('groups', [
        'label' => 'Groups',
        'public' => true,
        'supports' => ['title', 'editor', 'thumbnail'],
        'has_archive' => true,
        'rewrite' => ['slug' => 'groups'],
      ]);
    }
  }

  public function import_groups($options) {
    error_log('Planning Center Importer: Starting group import.');
    error_log('Planning Center Importer: Options used for group import - ' . print_r($options, true));
    $endpoint = "https://api.planningcenteronline.com/groups/v2/groups?include=tags,enrollment&where[archive_status]=not_archived";
    $this->fetch_and_enqueue_individual_items($endpoint, $options, 'groups');
  }

  public function import_events($options) {
    error_log('Planning Center Importer: Starting event import.');
    error_log('Planning Center Importer: Options used for event import - ' . print_r($options, true));
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/events?include=tags&filter=future&where[visible_in_church_center]=true";
    $this->fetch_and_enqueue_individual_items($endpoint, $options, 'events');
  }

  private function fetch_and_enqueue_individual_items($endpoint, $options, $type) {
    $offset = 0;
    $per_page = 100;
    $has_more = true;

    while ($has_more) {
      error_log("Planning Center Importer: Fetching data from endpoint: {$endpoint} (Offset: {$offset})");

      $response = wp_remote_get($endpoint, [
        'headers' => [
          'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
        ],
        'body' => [
          'offset' => $offset,
          'per_page' => $per_page,
        ],
      ]);

      if (is_wp_error($response)) {
        error_log('Planning Center Importer: Error fetching data from API - ' . $response->get_error_message());
        return;
      }

      $data = json_decode(wp_remote_retrieve_body($response), true);

      if (empty($data) || !isset($data['data'])) {
        error_log('Planning Center Importer: No data found or invalid response format. Response: ' . print_r($data, true));
        $has_more = false;
      } else {
        error_log("Planning Center Importer: Successfully fetched data from API (Offset: {$offset}).");
        foreach ($data['data'] as $index => $item) {
          if ($type == 'groups') {
            // Check if group enrollment is open by looking in the included array
            $enrollment_status = '';
            if (isset($data['included'][$index]) && isset($data['included'][$index]['attributes']['status'])) {
              $enrollment_status = $data['included'][$index]['attributes']['status'];
            }
            
            if ($enrollment_status === 'open') {
              as_enqueue_async_action('planning_center_import_single_group', [$item]);
            } else {
              error_log("Planning Center Importer: Skipping group with enrollment status '{$enrollment_status}': " . ($item['attributes']['name'] ?? 'Unknown'));
            }
          } elseif ($type == 'events') {
            //as_enqueue_async_action('planning_center_import_single_event', [$item]);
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
    $group_id = $item['id'];
    $group_title = $item['attributes']['name'] ?? '';
    $group_description = $item['attributes']['description'] ?? '';
    $contact_email = $item['attributes']['contact_email'] ?? '';
    $schedule = $item['attributes']['schedule'] ?? '';
    $memberships_count = $item['attributes']['memberships_count'] ?? '';
    $header_image = $item['attributes']['header_image']['medium'] ?? '';
    $registration_url = $item['attributes']['public_church_center_web_url'] ?? '';

    // Insert or update group post
    $post_id = $this->insert_or_update_post('groups', $group_id, $group_title, $group_description);

    // Fetch and assign tags related to this group (hit the individual group's tags endpoint)
    $this->fetch_and_assign_group_tags($group_id, $post_id);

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
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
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
          $this->create_new_event_instance($event_id, $instance_id, $start_time, $end_time, $instance_description, $event_title, $meta_data, $tags);
        }

        $instance_count++;
      }
    } else {
      error_log("Planning Center Importer: No event instances found for Event ID: {$event_id}");
    }
  }


  private function create_new_event_instance($event_id, $instance_id, $start_time, $end_time, $instance_description, $event_title, $meta_data, $tags) {
    // Check if an event instance post already exists to avoid duplication
    $existing_post = get_posts([
      'post_type' => 'events',
      'meta_key' => 'instance-id',
      'meta_value' => $instance_id,
      'posts_per_page' => 1,
      'post_status' => 'publish',
    ]);

    if (!$existing_post) {
      // Log for troubleshooting
      error_log("Creating new event instance: Start Time - {$start_time}, End Time - {$end_time}");

      // Create a new event post for each instance, with the same event title
      $post_id = wp_insert_post([
        'post_type' => 'events',
        'post_title' => $event_title,  // Keep the event title the same for all instances
        'post_content' => $instance_description, // Use recurrence_description as the post content
        'post_status' => 'publish',
      ]);

      error_log("Planning Center Importer: Created new event instance (ID: {$instance_id}) for Event ID: {$event_id}.");
    } else {
      error_log("Planning Center Importer: Event instance (ID: {$instance_id}) already exists.");
      $post_id = $existing_post[0]->ID;
    }
    
    // Store the event instance meta data (start and end times, instance id)
    update_post_meta($post_id, 'event-id', $event_id);
    update_post_meta($post_id, 'instance-id', $instance_id);
    update_post_meta($post_id, 'start-time', $start_time);  // Store the start time
    update_post_meta($post_id, 'end-time', $end_time);      // Store the end time
    update_post_meta($post_id, 'approval-status', $meta_data['approval-status']);
    update_post_meta($post_id, 'sign-up-form--link', $meta_data['sign-up-form--link']);
    update_post_meta($post_id, 'image_url', $meta_data['image_url']);

    foreach ($tags as $tag) {
      $tag_name = $tag['attributes']['name'];
      $tag_id = $tag['id'];

      // Fetch corresponding taxonomy for the tag group
      $taxonomy = $this->get_taxonomy_for_tag_group($tag_id);
      error_log('PCI: Post ID - ' . $post_id . ' | Tag name - ' . $tag_name . ' | Taxonomy - ' . $taxonomy);

      // Assign tag to the event
      if ($taxonomy && $tag_name) {
        wp_set_object_terms($post_id, $tag_name, $taxonomy, true);  // Append the tag
      }
    }
  }


  private function insert_or_update_post($post_type, $external_id, $title, $content) {
    $existing_post = get_posts([
      'post_type' => $post_type,
      'meta_key' => $post_type . '-id',
      'meta_value' => $external_id,
      'posts_per_page' => 1,
      'post_status' => 'any', // Include posts that may be in trash
    ]);

    if ($existing_post) {
      $post_id = $existing_post[0]->ID;

      // Restore post if it is in trash
      if ($existing_post[0]->post_status == 'trash') {
        wp_untrash_post($post_id);
      }

      wp_update_post([
        'ID' => $post_id,
        'post_title' => $title,
        'post_content' => $content,
        'post_status' => 'publish', // Ensure it is published if updated
      ]);
    } else {
      $post_id = wp_insert_post([
        'post_type' => $post_type,
        'post_title' => $title,
        'post_content' => $content,
        'post_status' => 'publish',
      ]);
      update_post_meta($post_id, $post_type . '-id', $external_id);
    }

    return $post_id;
  }

  public function cleanup_missing_posts($options) {
    error_log('Planning Center Importer: Starting cleanup of missing posts.');

    // Cleanup missing groups
    $group_endpoint = "https://api.planningcenteronline.com/groups/v2/groups";
    $group_ids = $this->fetch_ids_from_api($group_endpoint, $options);
    $this->delete_missing_posts('groups', $group_ids);

    // Cleanup missing events
    /*$event_endpoint = "https://api.planningcenteronline.com/calendar/v2/events";
    $event_ids = $this->fetch_instance_ids($event_endpoint, $options);
    $this->delete_missing_posts('events', $event_ids);*/
  }

  private function fetch_ids_from_api($endpoint, $options) {
    $page = 1;
    $per_page = 100;
    $has_more = true;
    $ids = [];

    while ($has_more) {
      error_log("Planning Center Importer: Fetching IDs from endpoint: {$endpoint} (Page: {$page})");

      $response = wp_remote_get($endpoint, [
        'headers' => [
          'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
        ],
        'body' => [
          'page' => $page,
          'per_page' => $per_page,
        ],
      ]);

      // Check if the API returned data
      if (isset($data['data']) && !empty($data['data'])) {
        foreach ($data['data'] as $item) {
          $ids[] = $item['id']; // Add the ID to the array
        }

        // Check if there's more data to paginate through
        $has_more = isset($data['links']['next']) && !empty($data['links']['next']);
        $page++;
      } else {
        $has_more = false;
      }
    }

    return $ids;
  }

  private function fetch_instance_ids($endpoint, $options) {
    $event_ids = $this->fetch_ids_from_api($endpoint, $options);
    $instance_ids = [];

    foreach ($event_ids as $event_id) {
      $instance_endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/event_instances?include=tags&filter=future";
      $instanceResponse = $this->fetch_ids_from_api($instance_endpoint, $options); // Add the IDs to the array
      $instance_ids = array_merge($instance_ids, $instanceResponse);
    }

    return $instance_ids;
  }

  private function delete_missing_posts($post_type, $api_ids) {
    error_log("Planning Center Importer: Deleting missing posts for post type: {$post_type}");

    // Fetch all posts of the specified type
    $args = [
      'post_type'      => $post_type,
      'posts_per_page' => -1, // Get all posts
      'fields'         => 'ids', // Return only post IDs
    ];

    if($post_type === 'events') {
      $args['meta_query'] = [
        'key' => 'instance-id',
        'value' => $api_ids,
        'compare' => 'NOT IN',
      ];
    } else {
      $args['meta_query'] = [
        'key' => $post_type . '-id',
        'value' => $api_ids,
        'compare' => 'NOT IN',
      ];
    }

    $query = new WP_Query($args);
    $missing_posts = $query->posts;

    // Loop through and delete missing posts
    foreach ($missing_posts as $missing_post_id) {
      wp_delete_post($missing_post_id, true); // True for a permanent delete
      error_log("Planning Center Importer: Deleted post ID {$missing_post_id} for post type: {$post_type}");
    }
  }

  public function manual_import() {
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
        $options = get_option($this->option_name); // Retrieve the API options
        $this->import_events($options); // Directly call the import_events method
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
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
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
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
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
    $options = get_option($this->option_name);
    $endpoint = "https://api.planningcenteronline.com/groups/v2/groups/{$group_id}/tags";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
      ],
    ]);

    // Remove all taxonomies from the group
    $taxonomies = get_object_taxonomies('groups');
    foreach ($taxonomies as $taxonomy) {
      wp_delete_object_term_relationships($post_id, $taxonomy);
    }

    if (!is_wp_error($response)) {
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
    } else {
      error_log('Planning Center Importer: Error fetching group tags - ' . $response->get_error_message());
    }
  }

  private function fetch_event_tags($event_id) {
    $options = get_option($this->option_name);
    $endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/tags";
    $response = wp_remote_get($endpoint, [
      'headers' => [
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
      ],
    ]);

    // Log the response before processing
    error_log('Planning Center Importer: Event tags response - ' . print_r($response, true));


    // Remove all taxonomies from the event
    $taxonomies = get_object_taxonomies('events');
    foreach ($taxonomies as $taxonomy) {
      wp_delete_object_term_relationships($post_id, $taxonomy);
    }

    if (!is_wp_error($response)) {
      $data = json_decode(wp_remote_retrieve_body($response), true);
      if (!empty($data['data'])) {
        $tags = $data['data'];
        return $tags;
      }
    } else {
      error_log('Planning Center Importer: Error fetching event tags - ' . $response->get_error_message());
    }
  }

  private function map_tag_group_to_taxonomy($tag_group_id, $tag_group_name, $is_group = false) {
    // Create taxonomy name based on the tag group
    $taxonomy = $is_group ? 'group_' . sanitize_title($tag_group_name) : 'event_' . sanitize_title($tag_group_name);

    // Check if the taxonomy already exists
    if (!taxonomy_exists($taxonomy)) {
      // Register new taxonomy
      register_taxonomy($taxonomy, $is_group ? 'groups' : 'events', [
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
        'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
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
            update_term_meta($term_id, 'pco_id', $tag_id);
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
          'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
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
      'post_type' => 'events',
      'posts_per_page' => -1,
      'post_status' => 'publish',
      'fields' => 'ids',
    ]);

    foreach ($events as $event_id) {
      $event_external_id = get_post_meta($event_id, 'event-id', true);
      if ($event_external_id) {
        $this->fetch_event_instances($event_external_id, $event_id);  // Reuse event instance function to assign tags
      }
    }

    error_log('Planning Center Importer: Completed assigning tags to events.');
  }


  private function get_taxonomy_for_tag_group($tag_id) {
    // Lookup the term_id from the database in the termmeta table where the meta_key is pco_id and meta_value is the tag_id
    global $wpdb;
    $term_id = $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = 'pco_id' AND meta_value = %s", $tag_id));
    // Lookup the term by pco_id
    $term = get_term($term_id);
    return $term->taxonomy;
  }
}

new PlanningCenterImporter();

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
add_action('planning_center_import_groups', function($options) {
  (new PlanningCenterImporter())->import_groups($options);
});

add_action('planning_center_import_events', function($options) {
  (new PlanningCenterImporter())->import_events($options);
});

add_action('planning_center_assign_tags_to_imported_items', function($options) {
  (new PlanningCenterImporter())->assign_tags_to_imported_items();
});

add_action('admin_init', function() {
  (new PlanningCenterImporter())->manual_import();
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

      register_taxonomy($taxonomy, 'groups', [
        'label' => $label,
        'public' => true,
        'hierarchical' => false,  
      ]);
    }
    if(strpos($taxonomy, 'event_') !== false) {
      $label = str_replace('event_', '', $taxonomy);
      $label = str_replace('-', ' ', $label);
      $label = ucwords($label);

      register_taxonomy($taxonomy, 'events', [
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
    'permission_callback' => '__return_true',  // Adjust as necessary
  ]);
});

function planning_center_webhook_handler(WP_REST_Request $request) {
  $body = $request->get_json_params();
  
  // Log incoming request for debugging
  error_log('Planning Center Webhook Received: ' . print_r($body, true));

  // Check if sync is enabled
  $options = get_option('planning_center_settings');
  if (!isset($options['sync_enabled']) || !$options['sync_enabled']) {
    error_log('Planning Center Importer: Sync is disabled. Ignoring webhook.');
    return new WP_REST_Response('Sync disabled', 200);
  }

  if ($body && isset($body['data'][0]['attributes']['payload'])) {
    // Parse the payload JSON string into an array
    $payload = json_decode($body['data'][0]['attributes']['payload'], true);
    
    if (!$payload || !isset($payload['data'])) {
      return new WP_REST_Response('Invalid payload format', 400);
    }

    $item = $payload['data'];
    $action = $body['data'][0]['attributes']['name']; // e.g., "groups.v2.events.group.updated"

    $is_group = strpos($action, 'groups.v2') !== false;
    $importer = new PlanningCenterImporter();

    if (strpos($action, '.updated') !== false || strpos($action, '.created') !== false) {
      if ($is_group) {
        // Process group
        $importer->import_single_group($item);
      } else {
        // Process event
        $importer->import_single_event($item);
      }
    } elseif (strpos($action, '.destroyed') !== false) {
      // Handle deletion
      $existing_post = get_posts([
        'post_type'  => $is_group ? 'groups' : 'events',
        'meta_key'   => $is_group ? 'group-id' : 'event-id',
        'meta_value' => $item['id'],
        'posts_per_page' => -1, // Get all matching posts (important for event instances)
      ]);

      foreach ($existing_post as $post) {
        wp_delete_post($post->ID, true);
      }
    }
  }

  return new WP_REST_Response('Webhook processed', 200);
}

function verify_signature($body, $signature) {
  //! It looks like there is no secret key in the webhook settings
  // $options = get_option('planning_center_settings');
  // $webhook_secret = $options['webhook_secret'] ?? '';
  // if(empty($webhook_secret)) {
  //   return false;
  // }

  // $computed_signature = hash_hmac('sha256', json_encode($body), $webhook_secret);
  // return hash_equals($computed_signature, $signature);
  return true;
}
