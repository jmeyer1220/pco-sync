<?php
/*
Plugin Name: PCO Test Mock (scratch WordPress only)
Description: Stubs Action Scheduler and answers every Planning Center HTTP request from $GLOBALS['pco_mock']. No live calls.
*/
// PCO_REAL_AS=1 (tests/scratch/run-as.sh): no stubs, so the plugin loads its bundled Action Scheduler.
if (!getenv('PCO_REAL_AS')) {
if (!class_exists('ActionScheduler')) { class ActionScheduler {} }
if (!function_exists('as_enqueue_async_action')) {
  function as_enqueue_async_action($hook, $args = [], $group = '') { $GLOBALS['as_calls'][] = [$hook, $args]; return 1; }
}
// In-memory recurring / single actions (one process only), enough for Sync\Schedule and Plugin::queue_run.
if (!function_exists('as_schedule_recurring_action')) {
  function as_schedule_recurring_action($ts, $interval, $hook, $args = [], $group = '') { $GLOBALS['as_store'][] = ['hook' => $hook, 'args' => $args, 'group' => $group, 'at' => $ts, 'interval' => $interval]; $GLOBALS['as_calls'][] = [$hook, $args, 'recurring']; return count($GLOBALS['as_store']); }
  function as_schedule_single_action($ts, $hook, $args = [], $group = '') { $GLOBALS['as_store'][] = ['hook' => $hook, 'args' => $args, 'group' => $group, 'at' => $ts, 'interval' => 0]; $GLOBALS['as_calls'][] = [$hook, $args]; return count($GLOBALS['as_store']); }
  function as_next_scheduled_action($hook, $args = null, $group = '') {
    foreach ((array) ($GLOBALS['as_store'] ?? []) as $a) if ($a['hook'] === $hook && ($args === null || $a['args'] === $args) && ($group === '' || $a['group'] === $group)) return $a['at'];
    return false;
  }
  function as_has_scheduled_action($hook, $args = null, $group = '') { return as_next_scheduled_action($hook, $args, $group) !== false; }
  function as_unschedule_all_actions($hook, $args = [], $group = '') {
    $GLOBALS['as_store'] = array_values(array_filter((array) ($GLOBALS['as_store'] ?? []), fn($a) => !($a['hook'] === $hook && $a['args'] === $args && ($group === '' || $a['group'] === $group))));
  }
}
}
// Living Springs post types, as the site registers them (scratch only).
add_action('init', function() {
  foreach (['ak_group' => 'Groups', 'ak_event' => 'Events'] as $pt => $label) {
    if (!post_type_exists($pt)) register_post_type($pt, ['label' => $label, 'public' => true, 'supports' => ['title', 'editor']]);
  }
  if (!taxonomy_exists('ak_campus')) register_taxonomy('ak_campus', ['ak_group', 'ak_event'], ['label' => 'Campus']);
}, 5);
add_filter('pre_http_request', function($pre, $args, $url) {
  if (strpos($url, 'planningcenteronline.com') === false) return $pre;
  $GLOBALS['http_log'][] = ['url' => $url, 'auth' => $args['headers']['Authorization'] ?? ''];
  $fn = $GLOBALS['pco_mock'] ?? null;
  $res = $fn ? $fn($url) : null;
  if ($res === null) return new WP_Error('mock_no_route', 'No mock route for ' . $url);
  if (is_wp_error($res)) return $res;
  return [
    'headers' => [], 'cookies' => [], 'filename' => null,
    'body' => is_string($res['body']) ? $res['body'] : json_encode($res['body']),
    'response' => ['code' => $res['code'] ?? 200, 'message' => 'OK'],
  ];
}, 10, 3);
