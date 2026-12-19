<?php
namespace ArtSpeak\PcoSync\Sync;

use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Webhook\Manager;

if (!defined('ABSPATH')) exit;

// The safety net under the webhooks: a recurring Action Scheduler schedule, kept in step with the settings.
// - Daily full sync at the site-local reconcile time (catches anything a webhook missed, and runs cleanup).
// - Hourly quick (delta) sync, 2.0 engine only: "auto" covers Groups + Events when webhooks are off,
//   and stays active for Events when Groups webhooks are on (PCO Calendar has no event.* / event_instance.* webhooks).
// Every scheduled run goes through Plugin::handle_run_hook, so the run lock and the master switch apply.
final class Schedule {
  const HOOK = 'pco_sync_run';
  const GROUP = 'pco-sync';
  const FULL = ['all', 'full', 'schedule'];
  const DELTA = ['all', 'delta', 'schedule'];
  const DELTA_EVENTS = ['events', 'delta', 'schedule'];
  const SIG = 'pco_sync_schedule_sig';

  private $settings;

  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  public static function available(): bool {
    return function_exists('as_schedule_recurring_action') && function_exists('as_next_scheduled_action') && function_exists('as_unschedule_all_actions');
  }

  // Webhooks count as active when the 2.0 engine is on and either managed webhooks are active or a legacy secret is set.
  public function webhooks_on(): bool {
    return $this->settings->engine() === 'v2' && (Manager::has_active_stored() || $this->settings->webhook_secret() !== '');
  }

  // Which kind the hourly quick sync should run ('all', 'events', or '' when not wanted).
  public function delta_kind(): string {
    if ($this->settings->engine() !== 'v2') {
      return '';
    }
    $hourly = (string) $this->settings->get('hourly_delta', 'auto');
    if ($hourly === 'off') {
      return '';
    }
    if ($hourly === 'on') {
      return 'all';
    }
    if (!$this->webhooks_on()) {
      return 'all';
    }
    return $this->settings->import_events() ? 'events' : '';
  }

  // Which recurring actions should exist right now.
  public function wants(): array {
    $on = $this->settings->sync_enabled() && $this->settings->schedule_enabled();
    $delta = $on && $this->delta_kind() !== '';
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
    return md5(wp_json_encode([$this->wants(), $this->delta_kind(), (string) $this->settings->get('reconcile_time', '03:00')]));
  }

  // Idempotent: schedules what is wanted, removes what is not, and reschedules when the settings changed.
  public function ensure(): array {
    $want = $this->wants();
    if (!self::available()) {
      return ['available' => false] + $want;
    }
    $sig = $this->signature();
    $changed = get_option(self::SIG) !== $sig;

    // Daily full sync.
    $next_full = as_next_scheduled_action(self::HOOK, self::FULL, self::GROUP);
    if (!$want['full']) {
      if ($next_full) {
        as_unschedule_all_actions(self::HOOK, self::FULL, self::GROUP);
      }
    } elseif (!$next_full || $changed) {
      if ($next_full) {
        as_unschedule_all_actions(self::HOOK, self::FULL, self::GROUP);
      }
      as_schedule_recurring_action($this->next_daily(), DAY_IN_SECONDS, self::HOOK, self::FULL, self::GROUP);
    }

    // Hourly quick sync (either 'all' or 'events').
    $dk = $this->delta_kind();
    $active_args = $dk === 'events' ? self::DELTA_EVENTS : self::DELTA;
    $other_args = $dk === 'events' ? self::DELTA : self::DELTA_EVENTS;

    if (as_next_scheduled_action(self::HOOK, $other_args, self::GROUP)) {
      as_unschedule_all_actions(self::HOOK, $other_args, self::GROUP);
    }
    $next_delta = as_next_scheduled_action(self::HOOK, $active_args, self::GROUP);
    if (!$want['delta']) {
      if ($next_delta) {
        as_unschedule_all_actions(self::HOOK, $active_args, self::GROUP);
      }
    } elseif (!$next_delta || $changed) {
      if ($next_delta) {
        as_unschedule_all_actions(self::HOOK, $active_args, self::GROUP);
      }
      as_schedule_recurring_action(time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, $active_args, self::GROUP);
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
    $delta = as_next_scheduled_action(self::HOOK, self::DELTA, self::GROUP);
    if (!$delta) {
      $delta = as_next_scheduled_action(self::HOOK, self::DELTA_EVENTS, self::GROUP);
    }
    return [
      'full' => as_next_scheduled_action(self::HOOK, self::FULL, self::GROUP),
      'delta' => $delta,
    ];
  }

  public function clear(): void {
    if (self::available()) {
      as_unschedule_all_actions(self::HOOK, self::FULL, self::GROUP);
      as_unschedule_all_actions(self::HOOK, self::DELTA, self::GROUP);
      as_unschedule_all_actions(self::HOOK, self::DELTA_EVENTS, self::GROUP);
    }
    delete_option(self::SIG);
  }
}
