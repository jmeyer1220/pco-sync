<?php
namespace ArtSpeak\PcoSync\Admin;

if (!defined('ABSPATH')) exit;

// Loads the ArtSpeak admin UI kit (ArtSpeak\Framework\UI\*). Standalone: when the ArtSpeak Framework
// plugin or another ArtSpeak plugin already loaded the kit, that copy is used; otherwise the vendored
// copy in vendor/artspeak-admin-ui/ (kept unmodified; change the kit upstream first).
final class Kit {
  public static function load(string $plugin_file): bool {
    if (class_exists('\ArtSpeak\Framework\UI\Panel')) {
      return true;
    }
    if (!defined('ARTSPEAK_FRAMEWORK_PATH')) {
      define('ARTSPEAK_FRAMEWORK_PATH', plugin_dir_path($plugin_file) . 'vendor/artspeak-admin-ui/');
      define('ARTSPEAK_FRAMEWORK_URL', plugin_dir_url($plugin_file) . 'vendor/artspeak-admin-ui/');
    }
    $loader = ARTSPEAK_FRAMEWORK_PATH . 'ui/load.php';
    if (!is_readable($loader)) {
      return false;
    }
    require_once $loader;
    return class_exists('\ArtSpeak\Framework\UI\Panel');
  }
}
