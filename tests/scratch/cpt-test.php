<?php
// Fresh process with the Living Springs settings already saved: the plugin must not register its own events/groups types.
require __DIR__ . '/lib.php';
ok('LS config: plugin did not register legacy groups type', !post_type_exists('groups'));
ok('LS config: plugin did not register legacy events type', !post_type_exists('events'));
ok('LS config: ak_group / ak_event exist (site types)', post_type_exists('ak_group') && post_type_exists('ak_event'));
ok('LS config: post_type_for resolves to the ak types', PlanningCenterImporter::instance()->post_type_for('groups') === 'ak_group' && PlanningCenterImporter::instance()->post_type_for('events') === 'ak_event');
t_done();
