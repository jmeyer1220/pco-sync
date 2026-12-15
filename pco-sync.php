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
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public function import_data() {
        $options = get_option($this->option_name);
        if (empty($options['app_id']) || empty($options['app_secret'])) {
            return;
        }

        // Schedule group import using Action Scheduler
        as_enqueue_async_action('planning_center_import_groups', [$options]);

        // Schedule event import using Action Scheduler
        as_enqueue_async_action('planning_center_import_events', [$options]);
    }

    public function register_custom_post_types() {
        // Register Events post type
        if (!post_type_exists('event')) {
            register_post_type('event', [
                'label' => 'Events',
                'public' => true,
                'supports' => ['title', 'editor', 'thumbnail'],
                'has_archive' => true,
                'rewrite' => ['slug' => 'events'],
            ]);
        }

        // Register Groups post type
        if (!post_type_exists('group')) {
            register_post_type('group', [
                'label' => 'Groups',
                'public' => true,
                'supports' => ['title', 'editor', 'thumbnail'],
                'has_archive' => true,
                'rewrite' => ['slug' => 'groups'],
            ]);
        }
    }

    private function fetch_and_process_data($endpoint, $options, $type) {
        $page = 1;
        $per_page = 100;
        $has_more = true;

        while ($has_more) {
            $response = wp_remote_get($endpoint, [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
                ],
                'body' => [
                    'page' => $page,
                    'per_page' => $per_page,
                ],
            ]);

            if (is_wp_error($response)) {
                return;
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);

            if (empty($data['data'])) {
                $has_more = false;
            } else {
                $this->batch_process_data($data['data'], $type);
                $page++;
            }
        }
    }

    private function batch_process_data($items, $type) {
        foreach ($items as $item) {
            if ($type == 'group') {
                $this->process_group($item);
            } elseif ($type == 'event') {
                $this->process_event($item);
            }
        }
    }

    private function process_group($item) {
        $group_id = $item['id'];
        $group_title = $item['attributes']['name'];
        $group_description = $item['attributes']['description'] ?? '';
        $contact_email = $item['attributes']['contact_email'] ?? '';
        $schedule = $item['attributes']['schedule'] ?? '';
        $memberships_count = $item['attributes']['memberships_count'] ?? '';
        $header_image = $item['attributes']['header_image']['original'] ?? '';

        // Insert or update group post
        $post_id = $this->insert_or_update_post('group', $group_id, $group_title, $group_description);

        // Update group meta fields
        update_post_meta($post_id, 'group-id', $group_id);
        update_post_meta($post_id, 'contact-email', $contact_email);
        update_post_meta($post_id, 'schedule', $schedule);
        update_post_meta($post_id, 'memberships-count', $memberships_count);
        update_post_meta($post_id, 'header-image', $header_image);

        // Process tags for group
        if (!empty($item['relationships']['tags']['data'])) {
            $this->process_tags($item['relationships']['tags']['data'], $post_id, 'group');
        }
    }

    private function process_event($item) {
        $event_id = $item['id'];
        $event_title = $item['attributes']['name'];
        $event_description = $item['attributes']['description'] ?? '';
        $approval_status = $item['attributes']['approval_status'] ?? '';
        $sign_up_link = $item['attributes']['registration_url'] ?? '';
        $image_url = $item['attributes']['image_url'] ?? '';

        // Insert or update event post
        $post_id = $this->insert_or_update_post('event', $event_id, $event_title, $event_description);

        // Update event meta fields
        update_post_meta($post_id, 'event-id', $event_id);
        update_post_meta($post_id, 'approval-status', $approval_status);
        update_post_meta($post_id, 'sign-up-form-link', $sign_up_link);
        update_post_meta($post_id, 'image_url', $image_url);

        // Fetch event instances to get start and end times
        $this->fetch_event_instances($event_id, $post_id);

        // Process tags for event
        if (!empty($item['relationships']['tags']['data'])) {
            $this->process_tags($item['relationships']['tags']['data'], $post_id, 'event');
        }
    }

    private function fetch_event_instances($event_id, $post_id) {
        $options = get_option($this->option_name);
        $endpoint = "https://api.planningcenteronline.com/calendar/v2/events/{$event_id}/event_instances";
        $response = wp_remote_get($endpoint, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($options['app_id'] . ':' . $options['app_secret']),
            ],
        ]);

        if (is_wp_error($response)) {
            return;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($data['data'])) {
            $instance = $data['data'][0]; // Only process the first instance for simplicity
            $start_time = $instance['attributes']['starts_at'] ?? '';
            $end_time = $instance['attributes']['ends_at'] ?? '';

            // Update event instance meta fields
            update_post_meta($post_id, 'start-time', $start_time);
            update_post_meta($post_id, 'end-time', $end_time);
        }
    }

    private function process_tags($tags, $post_id, $post_type) {
        foreach ($tags as $tag) {
            $tag_name = $tag['attributes']['name'];
            $tag_group = $tag['attributes']['tag_group'];

            // Create or get taxonomy term
            $taxonomy = sanitize_title($tag_group);
            if (!taxonomy_exists($taxonomy)) {
                register_taxonomy($taxonomy, ['group', 'event'], [
                    'label' => ucfirst($tag_group),
                    'public' => true,
                    'rewrite' => ['slug' => $taxonomy],
                    'hierarchical' => false,
                ]);
            }

            // Add the term to the post
            wp_set_object_terms($post_id, $tag_name, $taxonomy, true);
        }
    }

    private function insert_or_update_post($post_type, $external_id, $title, $content) {
        $existing_post = get_posts([
            'post_type' => $post_type,
            'meta_key' => $post_type . '-id',
            'meta_value' => $external_id,
            'posts_per_page' => 1,
        ]);

        if ($existing_post) {
            $post_id = $existing_post[0]->ID;
            wp_update_post([
                'ID' => $post_id,
                'post_title' => $title,
                'post_content' => $content,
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
}

new PlanningCenterImporter();

// Schedule cron event
if (!wp_next_scheduled('planning_center_import_event_groups')) {
    $options = get_option('planning_center_settings');
    $frequency = $options['frequency'] ?? 'daily';
    wp_schedule_event(time(), $frequency, 'planning_center_import_event_groups');
}

// Clear cron event on deactivation
register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('planning_center_import_event_groups');
});

// Action Scheduler hooks
add_action('planning_center_import_groups', function($options) {
    (new PlanningCenterImporter())->import_groups($options);
});

add_action('planning_center_import_events', function($options) {
    (new PlanningCenterImporter())->import_events($options);
});