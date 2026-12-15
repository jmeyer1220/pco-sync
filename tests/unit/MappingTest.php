<?php
use ArtSpeak\PcoSync\Mapping\EventMapper;
use ArtSpeak\PcoSync\Mapping\GroupMapper;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Store\Cleanup;
use ArtSpeak\PcoSync\Support\Time;

$page = ['data' => [
  ['id' => '1', 'relationships' => ['enrollment' => ['data' => ['type' => 'Enrollment', 'id' => 'e1']]]],
  ['id' => '2', 'relationships' => ['enrollment' => ['data' => ['type' => 'Enrollment', 'id' => 'e2']]]],
  ['id' => '3', 'relationships' => []],
], 'included' => [
  ['type' => 'GroupType', 'id' => 'e1', 'attributes' => ['status' => 'open']],
  ['type' => 'Enrollment', 'id' => 'e2', 'attributes' => ['status' => 'closed']],
  ['type' => 'Enrollment', 'id' => 'e1', 'attributes' => ['status' => 'open']],
]];
$st = GroupMapper::enrollment_statuses($page);
ok('groups: enrollment matched on type + id (not index)', $st === ['e2' => 'closed', 'e1' => 'open']);
ok('groups: open is importable (Legacy rule)', GroupMapper::is_importable($page['data'][0], $st));
ok('groups: closed / missing enrollment skipped', !GroupMapper::is_importable($page['data'][1], $st) && !GroupMapper::is_importable($page['data'][2], $st));

$g = ['id' => '9', 'attributes' => ['name' => 'Men', 'description' => 'D', 'contact_email' => 'm@x', 'schedule' => 'Tue', 'memberships_count' => 5, 'header_image' => ['medium' => 'img'], 'public_church_center_web_url' => 'u']];
ok('groups: legacy meta keys and values (1.x)', GroupMapper::legacy_meta($g) === ['_description' => 'D', 'group-id' => '9', 'contact-email' => 'm@x', 'schedule' => 'Tue', 'membership-count' => 5, 'header-image' => 'img', 'sign-up-form--link' => 'u']);
ok('groups: title / content / source url', GroupMapper::title($g) === 'Men' && GroupMapper::content($g) === 'D' && GroupMapper::source_url($g) === 'u');
$map = "# comment\nschedule = ak_group_meeting_cadence\nheader_image.medium=ak_img\nheader_image=skip_array\nmissing=never\n=bad\nnoequals";
ok('groups: field map (dots, comments, arrays and missing skipped)', GroupMapper::field_map_values($map, $g['attributes']) === ['ak_group_meeting_cadence' => 'Tue', 'ak_img' => 'img']);

$ev = ['id' => '77', 'attributes' => ['approval_status' => 'A', 'registration_url' => 'r', 'image_url' => 'i']];
ok('events: event meta (registration_url read)', EventMapper::event_meta($ev) === ['approval-status' => 'A', 'sign-up-form--link' => 'r', 'image_url' => 'i']);
ok('events: legacy instance meta', EventMapper::legacy_instance_meta('a1', 's', 'e', EventMapper::event_meta($ev))['instance-id'] === 'a1');
$tz = new DateTimeZone('America/Chicago');
$f = EventMapper::ak_instance_fields(['all_day_event' => true, 'location' => 'Hall'], '2026-01-10T18:00:00Z', '2026-07-10T18:00:00Z', $tz);
ok('events: AK fields in site time (CST and CDT)', $f['ak_event_start'] === '2026-01-10 12:00:00' && $f['ak_event_end'] === '2026-07-10 13:00:00');
ok('events: AK all-day and location', $f['ak_event_all_day'] === 1 && $f['ak_event_location'] === 'Hall');
ok('time: empty / bad input gives empty string', Time::to_site_time('', $tz) === '' && Time::to_site_time('not a date', $tz) === '');

// Cleanup pure helpers
$ids = [10, 11, 12, 13];
$src = [10 => 'a', 11 => 'b', 12 => '', 13 => 'd'];
ok('cleanup: missing = set source id absent from PCO list', Cleanup::missing($ids, function ($p) use ($src) { return $src[$p]; }, ['a', 'd']) === [11]);
ok('cleanup: guard allows half', Cleanup::within_guard(4, 2, 0.5));
ok('cleanup: guard blocks more than half', !Cleanup::within_guard(4, 3, 0.5));
ok('cleanup: guard ignores tiny sets', Cleanup::within_guard(3, 3, 0.5));

// Settings repository
update_option(Settings::OPTION, ['app_id' => ' x ', 'app_secret' => 's', 'webhook_secret' => 'w']);
$s = new Settings();
ok('settings: Legacy defaults', $s->post_type_for('groups') === 'groups' && $s->post_type_for('events') === 'events' && !$s->use_source_meta() && $s->source_id_key('groups') === 'groups-id' && $s->source_id_key('events') === 'instance-id' && $s->event_id_key() === 'event-id');
$clean = $s->sanitize(['app_id' => ' new ', 'group_post_type' => 'AK_Group!', 'event_post_type' => '', 'use_source_meta' => '1', 'frequency' => 'weekly']);
ok('settings: sanitize keeps unposted secrets, trims, cleans types', $clean['app_secret'] === 's' && $clean['webhook_secret'] === 'w' && $clean['app_id'] === 'new' && $clean['group_post_type'] === 'ak_group' && $clean['event_post_type'] === 'events' && $clean['use_source_meta'] === 1 && $clean['frequency'] === 'daily');
ok('settings: sanitize non-array returns saved option', $s->sanitize('junk') === get_option(Settings::OPTION));
update_option(Settings::OPTION, ['use_source_meta' => 1, 'group_post_type' => 'ak_group']);
ok('settings: source-meta keys', $s->source_id_key('groups') === 'ak_source_id' && $s->event_id_key() === 'pco_event_id' && $s->destroy_key('groups') === 'ak_source_id' && count($s->source_system_clauses()) === 1);
