<?php
use ArtSpeak\PcoSync\Mapping\Filters;

$st = ['e1' => 'open', 'e2' => 'closed'];
$g = function ($id, $enr, $tags, $vis = 'public', $type = 'gt1') {
  return ['id' => $id, 'attributes' => ['visibility' => $vis, 'tag_ids' => $tags], 'relationships' => ['enrollment' => ['data' => ['id' => $enr]], 'group_type' => ['data' => ['id' => $type]]]];
};
ok('filters: no rules => included', Filters::include_group($g('1', 'e2', []), [], $st)[0]);
ok('filters: Legacy rule = enrollment open', !Filters::include_group($g('1', 'e2', []), Filters::LEGACY_GROUP_RULES, $st)[0] && Filters::include_group($g('1', 'e1', []), Filters::LEGACY_GROUP_RULES, $st)[0]);
ok('filters: visibility_public', !Filters::include_group($g('1', 'e1', [], 'link_only'), ['visibility_public' => true], $st)[0]);
ok('filters: pre-2026-11-10 publicly_visible fallback', Filters::is_public(['attributes' => ['publicly_visible' => true]]) && !Filters::is_public(['attributes' => []]));
ok('filters: group type include / exclude', !Filters::include_group($g('1', 'e1', [], 'public', 'gt2'), ['group_types_include' => ['gt1']], $st)[0] && !Filters::include_group($g('1', 'e1', []), ['group_types_exclude' => ['gt1']], $st)[0]);
ok('filters: tags_any / tags_none', !Filters::include_group($g('1', 'e1', ['5']), ['tags_any' => ['6']], $st)[0] && !Filters::include_group($g('1', 'e1', ['5']), ['tags_none' => ['5']], $st)[0] && Filters::include_group($g('1', 'e1', ['5', '6']), ['tags_any' => [6]], $st)[0]);
ok('filters: reason given when skipped', Filters::include_group($g('1', 'e2', []), ['enrollment_open' => true], $st)[1] === 'enrollment not open');

$map = ['groups' => ['10' => 'Campus', '11' => 'Life Stage'], 'tags' => ['1' => ['name' => 'North', 'tag_group_id' => '10', 'tag_group' => 'Campus'], '2' => ['name' => 'Young Adults', 'tag_group_id' => '11', 'tag_group' => 'Life Stage']]];
$filters = [['source' => 'tag_group:11', 'taxonomy' => 'ak_audience', 'term_labels' => ['Young Adults' => '20s & 30s']], ['source' => 'tag_group:10', 'taxonomy' => 'ak_campus'], ['source' => 'group_type', 'taxonomy' => 'ak_ministry_area']];
$t = Filters::terms_for('groups', $filters, ['1', '2'], $map, ['id' => 'gt1', 'name' => 'Small Groups']);
ok('filters: label override per term, PCO name kept', $t['ak_audience'][0]['name'] === '20s & 30s' && $t['ak_audience'][0]['pco_name'] === 'Young Adults' && $t['ak_audience'][0]['pco_key'] === 'groups:tag:2');
ok('filters: other tag group keeps PCO name', $t['ak_campus'][0]['name'] === 'North');
ok('filters: group type as a filter', $t['ak_ministry_area'][0]['name'] === 'Small Groups' && $t['ak_ministry_area'][0]['pco_key'] === 'groups:group_type:gt1');
$t = Filters::terms_for('groups', $filters, [], $map, null);
ok('filters: configured taxonomies with no tags map to [] (cleared)', $t === ['ak_audience' => [], 'ak_campus' => [], 'ak_ministry_area' => []]);
ok('window: default 6, min 3, max 6, override', Filters::window_months(null) === 6 && Filters::window_months(1) === 3 && Filters::window_months(9) === 6 && Filters::window_months(9, 12) === 9);
