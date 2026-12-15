<?php
// Class loader for ArtSpeak\PcoSync\* (src/Foo/Bar.php => ArtSpeak\PcoSync\Foo\Bar). No Composer needed.
if (!defined('ABSPATH')) exit;

spl_autoload_register(function ($class) {
  $prefix = 'ArtSpeak\\PcoSync\\';
  if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
    return;
  }
  $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
  if (is_readable($file)) {
    require_once $file;
  }
});
