<?php
namespace ArtSpeak\PcoSync\Auth;

if (!defined('ABSPATH')) exit;

// Separate mutex around OAuth refresh so concurrent processes cannot race on PCO's rotating refresh tokens.
// Uses atomic add_option on pco_sync_token_lock, same pattern as Sync\State::acquire_lock().
final class RefreshLock {
  const LOCK = 'pco_sync_token_lock';
  const LOCK_TTL = 60;
  const WAIT_MAX = 10;

  private $clock;
  private $sleeper;

  public function __construct(?callable $clock = null, ?callable $sleeper = null) {
    $this->clock = $clock ?: function (): int { return time(); };
    $this->sleeper = $sleeper ?: function (int $us): void { usleep($us); };
  }

  public function acquire(): bool {
    $now = (int) call_user_func($this->clock);
    $held = (int) get_option(self::LOCK, 0);
    if ($held && $held > $now - self::LOCK_TTL) {
      return false;
    }
    if ($held) {
      delete_option(self::LOCK); // stale lock from a crashed process
    }
    return (bool) add_option(self::LOCK, (string) $now, '', 'no');
  }

  public function release(): void {
    delete_option(self::LOCK);
  }

  public function is_locked(): bool {
    $now = (int) call_user_func($this->clock);
    $held = (int) get_option(self::LOCK, 0);
    return $held > 0 && $held > $now - self::LOCK_TTL;
  }

  // Polls briefly until another process releases the lock or the wait budget runs out.
  public function wait_for_release(int $max_seconds = self::WAIT_MAX, int $poll_us = 200000): bool {
    $deadline = (int) call_user_func($this->clock) + max(0, $max_seconds);
    $steps = 0;
    $max_steps = max(1, (int) ceil(($max_seconds * 1000000) / max(1, $poll_us)));
    while ($this->is_locked()) {
      if ((int) call_user_func($this->clock) >= $deadline || $steps >= $max_steps) {
        return false;
      }
      call_user_func($this->sleeper, $poll_us);
      $steps++;
    }
    return true;
  }
}
