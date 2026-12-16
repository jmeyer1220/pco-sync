<?php
// Real Action Scheduler (bundled 3.8.2, PCO_REAL_AS=1): recurring schedule rows, running one, lock respected.
require __DIR__ . '/lib.php';
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

update_option('timezone_string', 'America/Chicago');
$pl = PlanningCenterImporter::instance()->plugin();
ok('bundled Action Scheduler loaded (not the test stub)', class_exists('ActionScheduler_Versions') && function_exists('as_schedule_recurring_action'));
$pending = fn($args) => as_get_scheduled_actions(['hook' => Schedule::HOOK, 'args' => $args, 'group' => Schedule::GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING], 'ids');
$clean = function () { as_unschedule_all_actions(Schedule::HOOK); delete_option(Schedule::SIG); delete_option(State::RUNS); delete_option(State::LOCK); };
$clean(); t_reset();
$BASE = ['app_id' => 'id', 'app_secret' => 'S-as', 'sync_enabled' => 1, 'engine' => 'v2', 'schedule_enabled' => 1, 'reconcile_time' => '03:00', 'hourly_delta' => 'auto'];
t_settings($BASE);
$pl->schedule->ensure();
$full = $pending(Schedule::FULL); $delta = $pending(Schedule::DELTA);
ok('one pending daily full and one hourly quick action', count($full) === 1 && count($delta) === 1, count($full) . '/' . count($delta));
$a = ActionScheduler::store()->fetch_action((int) $full[0]);
$schedule = $a->get_schedule();
ok('daily full is a recurring schedule every 86400 s', $schedule instanceof ActionScheduler_IntervalSchedule && $schedule->get_recurrence() === DAY_IN_SECONDS);
$next = $schedule->get_date()->getTimestamp();
ok('first run at 03:00 America/Chicago', wp_date('H:i', $next, new DateTimeZone('America/Chicago')) === '03:00');
$pl->schedule->ensure();
ok('ensure again: still one of each', count($pending(Schedule::FULL)) === 1 && count($pending(Schedule::DELTA)) === 1);
t_settings($BASE + ['webhook_secret' => 'HS']); $pl->schedule->ensure();
ok('webhook secret added: hourly quick sync removed (webhooks primary)', count($pending(Schedule::DELTA)) === 0 && count($pending(Schedule::FULL)) === 1);

// Run the scheduled full action through Action Scheduler's own runner.
t_routes(['~groups/v2/tag_groups~' => ['body' => ['data' => []]], '~groups/v2/groups~' => ['body' => ['data' => [t_group_item('1', 'One')], 'included' => [['type' => 'Enrollment', 'id' => 'e1', 'attributes' => ['status' => 'open']]]]]]);
$id = (int) $pending(Schedule::FULL)[0];
ActionScheduler::runner()->process_action($id, 'scratch-test');
$runs = $pl->state->runs();
ok('processing the action runs the sync (schedule trigger, ok)', count(t_posts('groups')) === 1 && ($runs[0]['trigger'] ?? '') === 'schedule' && ($runs[0]['status'] ?? '') === 'ok');
ok('the action completed and the next daily run was queued', ActionScheduler::store()->get_status($id) === ActionScheduler_Store::STATUS_COMPLETE && count($pending(Schedule::FULL)) === 1);

add_option(State::LOCK, (string) time(), '', 'no');
$id = (int) $pending(Schedule::FULL)[0];
ActionScheduler::runner()->process_action($id, 'scratch-test');
$runs = $pl->state->runs();
ok('with the lock held, the scheduled run is skipped and logged as locked', ($runs[0]['status'] ?? '') === 'locked');
delete_option(State::LOCK);

t_settings(['schedule_enabled' => 0] + $BASE); $pl->schedule->ensure();
ok('schedule off: no pending pco-sync actions', count($pending(Schedule::FULL)) === 0 && count($pending(Schedule::DELTA)) === 0);
$clean(); t_reset(); t_settings([]);
t_done();
