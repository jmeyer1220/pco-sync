<?php
// Seeds the scratch site for screenshots: AK preset, cached church vocabulary, real runs and a preview, all from mocks.
require __DIR__ . '/../scratch/lib.php';
use ArtSpeak\PcoSync\Migration;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Sync\State;
use ArtSpeak\PcoSync\Sync\Schedule;
update_option('timezone_string', 'America/Chicago');
$pl = PlanningCenterImporter::instance()->plugin();
t_reset();
as_unschedule_all_actions(Schedule::HOOK);
foreach ([State::STATE, State::RUNS, State::LOCK, Schedule::SIG, Migration::SCHEMA_OPTION, Migration::LOG_OPTION] as $o) delete_option($o);
$admin = ($u = get_user_by('login', 'pcoadmin')) ? $u->ID : wp_insert_user(['user_login' => 'pcoadmin', 'user_pass' => 'x-scratch-pw', 'role' => 'administrator']);
wp_set_password('x-scratch-pw', $admin);
wp_set_current_user($admin);
delete_option(Settings::OPTION);
add_option(Settings::OPTION, ['app_id' => 'scratch-app-id', 'app_secret' => 'scratch-secret-not-real', 'group_post_type' => 'ak_group', 'event_post_type' => 'ak_event', 'use_source_meta' => 1, 'import_events' => 1, 'sync_enabled' => 1, 'frequency' => 'hourly']);
$pl->migration->maybe_run();
$o = get_option(Settings::OPTION);
$o['webhook_secret'] = 'scratch-hook-not-real';
$o['group_rules'] = ['enrollment_open' => true];
$o['group_filters'] = [
  ['source' => 'tag_group:10', 'taxonomy' => 'ak_audience', 'pco_name' => 'Life Stage', 'term_labels' => ['Young Adults' => '20s & 30s']],
  ['source' => 'tag_group:11', 'taxonomy' => 'ak_campus', 'pco_name' => 'Campus'],
  ['source' => 'group_type', 'taxonomy' => 'ak_ministry_area', 'pco_name' => 'Group type', 'term_labels' => ['Small Groups' => 'Life Groups']],
];
$o['event_filters'] = [['source' => 'tag_group:20', 'taxonomy' => 'ak_audience', 'pco_name' => 'Audience']];
$pl->settings->save($o);

$tg = ['groups' => ['10' => 'Life Stage', '11' => 'Campus', '12' => 'Topic'], 'tags' => [
  '2' => ['name' => 'Young Adults', 'tag_group_id' => '10', 'tag_group' => 'Life Stage'], '3' => ['name' => 'Families', 'tag_group_id' => '10', 'tag_group' => 'Life Stage'], '5' => ['name' => 'Seniors', 'tag_group_id' => '10', 'tag_group' => 'Life Stage'],
  '4' => ['name' => 'North', 'tag_group_id' => '11', 'tag_group' => 'Campus'], '6' => ['name' => 'Downtown', 'tag_group_id' => '11', 'tag_group' => 'Campus'],
  '7' => ['name' => 'Bible Study', 'tag_group_id' => '12', 'tag_group' => 'Topic'], '8' => ['name' => 'Recovery', 'tag_group_id' => '12', 'tag_group' => 'Topic']]];
set_transient(TagMap::cache_key('groups'), $tg, DAY_IN_SECONDS);
set_transient(TagMap::cache_key('calendar'), ['groups' => ['20' => 'Audience'], 'tags' => ['c1' => ['name' => 'Everyone', 'tag_group_id' => '20', 'tag_group' => 'Audience'], 'c2' => ['name' => 'Students', 'tag_group_id' => '20', 'tag_group' => 'Audience']]], DAY_IN_SECONDS);
set_transient('pco_sync_grouptypes', ['gt1' => 'Small Groups', 'gt2' => 'Classes', 'gt3' => 'Serve Teams'], DAY_IN_SECONDS);

$g = function ($id, $name, $sched, $tags, $type = 'gt1') {
  return ['type' => 'Group', 'id' => $id, 'attributes' => ['name' => $name, 'description' => "<p>$name meets to read, pray and share a meal.</p>", 'schedule' => $sched, 'public_church_center_web_url' => "https://church.example/groups/$id", 'visibility' => 'public', 'tag_ids' => $tags, 'memberships_count' => 8],
    'relationships' => ['enrollment' => ['data' => ['type' => 'Enrollment', 'id' => "e$id"]], 'group_type' => ['data' => ['type' => 'GroupType', 'id' => $type]]]];
};
$inc = function ($ids) { $out = []; foreach ($ids as $id) $out[] = ['type' => 'Enrollment', 'id' => "e$id", 'attributes' => ['status' => 'open']]; $out[] = ['type' => 'GroupType', 'id' => 'gt1', 'attributes' => ['name' => 'Small Groups']]; return $out; };
$ev = ['data' => [
  ['type' => 'EventInstance', 'id' => 'i1', 'attributes' => ['starts_at' => '2027-01-10T15:00:00Z', 'ends_at' => '2027-01-10T16:00:00Z', 'location' => 'Main Auditorium', 'church_center_url' => 'https://church.example/calendar/i1'], 'relationships' => ['event' => ['data' => ['type' => 'Event', 'id' => 'ev1']], 'tags' => ['data' => [['type' => 'Tag', 'id' => 'c1']]]]],
], 'included' => [['type' => 'Event', 'id' => 'ev1', 'attributes' => ['name' => 'Sunday Gathering', 'description' => 'Worship', 'visible_in_church_center' => true, 'registration_url' => '']]]];
$routes1 = [
  '~groups/v2/groups~' => ['body' => ['data' => [$g('101', 'North Young Adults', 'Tuesdays 7pm', ['2', '4']), $g('102', 'Downtown Families', 'Sundays 5pm', ['3', '6']), $g('103', 'Seniors Bible Study', 'Wednesdays 10am', ['5', '7'])], 'included' => $inc(['101', '102', '103'])]],
  '~calendar/v2/event_instances~' => ['body' => $ev],
];
t_routes($routes1);
$pl->runner->run('all', 'full', false, 'manual');
$pl->state->set_cursor('webhook_last', gmdate('c', time() - 3 * HOUR_IN_SECONDS));
$pl->runner->run('groups', 'full', false, 'webhook');
// A later webhook run that could not read events (shows an error row).
t_routes(['~groups/v2/groups~' => $routes1['~groups/v2/groups~']]);
$pl->runner->run('events', 'delta', false, 'webhook');
// Preview: one renamed with a new time, one removed in Planning Center, one new.
t_routes([
  '~groups/v2/groups~' => ['body' => ['data' => [$g('101', 'North Young Adults', 'Thursdays 7pm', ['2', '4']), $g('102', 'Downtown Families & Kids', 'Sundays 5pm', ['3', '6']), $g('104', 'Recovery Group', 'Mondays 6:30pm', ['8', '4'])], 'included' => $inc(['101', '102', '104'])]],
  '~calendar/v2/event_instances~' => ['body' => $ev],
]);
$report = $pl->preview();
// After that first preview the site owner turns on the schedule and cleanup, then previews again.
$pl->settings->save(array_merge($pl->settings->raw(), ['schedule_enabled' => 1, 'cleanup' => 'trash']));
$report = $pl->preview();
set_transient('pco_sync_preview_' . $admin, $report, DAY_IN_SECONDS);
$pl->schedule->ensure();
echo "seeded: runs=" . count($pl->state->runs()) . " preview changes=" . count($report['changes']) . " next=" . json_encode($pl->schedule->next_runs()) . "\n";
