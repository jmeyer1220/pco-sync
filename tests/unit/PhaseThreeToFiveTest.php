<?php
// Pure logic for Phases 3-5: schedule wants and times, screen forms, presets. No WordPress, no HTTP.
use ArtSpeak\PcoSync\Admin\Forms;
use ArtSpeak\PcoSync\Presets;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Sync\Schedule;

$set = function (array $o) { $GLOBALS['wp_options']['planning_center_settings'] = $o; };
$sch = new Schedule(new Settings());
$on = ['sync_enabled' => 1, 'schedule_enabled' => 1, 'engine' => 'v2'];
$set($on);
ok('schedule: webhooks off => full + hourly quick (auto)', $sch->wants() === ['full' => true, 'delta' => true]);
$set($on + ['webhook_secret' => 'x']);
ok('schedule: webhooks on => full only (webhooks primary)', $sch->wants() === ['full' => true, 'delta' => false]);
$set($on + ['webhook_secret' => 'x', 'hourly_delta' => 'on']);
ok('schedule: hourly "always" overrides', $sch->wants()['delta'] === true);
$set(['engine' => 'legacy'] + $on);
ok('schedule: 1.x engine never gets a quick sync', $sch->wants() === ['full' => true, 'delta' => false]);
$set(['schedule_enabled' => 0] + $on);
ok('schedule: off => nothing', $sch->wants() === ['full' => false, 'delta' => false]);
$set(['sync_enabled' => 0] + $on);
ok('schedule: master switch off => nothing', $sch->wants() === ['full' => false, 'delta' => false]);
$set($on + ['reconcile_time' => '03:00']);
$t = (new DateTimeImmutable('2026-03-08 01:30', new DateTimeZone('America/Chicago')))->getTimestamp(); // DST starts 02:00 that day
ok('schedule: next 03:00 across the DST change is 03:00 CDT', (new DateTimeImmutable('@' . $sch->next_daily($t)))->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d H:i T') === '2026-03-08 03:00 CDT');
ok('schedule: signature changes with the time', $sch->signature() !== (function () use ($set, $on, $sch) { $set($on + ['reconcile_time' => '04:00']); return $sch->signature(); })());

[$s, $n] = Forms::apply('schedule', ['schedule_enabled' => '1', 'cleanup' => 'trash', 'reconcile_time' => '25:00', 'hourly_delta' => 'sometimes'], [], ['previewed' => false]);
ok('forms: schedule gated before a preview, bad time and mode fall back', $s['schedule_enabled'] === 0 && $s['cleanup'] === 'off' && $s['reconcile_time'] === '03:00' && $s['hourly_delta'] === 'auto' && $n[0][0] === 'error');
[$s, $n] = Forms::apply('schedule', ['schedule_enabled' => '1', 'cleanup' => 'trash', 'reconcile_time' => '05:00'], [], ['previewed' => true]);
ok('forms: allowed after a preview', $s['schedule_enabled'] === 1 && $s['cleanup'] === 'trash' && !$n);
[$s] = Forms::apply('connection', ['app_secret' => '', 'webhook_secret' => 'new'], ['app_secret' => 'old', 'webhook_secret' => 'w'], ['constants' => ['webhook_secret' => true]]);
ok('forms: blank keeps; a constant-backed secret is never overwritten', $s['app_secret'] === 'old' && $s['webhook_secret'] === 'w');
ok('keep_or_replace: blank keeps, text replaces (trimmed), clear wins', Settings::keep_or_replace('  ', 'a') === 'a' && Settings::keep_or_replace(' b ', 'a') === 'b' && Settings::keep_or_replace('b', 'a', true) === '' && Settings::keep_or_replace(['x'], 'a') === 'a');
$maps = ['groups' => ['groups' => ['10' => 'Life Stage'], 'tags' => ['2' => ['name' => 'Young Adults', 'tag_group_id' => '10', 'tag_group' => 'Life Stage']]]];
[$s] = Forms::apply('filters', ['filters' => ['groups' => ['tag_group:10' => ['taxonomy' => '__new', 'terms' => ['2' => '20s & 30s', '99' => 'ghost']]]]], [], ['tag_maps' => $maps]);
ok('forms: new taxonomy from the PCO name; overrides by tag id; unknown ids dropped', $s['group_filters'] === [['source' => 'tag_group:10', 'taxonomy' => 'group_life-stage', 'pco_name' => 'Life Stage', 'term_labels' => ['Young Adults' => '20s & 30s']]], json_encode($s['group_filters']));
[$s] = Forms::apply('filters', ['filters' => ['groups' => ['tag_group:10' => ['taxonomy' => str_repeat('a', 40)]]]], [], ['tag_maps' => $maps]);
ok('forms: taxonomy names capped at 32 characters', strlen($s['group_filters'][0]['taxonomy']) === 32);
[$s] = Forms::apply('content', ['event_window_months' => '5'], [], ['max_months' => 6]);
ok('forms: content without rules => empty rule set (no hard-coded enrollment rule)', $s['group_rules'] === [] && $s['event_window_months'] === 5 && $s['engine'] === 'legacy');
[$s] = Forms::apply('content', ['event_window_months' => '9'], [], ['max_months' => 12]);
ok('forms: window above 6 only when the max is raised', $s['event_window_months'] === 9);

ok('presets: AK sets ak_group/ak_event, source meta, 2.0 engine', Presets::apply('ak', [])['group_post_type'] === 'ak_group' && Presets::apply('ak', [])['use_source_meta'] === 1 && Presets::apply('ak', [])['engine'] === 'v2');
ok('presets: Legacy restores 1.x targets and unsets rules/filters', !array_key_exists('group_rules', Presets::apply('legacy', ['group_rules' => []])) && Presets::apply('legacy', [])['group_post_type'] === 'groups');
$GLOBALS['wp_options'] = [];
