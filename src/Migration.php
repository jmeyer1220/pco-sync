<?php
namespace ArtSpeak\PcoSync;

use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

if (!defined('ABSPATH')) exit;

// 1.x -> 2.0 settings upgrade. Runs once (option pco_sync_schema), on activation or the first load after it.
// - Picks the preset the old settings match. Legacy keeps the 1.x engine, so harvest.church behaves exactly as before.
// - Schedule and cleanup start OFF; they unlock after a Preview changes run (State cursor preview_at).
// - Credentials, sync on/off, post types and field maps are kept as they are. The unused 1.x frequency is dropped.
final class Migration {
  const SCHEMA_OPTION = 'pco_sync_schema';
  const SCHEMA = 2;
  const LOG_OPTION = 'pco_sync_migration';

  private $settings;
  private $state;
  private $schedule;

  public function __construct(Settings $settings, State $state, Schedule $schedule) {
    $this->settings = $settings;
    $this->state = $state;
    $this->schedule = $schedule;
  }

  public function needed(): bool {
    return (int) get_option(self::SCHEMA_OPTION, 0) < self::SCHEMA;
  }

  // Returns the migration record when it ran, null when nothing was needed.
  public function maybe_run(): ?array {
    if (!$this->needed()) {
      return null;
    }
    $raw = $this->settings->raw();
    $record = ['from' => $raw ? '1.x' : 'new install', 'at' => gmdate('c'), 'to' => PCO_SYNC_VERSION, 'changes' => []];

    if ($raw) {
      $preset = Presets::detect($raw);
      $new = $raw;
      $new['preset'] = $preset;
      if (!isset($raw['engine'])) {
        $new['engine'] = $preset === 'ak' ? 'v2' : 'legacy';
      }
      if ($preset === 'ak') {
        $new = Presets::apply('ak', array_merge($new, ['group_post_type' => $raw['group_post_type'] ?? 'ak_group', 'event_post_type' => $raw['event_post_type'] ?? 'ak_event']));
        // Keep whatever post types the site already used.
        $new['group_post_type'] = $raw['group_post_type'] ?? $new['group_post_type'];
        $new['event_post_type'] = $raw['event_post_type'] ?? $new['event_post_type'];
      }
      $new['schedule_enabled'] = 0;
      $new['cleanup'] = 'off';
      $new['hourly_delta'] = $raw['hourly_delta'] ?? 'auto';
      if (array_key_exists('frequency', $new)) {
        $record['changes'][] = 'Removed the unused 1.x "Import Frequency" (' . sanitize_key((string) $new['frequency']) . '); the 1.x cron never ran.';
        unset($new['frequency']);
      }
      $record['changes'][] = 'Preset: ' . Presets::LABELS[$preset] . '; engine: ' . ($new['engine'] === 'v2' ? '2.0' : '1.x compatible') . '.';
      $record['changes'][] = 'Schedule and cleanup are off until a Preview changes run.';
      $record['preset'] = $preset;
      $this->settings->save($new);
    }

    $this->state->set_cursor('preview_at', '');
    update_option(self::SCHEMA_OPTION, self::SCHEMA, false);
    update_option(self::LOG_OPTION, $record, false);
    $this->schedule->ensure();
    return $record;
  }

  public function record(): array {
    $record = get_option(self::LOG_OPTION, []);
    return is_array($record) ? $record : [];
  }
}
