<?php
namespace ArtSpeak\PcoSync\Sync;

if (!defined('ABSPATH')) exit;

// Run lock, delta cursors and the recent-run log (option pco_sync_state / pco_sync_runs, not autoloaded).
final class State {
  const STATE = 'pco_sync_state';
  const RUNS = 'pco_sync_runs';
  const LOCK = 'pco_sync_lock';
  const LOCK_TTL = 900;
  const KEEP_RUNS = 50;

  public function acquire_lock(): bool {
    $now = time();
    $held = (int) get_option(self::LOCK, 0);
    if ($held && $held > $now - self::LOCK_TTL) {
      return false;
    }
    if ($held) {
      delete_option(self::LOCK); // stale lock from a crashed run
    }
    return add_option(self::LOCK, (string) $now, '', 'no');
  }

  public function release_lock(): void {
    delete_option(self::LOCK);
  }

  public function cursor(string $key): string {
    $state = get_option(self::STATE, []);
    return is_array($state) ? (string) ($state[$key] ?? '') : '';
  }

  public function set_cursor(string $key, string $value): void {
    $state = get_option(self::STATE, []);
    $state = is_array($state) ? $state : [];
    $state[$key] = $value;
    update_option(self::STATE, $state, false);
  }

  public function log_run(array $report): void {
    $runs = get_option(self::RUNS, []);
    $runs = is_array($runs) ? $runs : [];
    array_unshift($runs, $report);
    update_option(self::RUNS, array_slice($runs, 0, self::KEEP_RUNS), false);
  }

  public function runs(): array {
    $runs = get_option(self::RUNS, []);
    return is_array($runs) ? $runs : [];
  }
}
