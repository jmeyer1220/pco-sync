<?php
namespace ArtSpeak\PcoSync\Admin;

use ArtSpeak\PcoSync\Mapping\Filters;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// Turns one screen's POST into the next settings array. Pure apart from WordPress sanitizers, so tests can
// call it directly. Each screen only changes its own keys. Returns [settings, notices].
// $ctx: previewed (bool), max_months (int), tag_maps ['groups' => map|null, 'calendar' => map|null],
//       constants (Settings::from_constants()).
final class Forms {
  const SCREENS = ['connection', 'content', 'filters', 'schedule'];

  public static function apply(string $screen, array $post, array $raw, array $ctx): array {
    $notices = [];
    switch ($screen) {
      case 'connection':
        $raw = self::connection($post, $raw, (array) ($ctx['constants'] ?? []));
        break;
      case 'content':
        $raw = self::content($post, $raw, (int) ($ctx['max_months'] ?? 6));
        break;
      case 'filters':
        $raw = self::filters($post, $raw, (array) ($ctx['tag_maps'] ?? []));
        break;
      case 'schedule':
        [$raw, $notices] = self::schedule($post, $raw, !empty($ctx['previewed']));
        break;
    }
    return [$raw, $notices];
  }

  private static function connection(array $post, array $raw, array $constants): array {
    if (empty($constants['app_id']) && array_key_exists('app_id', $post)) {
      $raw['app_id'] = sanitize_text_field((string) $post['app_id']);
    }
    foreach (['app_secret', 'webhook_secret'] as $key) {
      if (!empty($constants[$key])) {
        continue;
      }
      $raw[$key] = Settings::keep_or_replace($post[$key] ?? '', (string) ($raw[$key] ?? ''), !empty($post[$key . '_clear']));
    }
    return $raw;
  }

  private static function content(array $post, array $raw, int $max_months): array {
    $raw['engine'] = ($post['engine'] ?? '') === 'v2' ? 'v2' : 'legacy';
    foreach (['group_post_type' => 'groups', 'event_post_type' => 'events'] as $key => $default) {
      $value = sanitize_key((string) ($post[$key] ?? ''));
      $raw[$key] = $value !== '' ? $value : $default;
    }
    $raw['import_events'] = !empty($post['import_events']) ? 1 : 0;

    $ids = function ($list) {
      return array_values(array_filter(array_map(function ($v) { return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $v); }, (array) $list), 'strlen'));
    };
    $rules = [];
    if (!empty($post['rule_enrollment_open'])) {
      $rules['enrollment_open'] = true;
    }
    if (!empty($post['rule_visibility_public'])) {
      $rules['visibility_public'] = true;
    }
    foreach (['group_types_include', 'tags_any', 'tags_none'] as $key) {
      $list = $ids($post[$key] ?? []);
      if ($list) {
        $rules[$key] = $list;
      }
    }
    $raw['group_rules'] = $rules;

    $raw['event_window_months'] = Filters::window_months($post['event_window_months'] ?? 6, $max_months);
    $raw['event_rules'] = ['visible_in_church_center' => !empty($post['event_visible'])];
    if (array_key_exists('group_field_map', $post)) {
      $raw['group_field_map'] = sanitize_textarea_field((string) $post['group_field_map']);
    }
    foreach (['group_provenance_prefix', 'event_provenance_prefix'] as $key) {
      if (array_key_exists($key, $post)) {
        $raw[$key] = sanitize_key((string) $post[$key]);
      }
    }
    return $raw;
  }

  // filters[groups|events][<source>] = [taxonomy, label, terms[<tag id>] => override]. <source> is
  // "tag_group:<id>" or "group_type". Taxonomy "" = not a filter, "__new" = a new group_/event_ taxonomy.
  // Term overrides are posted by PCO tag (or group type) id and stored by PCO name (the key Filters::site_label reads).
  private static function filters(array $post, array $raw, array $tag_maps): array {
    foreach (['groups' => 'group_filters', 'events' => 'event_filters'] as $kind => $key) {
      $mode = (string) ($post['mode'][$kind] ?? 'choose');
      if ($kind === 'groups' && $mode === 'auto') {
        unset($raw[$key]); // Legacy: every tag group becomes a group_* taxonomy, as in 1.x
        continue;
      }
      if (!isset($post['filters'][$kind]) && !isset($post['mode'][$kind])) {
        continue; // this kind was not on the form (events off)
      }
      $map = $tag_maps[$kind === 'groups' ? 'groups' : 'calendar'] ?? null;
      $out = [];
      foreach ((array) ($post['filters'][$kind] ?? []) as $source => $row) {
        $source = (string) $source;
        if ($source !== 'group_type' && !preg_match('/^tag_group:[A-Za-z0-9_-]+$/', $source)) {
          continue;
        }
        if ($source === 'group_type' && $kind !== 'groups') {
          continue;
        }
        $row = (array) $row;
        $taxonomy = (string) ($row['taxonomy'] ?? '');
        if ($taxonomy === '') {
          continue;
        }
        $gid = $source === 'group_type' ? '' : substr($source, strlen('tag_group:'));
        $pco_name = $source === 'group_type' ? 'Group type' : (string) ($map['groups'][$gid] ?? ($row['pco_name'] ?? ''));
        if ($taxonomy === '__new') {
          $taxonomy = ($kind === 'groups' ? 'group_' : 'event_') . sanitize_title($pco_name !== '' ? $pco_name : $gid);
        }
        $taxonomy = substr(sanitize_key($taxonomy), 0, 32); // WordPress taxonomy names are at most 32 chars
        if ($taxonomy === '') {
          continue;
        }
        $labels = [];
        foreach ((array) ($row['terms'] ?? []) as $tid => $label) {
          $label = sanitize_text_field((string) $label);
          if ($label === '') {
            continue;
          }
          if ($source === 'group_type') {
            $name = (string) ($tag_maps['group_types'][(string) $tid] ?? '');
          } else {
            $name = (string) ($map['tags'][(string) $tid]['name'] ?? '');
          }
          if ($name !== '' && $label !== $name) {
            $labels[$name] = $label;
          }
        }
        $filter = ['source' => $source, 'taxonomy' => $taxonomy, 'pco_name' => sanitize_text_field($pco_name)];
        $label = sanitize_text_field((string) ($row['label'] ?? ''));
        if ($label !== '') {
          $filter['label'] = $label;
        }
        if ($labels) {
          $filter['term_labels'] = $labels;
        }
        $out[] = $filter;
      }
      $raw[$key] = $out;
    }
    return $raw;
  }

  private static function schedule(array $post, array $raw, bool $previewed): array {
    $notices = [];
    $raw['sync_enabled'] = !empty($post['sync_enabled']) ? 1 : 0;
    $time = (string) ($post['reconcile_time'] ?? '03:00');
    $raw['reconcile_time'] = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '03:00';
    $raw['hourly_delta'] = in_array($post['hourly_delta'] ?? '', ['auto', 'on', 'off'], true) ? $post['hourly_delta'] : 'auto';
    $want_schedule = !empty($post['schedule_enabled']);
    $want_cleanup = ($post['cleanup'] ?? 'off') === 'trash';
    if (!$previewed && ($want_schedule || $want_cleanup)) {
      $notices[] = ['error', 'Run "Preview changes" on the Overview screen first. The schedule and cleanup stay off until a preview has run.'];
      $want_schedule = false;
      $want_cleanup = false;
    }
    $raw['schedule_enabled'] = $want_schedule ? 1 : 0;
    $raw['cleanup'] = $want_cleanup ? 'trash' : 'off';
    return [$raw, $notices];
  }
}
