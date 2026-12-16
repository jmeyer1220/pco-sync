<?php
namespace ArtSpeak\PcoSync\Sync;

use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// The safety net under the webhooks: a recurring Action Scheduler schedule, kept in step with the settings.
// - Daily full sync at the site-local reconcile time (catches anything a webhook missed, and runs cleanup).
// - Hourly quick (delta) sync, 2.0 engine only: "auto" turns it on only when webhooks are off (no webhook secret).
// Every scheduled run goes through Plugin::handle_run_hook, so the run lock and the master switch apply.
final class Schedule {
  const HOOK = 'pco_sync_run';
  const GROUP = 'pco-sync';
  const FULL = ['all', 'full', 'schedule'];
  const DELTA = ['all', 'delta', 'schedule'];
  const SIG = 'pco_sync_schedule_sig';

  private $settings;

  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  public static function available(): bool {
    return function_exists('as_schedule_recurring_action') && function_exists('as_next_scheduled_action') && function_exists('as_unschedule_all_actions');
  }

  // Webhooks count as the primary trigger when the 2.0 engine is on and a webhook secret is set.
  public function webhooks_on(): bool {
    return $this->settings->engine() === 'v2' && $this->settings->webhook_secret() !== '';
  }

  // Which recurring actions should exist right now.
  public function wants(): array {
    $on = $this->settings->sync_enabled() && $this->settings->schedule_enabled();
    $hourly = (string) $this->settings->get('hourly_delta', 'auto');
    $delta = $on && $this->settings->engine() === 'v2' && ($hourly === 'on' || ($hourly === 'auto' && !$this->webhooks_on()));
    return ['full' => $on, 'delta' => $delta];
  }

  // Next occurrence of the reconcile time (HH:MM, site timezone) at least a minute from $now.
  public function next_daily(?int $now = null): int {
    $now = $now ?? time();
    $time = (string) $this->settings->get('reconcile_time', '03:00');
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
      $m = [0, '03', '00'];
    }
    $tz = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
    $at = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime((int) $m[1], (int) $m[2]);
    if ($at->getTimestamp() <= $now + 60) {
      $at = $at->modify('+1 day');
    }
    return $at->getTimestamp();
  }

  public function signature(): string {
    return md5(wp_json_encode([$this->wants(), (string) $this->settings->get('reconcile_time', '03:00')]));
  }

  // Idempotent: schedules what is wanted, removes what is not, and reschedules when the settings changed.
  public function ensure(): array {
    $want = $this->wants();
    if (!self::available()) {
      return ['available' => false] + $want;
    }
    $sig = $this->signature();
    $changed = get_option(self::SIG) !== $sig;
    foreach (['full' => [self::FULL, DAY_IN_SECONDS], 'delta' => [self::DELTA, HOUR_IN_SECONDS]] as $key => [$args, $interval]) {
      $next = as_next_scheduled_action(self::HOOK, $args, self::GROUP);
      if (!$want[$key]) {
        if ($next) {
          as_unschedule_all_actions(self::HOOK, $args, self::GROUP);
        }
        continue;
      }
      if ($next && !$changed) {
        continue;
      }
      if ($next) {
        as_unschedule_all_actions(self::HOOK, $args, self::GROUP);
      }
      $start = $key === 'full' ? $this->next_daily() : time() + HOUR_IN_SECONDS;
      as_schedule_recurring_action($start, $interval, self::HOOK, $args, self::GROUP);
    }
    update_option(self::SIG, $sig, false);
    return ['available' => true] + $want;
  }

  // Cheap check for every admin load: only touches Action Scheduler when the wanted schedule changed.
  public function maybe_ensure(): void {
    if (get_option(self::SIG) !== $this->signature()) {
      $this->ensure();
    }
  }

  // 'full' / 'delta' => unix time of the next run, true when running now, false when not scheduled.
  public function next_runs(): array {
    if (!self::available()) {
      return ['full' => false, 'delta' => false];
    }
    return [
      'full' => as_next_scheduled_action(self::HOOK, self::FULL, self::GROUP),
      'delta' => as_next_scheduled_action(self::HOOK, self::DELTA, self::GROUP),
    ];
  }

  public function clear(): void {
    if (self::available()) {
      as_unschedule_all_actions(self::HOOK, self::FULL, self::GROUP);
      as_unschedule_all_actions(self::HOOK, self::DELTA, self::GROUP);
    }
    delete_option(self::SIG);
  }
}
