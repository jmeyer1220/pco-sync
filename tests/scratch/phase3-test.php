<?php
// Phase 3: safety-net schedule (Sync\Schedule) and the run hook, on the in-memory Action Scheduler stub.
// Run: tests/scratch/run.sh phase3   (mock responses only; no live calls). Real Action Scheduler: run-as.sh.
require __DIR__ . '/lib.php';
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

update_option('timezone_string', 'America/Chicago');
$pl = PlanningCenterImporter::instance()->plugin();
$sch = $pl->schedule;
$BASE = ['app_id' => 'id', 'app_secret' => 'S-p3', 'sync_enabled' => 1, 'engine' => 'v2', 'schedule_enabled' => 1, 'reconcile_time' => '03:00', 'hourly_delta' => 'auto'];
$store = fn() => (array) ($GLOBALS['as_store'] ?? []);
$find = fn($args) => array_values(array_filter($store(), fn($a) => $a['hook'] === 'pco_sync_run' && $a['args'] === $args));
function p3_reset(array $s): void { t_reset(); $GLOBALS['as_store'] = []; delete_option(Schedule::SIG); t_settings($s); delete_option(State::RUNS); delete_option(State::LOCK); }

// ---------- what gets scheduled ----------
p3_reset(array_merge($BASE, ['webhook_secret' => 'HS']));
$st = $sch->ensure();
ok('webhooks on: daily full scheduled, no hourly quick sync', count($find(Schedule::FULL)) === 1 && count($find(Schedule::DELTA)) === 0 && $st['available'] === true);
ok('daily full: interval one day, group pco-sync', $find(Schedule::FULL)[0]['interval'] === DAY_IN_SECONDS && $find(Schedule::FULL)[0]['group'] === 'pco-sync');
$at = (new DateTimeImmutable('@' . $find(Schedule::FULL)[0]['at']))->setTimezone(new DateTimeZone('America/Chicago'));
ok('daily full: first run at 03:00 site time, in the future', $at->format('H:i') === '03:00' && $find(Schedule::FULL)[0]['at'] > time());
$sch->ensure(); $sch->ensure();
ok('ensure is idempotent (no duplicates)', count($find(Schedule::FULL)) === 1);

p3_reset($BASE);
$sch->ensure();
ok('webhooks off (auto): daily full + hourly quick sync', count($find(Schedule::FULL)) === 1 && count($find(Schedule::DELTA)) === 1 && $find(Schedule::DELTA)[0]['interval'] === HOUR_IN_SECONDS);
t_settings(array_merge($BASE, ['hourly_delta' => 'off'])); $sch->ensure();
ok('hourly "never": quick sync removed, full kept', count($find(Schedule::DELTA)) === 0 && count($find(Schedule::FULL)) === 1);
t_settings(array_merge($BASE, ['hourly_delta' => 'on', 'webhook_secret' => 'HS'])); $sch->ensure();
ok('hourly "always": quick sync even with webhooks on', count($find(Schedule::DELTA)) === 1);
t_settings(array_merge($BASE, ['reconcile_time' => '22:00'])); $sch->ensure();
$at = (new DateTimeImmutable('@' . $find(Schedule::FULL)[0]['at']))->setTimezone(new DateTimeZone('America/Chicago'));
ok('changing the time reschedules (one action, new time)', count($find(Schedule::FULL)) === 1 && $at->format('H:i') === '22:00');
t_settings(['engine' => 'legacy'] + $BASE); $sch->ensure();
ok('1.x compatible engine: daily full only, never a quick sync', count($find(Schedule::FULL)) === 1 && count($find(Schedule::DELTA)) === 0);
t_settings(['schedule_enabled' => 0] + $BASE); $sch->ensure();
ok('schedule off: everything removed', count($find(Schedule::FULL)) === 0 && count($find(Schedule::DELTA)) === 0);
t_settings(['sync_enabled' => 0] + $BASE); $sch->ensure();
ok('master switch off: nothing scheduled', count($store()) === 0);
t_settings($BASE); $sch->ensure();
$sch->clear();
ok('clear (deactivation) removes both', count($store()) === 0 && get_option(Schedule::SIG) === false);
t_settings(['reconcile_time' => 'junk'] + $BASE);
$n = (new DateTimeImmutable('@' . $sch->next_daily()))->setTimezone(new DateTimeZone('America/Chicago'));
ok('bad time falls back to 03:00', $n->format('H:i') === '03:00');
$now = (new DateTimeImmutable('2026-12-15 03:00:30', new DateTimeZone('America/Chicago')))->getTimestamp();
t_settings($BASE);
ok('next_daily at 03:00:30 is tomorrow 03:00', $sch->next_daily($now) === $now - 30 + DAY_IN_SECONDS);
p3_reset(array_merge($BASE, ['webhook_secret' => 'HS'])); delete_option(Schedule::SIG);
$pl->schedule->maybe_ensure();
ok('maybe_ensure schedules when the wanted schedule changed', count($find(Schedule::FULL)) === 1);
$GLOBALS['as_store'] = [];
$pl->schedule->maybe_ensure();
ok('maybe_ensure is cheap when nothing changed (no Action Scheduler calls)', count($store()) === 0);

// ---------- the run hook: master switch, lock, engine ----------
$routes = ['~groups/v2/tag_groups~' => ['body' => ['data' => []]], '~groups/v2/groups~' => ['body' => ['data' => [t_group_item('1', 'One')], 'included' => [['type' => 'Enrollment', 'id' => 'e1', 'attributes' => ['status' => 'open']]]]]];
p3_reset(array_merge($BASE, ['sync_enabled' => 0])); t_routes($routes);
$pl->handle_run_hook('all', 'full', 'schedule');
ok('scheduled run with sync off: nothing happens', empty($GLOBALS['http_log']) && !$pl->state->runs());
p3_reset($BASE); t_routes($routes);
$pl->handle_run_hook('all', 'full', 'schedule');
$runs = $pl->state->runs();
ok('scheduled run: 2.0 engine imports and logs a schedule run', count(t_posts('groups')) === 1 && $runs[0]['trigger'] === 'schedule' && $runs[0]['status'] === 'ok');
p3_reset($BASE); t_routes($routes);
add_option(State::LOCK, (string) time(), '', 'no');
$pl->handle_run_hook('all', 'full', 'schedule');
$runs = $pl->state->runs();
ok('lock held: scheduled run skips, logs "locked", imports nothing', count(t_posts('groups')) === 0 && $runs[0]['status'] === 'locked' && empty($GLOBALS['http_log']));
$GLOBALS['as_store'] = [];
$pl->handle_run_hook('groups', 'full', 'webhook');
ok('lock held: a webhook run is retried a minute later (not lost)', count($find(['groups', 'full', 'webhook_retry'])) === 1 && $find(['groups', 'full', 'webhook_retry'])[0]['at'] >= time() + 50);
delete_option(State::LOCK);
$GLOBALS['as_store'] = [];
$pl->handle_run_hook('all', 'full', 'schedule');
ok('lock released: the next run works', count(t_posts('groups')) === 1);
p3_reset(['engine' => 'legacy'] + $BASE); t_routes($routes);
$pl->handle_run_hook('all', 'full', 'schedule');
$runs = $pl->state->runs();
ok('1.x compatible engine: scheduled full run queues the 1.x import and logs "queued"', (bool) array_filter($GLOBALS['as_calls'], fn($c) => in_array($c[0], ['planning_center_import_groups', 'planning_center_import_single_group'], true)) && $runs[0]['status'] === 'queued');
$GLOBALS['as_calls'] = [];
$pl->handle_run_hook('all', 'delta', 'schedule');
ok('1.x compatible engine: a quick-sync request does nothing', empty($GLOBALS['as_calls']));

// ---------- webhooks stay primary ----------
p3_reset(array_merge($BASE, ['webhook_secret' => 'HS-p3'])); t_routes($routes);
$item = t_group_item('1', 'One');
$raw = t_delivery('groups.v2.events.group.updated', $item);
$res = t_webhook($raw, hash_hmac('sha256', $raw, 'HS-p3'));
ok('webhook delivery queues a debounced quick sync, imports nothing inline', $res->get_status() === 200 && count($find(['groups', 'full', 'webhook'])) === 1 && count(t_posts('groups')) === 0);

t_settings([]); delete_option(Schedule::SIG); $GLOBALS['as_store'] = [];
t_done();
