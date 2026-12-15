<?php
namespace ArtSpeak\PcoSync\Admin;

use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// 1.x settings screen and its five buttons, moved here unchanged. Phase 4 replaces it with the
// ArtSpeak admin UI kit screens (Overview, Connection, What to sync, Mapping, Schedule, Activity).
final class SettingsPage {
  const SLUG = 'planning-center-importer';
  const ACTIONS = [
    'planning_center_create_taxonomies',
    'planning_center_manual_import',
    'planning_center_manual_tag_assignment',
    'planning_center_manual_tag_import',
    'planning_center_manual_event_import',
  ];

  private $settings;
  private $handlers;

  // $handlers: action name => callable, run after the capability and nonce checks.
  public function __construct(Settings $settings, array $handlers) {
    $this->settings = $settings;
    $this->handlers = $handlers;
  }

  public function add_page(): void {
    add_options_page('Planning Center Importer', 'Planning Center Importer', 'manage_options', self::SLUG, [$this, 'render']);
  }

  public function register(): void {
    register_setting(Settings::OPTION, Settings::OPTION, [
      'sanitize_callback' => [$this->settings, 'sanitize'],
    ]);
  }

  public function render(): void {
    $option_name = Settings::OPTION;
    ?>
      <div class="wrap">
        <h1>Planning Center Importer</h1>
        <form method="post" action="options.php">
          <?php
            settings_fields('planning_center_settings');
            $options = get_option($option_name);
            $settings = $this->settings->all();
          ?>
          <table class="form-table">
            <tr valign="top">
              <th scope="row">API Application ID</th>
              <td><input type="text" name="<?php echo $option_name; ?>[app_id]" value="<?php echo esc_attr($options['app_id'] ?? ''); ?>"/></td>
            </tr>
            <tr valign="top">
              <th scope="row">API Secret</th>
              <td><input type="password" name="<?php echo $option_name; ?>[app_secret]" value="<?php echo esc_attr($options['app_secret'] ?? ''); ?>"/></td>
            </tr>
            <tr valign="top">
              <th scope="row">Import Frequency</th>
              <td>
                <select name="<?php echo $option_name; ?>[frequency]">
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
                  name="<?php echo $option_name; ?>[webhook_secret]" 
                  value="<?php echo esc_attr($options['webhook_secret'] ?? ''); ?>"/>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Enable Sync</th>
              <td>
                <input type="checkbox" 
                  name="<?php echo $option_name; ?>[sync_enabled]" 
                  value="1" 
                  <?php checked($options['sync_enabled'] ?? false); ?>/>
                <span class="description">Enable automatic sync with Planning Center</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Group Post Type</th>
              <td>
                <input type="text" name="<?php echo $option_name; ?>[group_post_type]" value="<?php echo esc_attr($settings['group_post_type']); ?>"/>
                <span class="description">Default: groups. Living Springs: ak_group.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Event Post Type</th>
              <td>
                <input type="text" name="<?php echo $option_name; ?>[event_post_type]" value="<?php echo esc_attr($settings['event_post_type']); ?>"/>
                <span class="description">Default: events. Living Springs: ak_event.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Living Springs Fields</th>
              <td>
                <input type="checkbox"
                  name="<?php echo $option_name; ?>[use_source_meta]"
                  value="1"
                  <?php checked(!empty($settings['use_source_meta'])); ?>/>
                <span class="description">Match posts on ak_source_system / ak_source_id and write the ak_event_* and ak_source_* fields. Off keeps the original group-id, instance-id and start-time meta.</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Import Events</th>
              <td>
                <input type="checkbox"
                  name="<?php echo $option_name; ?>[import_events]"
                  value="1"
                  <?php checked(!empty($settings['import_events'])); ?>/>
                <span class="description">Queue event imports with the group import. Off by default (the events import has been switched off in this plugin).</span>
              </td>
            </tr>
            <tr valign="top">
              <th scope="row">Group Field Map</th>
              <td>
                <textarea rows="5" cols="50" name="<?php echo $option_name; ?>[group_field_map]"><?php echo esc_textarea($settings['group_field_map']); ?></textarea>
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

  // The buttons start imports and write posts: administrators only, and only from the settings page form.
  public function handle_post(): void {
    $requested = false;
    foreach (self::ACTIONS as $action) {
      if (isset($_POST[$action])) {
        $requested = true;
        break;
      }
    }
    if (!$requested) {
      return;
    }
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('You do not have permission to do this.'), '', ['response' => 403]);
    }
    check_admin_referer('planning_center_admin_action');

    $notices = [
      'planning_center_manual_import' => 'Manual import completed successfully.',
      'planning_center_manual_tag_assignment' => 'Manual tag assignment completed successfully.',
      'planning_center_manual_tag_import' => 'Manual tag import completed successfully.',
      'planning_center_manual_event_import' => 'Manual event import completed successfully.',
    ];
    foreach (self::ACTIONS as $action) {
      if (!isset($_POST[$action])) {
        continue;
      }
      error_log('Planning Center Importer: ' . $action . ' initiated.');
      if (isset($this->handlers[$action])) {
        call_user_func($this->handlers[$action]);
      }
      if (isset($notices[$action])) {
        $message = $notices[$action];
        add_action('admin_notices', function () use ($message) {
          echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
        });
      }
    }
  }
}
