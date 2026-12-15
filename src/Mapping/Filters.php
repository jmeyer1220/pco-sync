<?php
namespace ArtSpeak\PcoSync\Mapping;

if (!defined('ABSPATH')) exit;

// Church-language inclusion rules and site filters. Pure: no WordPress calls.
//
// Group rules (all optional; an empty rule set includes every non-archived group):
//   enrollment_open (bool), visibility_public (bool), group_types_include [ids], group_types_exclude [ids],
//   tags_any [tag ids] (at least one), tags_none [tag ids] (none of).
// Filters: list of ['source' => 'tag_group:{id}' | 'group_type', 'taxonomy' => slug, 'label' => ?string,
//   'term_labels' => [PCO name => site label]]. Term names keep the PCO name unless a label override is set.
final class Filters {
  // Rules applied when none are saved: 1.x imported only groups with open enrollment.
  const LEGACY_GROUP_RULES = ['enrollment_open' => true];

  public static function group_type_id(array $item): string {
    return (string) ($item['relationships']['group_type']['data']['id'] ?? '');
  }

  public static function tag_ids(array $item): array {
    $ids = $item['attributes']['tag_ids'] ?? null;
    return is_array($ids) ? array_map('strval', $ids) : [];
  }

  public static function is_public(array $item): bool {
    $a = $item['attributes'] ?? [];
    if (array_key_exists('visibility', $a)) {
      return $a['visibility'] === 'public';
    }
    return !empty($a['publicly_visible']); // versions before 2026-11-10
  }

  // [included: bool, reason: string]
  public static function include_group(array $item, array $rules, array $enrollment_statuses, ?array $tag_ids = null): array {
    $tag_ids = $tag_ids ?? self::tag_ids($item);
    if (!empty($rules['enrollment_open']) && GroupMapper::enrollment_status($item, $enrollment_statuses) !== 'open') {
      return [false, 'enrollment not open'];
    }
    if (!empty($rules['visibility_public']) && !self::is_public($item)) {
      return [false, 'not public in Church Center'];
    }
    $type = self::group_type_id($item);
    $inc = array_map('strval', (array) ($rules['group_types_include'] ?? []));
    if ($inc && !in_array($type, $inc, true)) {
      return [false, 'group type not included'];
    }
    $exc = array_map('strval', (array) ($rules['group_types_exclude'] ?? []));
    if ($exc && in_array($type, $exc, true)) {
      return [false, 'group type excluded'];
    }
    $any = array_map('strval', (array) ($rules['tags_any'] ?? []));
    if ($any && !array_intersect($any, $tag_ids)) {
      return [false, 'missing a required tag'];
    }
    $none = array_map('strval', (array) ($rules['tags_none'] ?? []));
    if ($none && array_intersect($none, $tag_ids)) {
      return [false, 'has an excluded tag'];
    }
    return [true, ''];
  }

  public static function site_label(string $pco_name, array $filter): string {
    $labels = (array) ($filter['term_labels'] ?? []);
    $label = isset($labels[$pco_name]) ? trim((string) $labels[$pco_name]) : '';
    return $label !== '' ? $label : $pco_name;
  }

  // taxonomy => list of ['name' => site term name, 'pco_name' => , 'pco_key' => 'app:tag:{id}' | 'app:group_type:{id}'].
  // A configured taxonomy with no matching tags maps to [] (its terms on the post are cleared).
  public static function terms_for(string $app, array $filters, array $tag_ids, array $tag_map, ?array $group_type = null): array {
    $out = [];
    foreach ($filters as $filter) {
      $taxonomy = (string) ($filter['taxonomy'] ?? '');
      $source = (string) ($filter['source'] ?? '');
      if ($taxonomy === '' || $source === '') {
        continue;
      }
      $out[$taxonomy] = $out[$taxonomy] ?? [];
      if ($source === 'group_type') {
        if ($group_type && ($group_type['name'] ?? '') !== '') {
          $out[$taxonomy][] = ['name' => self::site_label($group_type['name'], $filter), 'pco_name' => $group_type['name'], 'pco_key' => "{$app}:group_type:{$group_type['id']}"];
        }
        continue;
      }
      if (strpos($source, 'tag_group:') !== 0) {
        continue;
      }
      $gid = substr($source, strlen('tag_group:'));
      foreach ($tag_ids as $tid) {
        $tag = $tag_map['tags'][$tid] ?? null;
        if ($tag && (string) $tag['tag_group_id'] === $gid && $tag['name'] !== '') {
          $out[$taxonomy][] = ['name' => self::site_label($tag['name'], $filter), 'pco_name' => $tag['name'], 'pco_key' => "{$app}:tag:{$tid}"];
        }
      }
    }
    return $out;
  }

  // Event rolling window in months: default 6, clamped to [3, $max] ($max 6 unless a filter raises it).
  public static function window_months($value, int $max = 6): int {
    $months = (int) $value;
    if ($months <= 0) {
      $months = 6;
    }
    return max(3, min(max(3, $max), $months));
  }
}
