<?php
namespace ArtSpeak\PcoSync;

if (!defined('ABSPATH')) exit;

// Two starting points. A preset only sets targets and the engine; credentials, schedule and cleanup are untouched.
// - legacy: harvest.church / 1.x behaviour. groups/events post types, 1.x meta keys, open-enrollment rule,
//   every PCO tag group as an automatic group_* taxonomy (group_rules / group_filters left unset on purpose).
// - ak: AK Church Content (Living Springs). ak_group/ak_event, AK Provenance fields, 2.0 engine, no hard-coded
//   group rule, filters chosen on the Filters screen into ak_ministry_area / ak_audience / ak_campus.
final class Presets {
  const LABELS = [
    'legacy' => 'Legacy (1.x compatible)',
    'ak' => 'AK Church Content',
  ];

  const VALUES = [
    'legacy' => [
      'preset' => 'legacy',
      'engine' => 'legacy',
      'group_post_type' => 'groups',
      'event_post_type' => 'events',
      'use_source_meta' => 0,
      'group_provenance_prefix' => '',
      'event_provenance_prefix' => '',
    ],
    'ak' => [
      'preset' => 'ak',
      'engine' => 'v2',
      'group_post_type' => 'ak_group',
      'event_post_type' => 'ak_event',
      'use_source_meta' => 1,
      'source_system_value' => Settings::SOURCE_SYSTEM,
    ],
  ];

  // Keys a preset removes so the engine falls back to its 1.x defaults.
  const UNSET = [
    'legacy' => ['group_rules', 'group_filters', 'event_filters'],
    'ak' => [],
  ];

  public static function exists(string $preset): bool {
    return isset(self::VALUES[$preset]);
  }

  // Which preset a saved (1.x or 2.0) option looks like.
  public static function detect(array $raw): string {
    if (isset($raw['preset']) && self::exists((string) $raw['preset'])) {
      return (string) $raw['preset'];
    }
    if (!empty($raw['use_source_meta']) || ($raw['group_post_type'] ?? '') === 'ak_group' || ($raw['event_post_type'] ?? '') === 'ak_event') {
      return 'ak';
    }
    return 'legacy';
  }

  public static function apply(string $preset, array $raw): array {
    if (!self::exists($preset)) {
      return $raw;
    }
    foreach (self::UNSET[$preset] as $key) {
      unset($raw[$key]);
    }
    $raw = array_merge($raw, self::VALUES[$preset]);
    if ($preset === 'ak') {
      // AK chooses its own rules and filters; start empty, keep anything already chosen.
      foreach (['group_rules', 'group_filters', 'event_filters'] as $key) {
        if (!isset($raw[$key]) || !is_array($raw[$key])) {
          $raw[$key] = [];
        }
      }
    }
    return $raw;
  }
}
