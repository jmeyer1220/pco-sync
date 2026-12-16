<?php
/*
Plugin Name: PCO screenshot environment (scratch WordPress only)
*/
if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);
add_filter('automatic_updater_disabled', '__return_true');
add_filter('action_scheduler_allow_async_request_runner', '__return_false');
add_action('init', function () {
  foreach (['ak_audience' => ['Audience', ['ak_group', 'ak_event']], 'ak_ministry_area' => ['Ministry Area', ['ak_group']]] as $tax => [$label, $types]) {
    if (!taxonomy_exists($tax)) register_taxonomy($tax, $types, ['label' => $label, 'public' => true, 'show_ui' => true]);
  }
}, 6);
// Core update nags are noise in the screenshots (scratch WordPress is pinned).
add_action('admin_init', function () { remove_action('admin_notices', 'update_nag', 3); remove_action('network_admin_notices', 'update_nag', 3); remove_action('admin_notices', 'maintenance_nag', 10); });
