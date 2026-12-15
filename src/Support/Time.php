<?php
namespace ArtSpeak\PcoSync\Support;

if (!defined('ABSPATH')) exit;

final class Time {
  // Planning Center times are UTC ISO strings; AK fields hold site-local 'Y-m-d H:i:s'.
  public static function to_site_time($iso, ?\DateTimeZone $tz = null): string {
    if (!$iso) {
      return '';
    }
    try {
      $date = new \DateTimeImmutable((string) $iso);
      return $date->setTimezone($tz ?: wp_timezone())->format('Y-m-d H:i:s');
    } catch (\Exception $e) {
      return '';
    }
  }
}
