<?php
// Plain-PHP unit test bootstrap: just enough WordPress stubs for the pure classes in src/. No database, no HTTP.
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');

$GLOBALS['wp_options'] = [];
$GLOBALS['wp_options_autoload'] = [];
$GLOBALS['wp_filters'] = [];
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['wp_options']) ? $GLOBALS['wp_options'][$name] : $default; }
function add_option($name, $value = '', $deprecated = '', $autoload = 'yes') { if (array_key_exists($name, $GLOBALS['wp_options'])) return false; $GLOBALS['wp_options'][$name] = $value; $GLOBALS['wp_options_autoload'][$name] = $autoload; return true; }
function update_option($name, $value, $autoload = null) { $GLOBALS['wp_options'][$name] = $value; if ($autoload !== null) $GLOBALS['wp_options_autoload'][$name] = $autoload; return true; }
function delete_option($name) { unset($GLOBALS['wp_options'][$name], $GLOBALS['wp_options_autoload'][$name]); return true; }
function wp_salt($scheme = 'auth') { return 'unit-test-salt-' . $scheme; }
function apply_filters($tag, $value) { foreach (($GLOBALS['wp_filters'][$tag] ?? []) as $fn) { $value = $fn($value); } return $value; }
function home_url($path = '') { return 'https://church.example.org' . $path; }
function wp_get_environment_type() { return 'production'; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_textarea_field($s) { return trim((string) $s); }
function sanitize_title($s) { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $s)), '-'); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_json_encode($v) { return json_encode($v); }
if (!defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
if (!defined('HOUR_IN_SECONDS')) define('HOUR_IN_SECONDS', 3600);
function wp_timezone() { return new DateTimeZone('America/Chicago'); }
function error_log_capture() { return $GLOBALS['logs'] ?? []; }
class WP_Error { private $m; public function __construct($c = '', $m = '') { $this->m = $m; } public function get_error_message() { return $this->m; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function wp_remote_retrieve_header($r, $name) {
  foreach (($r['headers'] ?? []) as $k => $v) { if (strtolower((string) $k) === strtolower($name)) return $v; }
  return '';
}
ini_set('error_log', '/dev/null');

require __DIR__ . '/../../src/autoload.php';

$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok(string $name, $cond, string $detail = ''): void {
  if ($cond) { $GLOBALS['t_pass']++; echo "PASS $name\n"; }
  else { $GLOBALS['t_fail']++; echo "FAIL $name" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}
// Fake PCO transport: $routes is a list of [regex, response|callable]; records every call.
function fake_transport(array $routes, array &$log): callable {
  return function ($url, $args) use ($routes, &$log) {
    $log[] = ['url' => $url, 'headers' => $args['headers'] ?? []];
    foreach ($routes as $route) {
      if (preg_match($route[0], $url)) {
        $res = is_callable($route[1]) ? $route[1]($url, count($log)) : $route[1];
        if ($res instanceof WP_Error) return $res;
        return ['response' => ['code' => $res['code'] ?? 200], 'headers' => $res['headers'] ?? [], 'body' => is_string($res['body'] ?? null) ? $res['body'] : json_encode($res['body'] ?? [])];
      }
    }
    return new WP_Error('no_route', 'no route ' . $url);
  };
}
