<?php
// php tests/unit/run.php
require __DIR__ . '/bootstrap.php';

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Mapping\EventMapper;
use ArtSpeak\PcoSync\Mapping\GroupMapper;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Store\Cleanup;

foreach (glob(__DIR__ . '/*Test.php') as $file) {
  echo "\n# " . basename($file) . "\n";
  require $file;
}
echo "\n" . $GLOBALS['t_pass'] . " passed, " . $GLOBALS['t_fail'] . " failed\n";
exit($GLOBALS['t_fail'] ? 1 : 0);
