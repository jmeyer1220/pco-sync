<?php
namespace ArtSpeak\PcoSync\Mapping;

if (!defined('ABSPATH')) exit;

// Planning Center Group record => what gets written. Pure: no WordPress calls.
final class GroupMapper {
  // Enrollment status by enrollment id, from a page's JSON:API "included" list (mixed types, any order).
  public static function enrollment_statuses(array $page): array {
    $status = [];
    foreach (($page['included'] ?? []) as $included) {
      if (($included['type'] ?? '') === 'Enrollment' && isset($included['id'])) {
        $status[(string) $included['id']] = $included['attributes']['status'] ?? '';
      }
    }
    return $status;
  }

  public static function enrollment_status(array $item, array $statuses): string {
    $enrollment_id = $item['relationships']['enrollment']['data']['id'] ?? null;
    return $enrollment_id !== null ? (string) ($statuses[(string) $enrollment_id] ?? '') : '';
  }

  // 1.x rule (Legacy): a group is imported only when its enrollment is open.
  public static function is_importable(array $item, array $statuses): bool {
    return self::enrollment_status($item, $statuses) === 'open';
  }

  public static function title(array $item): string {
    return (string) ($item['attributes']['name'] ?? '');
  }

  public static function content(array $item): string {
    return (string) ($item['attributes']['description'] ?? '');
  }

  public static function source_url(array $item): string {
    return (string) ($item['attributes']['public_church_center_web_url'] ?? '');
  }

  // Meta the Legacy (1.x) target writes, in 1.x order.
  public static function legacy_meta(array $item): array {
    $a = $item['attributes'] ?? [];
    return [
      '_description' => $a['description'] ?? '',
      'group-id' => (string) ($item['id'] ?? ''),
      'contact-email' => $a['contact_email'] ?? '',
      'schedule' => $a['schedule'] ?? '',
      'membership-count' => $a['memberships_count'] ?? '',
      'header-image' => $a['header_image']['medium'] ?? '',
      'sign-up-form--link' => $a['public_church_center_web_url'] ?? '',
    ];
  }

  // "planning_center_attribute=field_name" lines => [field => value]. Dots reach into nested values;
  // lines starting with # are ignored; only plain (non-array, non-null) values are returned.
  public static function field_map_values(string $map, array $attributes): array {
    $out = [];
    foreach (preg_split('/\R/', $map) ?: [] as $line) {
      $line = trim($line);
      if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
        continue;
      }
      list($attribute, $field) = array_map('trim', explode('=', $line, 2));
      if ($attribute === '' || $field === '') {
        continue;
      }
      $value = $attributes;
      foreach (explode('.', $attribute) as $segment) {
        $value = (is_array($value) && array_key_exists($segment, $value)) ? $value[$segment] : null;
      }
      if ($value === null || is_array($value)) {
        continue;
      }
      $out[$field] = $value;
    }
    return $out;
  }
}
