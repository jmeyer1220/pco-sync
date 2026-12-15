<?php
namespace ArtSpeak\PcoSync\Mapping;

use ArtSpeak\PcoSync\Support\Time;

if (!defined('ABSPATH')) exit;

// Planning Center Event + EventInstance => what gets written. Pure apart from the site timezone.
final class EventMapper {
  const LEGACY_INSTANCE_LIMIT = 8;

  // Event-level values 1.x copies onto every instance post.
  public static function event_meta(array $event): array {
    $a = $event['attributes'] ?? [];
    return [
      'approval-status' => $a['approval_status'] ?? '',
      'sign-up-form--link' => $a['registration_url'] ?? '',
      'image_url' => $a['image_url'] ?? '',
    ];
  }

  public static function legacy_instance_meta(string $instance_id, string $start, string $end, array $event_meta): array {
    return [
      'instance-id' => $instance_id,
      'start-time' => $start,
      'end-time' => $end,
      'approval-status' => $event_meta['approval-status'] ?? '',
      'sign-up-form--link' => $event_meta['sign-up-form--link'] ?? '',
      'image_url' => $event_meta['image_url'] ?? '',
    ];
  }

  // AK Church Content ak_event fields. Times converted from UTC to the site timezone.
  public static function ak_instance_fields(array $instance_attributes, string $start, string $end, ?\DateTimeZone $tz = null): array {
    return [
      'ak_event_start' => Time::to_site_time($start, $tz),
      'ak_event_end' => Time::to_site_time($end, $tz),
      'ak_event_all_day' => !empty($instance_attributes['all_day_event']) ? 1 : 0,
      'ak_event_location' => (string) ($instance_attributes['location'] ?? ''),
    ];
  }
}
