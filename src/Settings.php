<?php
namespace ArtSpeak\PcoSync;

use ArtSpeak\PcoSync\Auth\Crypto;
use ArtSpeak\PcoSync\Auth\TokenStore;

if (!defined('ABSPATH')) exit;

// Settings repository: the one place that reads and cleans option planning_center_settings.
// Never caches, so a changed option is seen at once (Action Scheduler jobs and tests rely on that).
final class Settings {
  const OPTION = 'planning_center_settings';

  // Value of ak_source_system on posts this plugin imports (AK Church Content mode). The live AK Provenance
  // select offers manual, pco, ccb, ministry_platform (Living Springs wp-admin, 2026-12-15).
  const SOURCE_SYSTEM = 'pco';

  // AK Church Content group map used when source-meta mode is on and no map is saved (Group Details fields).
  const AK_GROUP_FIELD_MAP = "schedule=ak_group_meeting_cadence
public_church_center_web_url=ak_group_signup_url";

  // Defaults keep the original harvest.church behaviour (Legacy).
  const DEFAULTS = [
    'group_post_type' => 'groups',
    'event_post_type' => 'events',
    'use_source_meta' => 0,
    'import_events' => 0,
    'group_field_map' => '',
    'source_system_value' => self::SOURCE_SYSTEM,
    // AK Provenance is an ACF clone; with "prefix field names" on, keys become e.g. ak_group_provenance_ak_source_id.
    // UNVERIFIED on Living Springs, so the prefix is a setting (empty = plain ak_source_id).
    'group_provenance_prefix' => '',
    'event_provenance_prefix' => '',
    // 2.0 engine switch: 'legacy' = 1.x flow (one job per item); 'v2' = Sync\Runner (batched, hashed, windowed).
    'engine' => 'legacy',
    'event_window_months' => 6,
    'event_rules' => ['visible_in_church_center' => true],
    'group_tags_via' => 'fields',
    'cleanup' => 'trash',
    // 2.0 admin: preset (legacy | ak), recurring safety-net schedule (off until a preview run after upgrade).
    'preset' => 'legacy',
    'schedule_enabled' => 0,
    'reconcile_time' => '03:00',
    'hourly_delta' => 'auto',
  ];

  // Set while save() writes, so the 1.x options.php sanitizer does not reshape a full settings array.
  private static $writing = false;

  private $token_store;

  public function __construct(?TokenStore $token_store = null) {
    $this->token_store = $token_store;
  }

  // Writes the whole settings array as given (2.0 screens and the migration clean their own input first).
  public function save(array $all): bool {
    self::$writing = true;
    try {
      return update_option(self::OPTION, $all);
    } finally {
      self::$writing = false;
    }
  }

  // "Leave blank to keep" for secrets: blank keeps the saved value, $clear removes it, anything else replaces it.
  public static function keep_or_replace($submitted, string $existing, bool $clear = false): string {
    if ($clear) {
      return '';
    }
    $submitted = is_string($submitted) ? trim($submitted) : '';
    return $submitted === '' ? $existing : $submitted;
  }

  // Which credentials come from wp-config.php constants (those fields are read-only on the Connection screen).
  public function from_constants(): array {
    return ['app_id' => defined('PCO_SYNC_APP_ID'), 'app_secret' => defined('PCO_SYNC_SECRET'), 'webhook_secret' => defined('PCO_SYNC_WEBHOOK_SECRET')];
  }

  public function schedule_enabled(): bool {
    return !empty($this->all()['schedule_enabled']);
  }

  public function preset(): string {
    return $this->all()['preset'] === 'ak' ? 'ak' : 'legacy';
  }

  // The option exactly as saved (secrets included). Empty array when unset or malformed.
  public function raw(): array {
    $options = get_option(self::OPTION);
    return is_array($options) ? $options : [];
  }

  // Saved settings with the defaults filled in.
  public function all(): array {
    return array_merge(self::DEFAULTS, $this->raw());
  }

  public function get(string $key, $default = null) {
    $all = $this->all();
    return array_key_exists($key, $all) ? $all[$key] : $default;
  }

  // wp-config constants win over the database when defined (keeps the token out of wp_options).
  public function app_id(): string {
    return defined('PCO_SYNC_APP_ID') ? (string) PCO_SYNC_APP_ID : (string) ($this->raw()['app_id'] ?? '');
  }

  public function app_secret(): string {
    return defined('PCO_SYNC_SECRET') ? (string) PCO_SYNC_SECRET : (string) ($this->raw()['app_secret'] ?? '');
  }

  public function webhook_secret(): string {
    return defined('PCO_SYNC_WEBHOOK_SECRET') ? (string) PCO_SYNC_WEBHOOK_SECRET : (string) ($this->raw()['webhook_secret'] ?? '');
  }

  // Missing auth_mode defaults to 'pat'; wp-config.php PAT constants always force 'pat'.
  public function auth_mode(): string {
    if (defined('PCO_SYNC_APP_ID') || defined('PCO_SYNC_SECRET')) {
      return 'pat';
    }
    return ($this->raw()['auth_mode'] ?? '') === 'oauth' ? 'oauth' : 'pat';
  }

  public function has_pat_credentials(): bool {
    return $this->app_id() !== '' && $this->app_secret() !== '';
  }

  public function has_credentials(): bool {
    if ($this->auth_mode() === 'oauth') {
      $store = $this->token_store ?: new TokenStore(new Crypto());
      return $store->has_connection();
    }
    return $this->has_pat_credentials();
  }

  public function sync_enabled(): bool {
    return !empty($this->raw()['sync_enabled']);
  }

  public function import_events(): bool {
    return !empty($this->all()['import_events']);
  }

  // $kind is 'groups' or 'events'. Returns the post type the imports write to.
  public function post_type_for(string $kind): string {
    $key = $kind === 'groups' ? 'group_post_type' : 'event_post_type';
    $post_type = sanitize_key((string) ($this->all()[$key] ?? ''));
    return $post_type !== '' ? $post_type : $kind;
  }

  // AK Church Content mode: ids are kept in ak_source_system / ak_source_id instead of the 1.x meta keys.
  public function use_source_meta(): bool {
    return !empty($this->all()['use_source_meta']);
  }

  public function source_system(): string {
    $value = sanitize_key((string) ($this->all()['source_system_value'] ?? ''));
    return $value !== '' ? $value : self::SOURCE_SYSTEM;
  }

  // Provenance meta key for a kind: optional clone prefix + field name (ak_source_id, ak_sync_lock, ...).
  public function prov_key(string $kind, string $field): string {
    $prefix = sanitize_key((string) ($this->all()[$kind === 'groups' ? 'group_provenance_prefix' : 'event_provenance_prefix'] ?? ''));
    return $prefix . $field;
  }

  // Meta key that holds the Planning Center id used to find an existing post (idempotency key).
  public function source_id_key(string $kind): string {
    if ($this->use_source_meta()) {
      return $this->prov_key($kind, 'ak_source_id');
    }
    return $kind === 'groups' ? 'groups-id' : 'instance-id';
  }

  // Extra meta_query clause that limits matches to posts imported from Planning Center (source-meta mode only).
  public function source_system_clauses(string $kind = 'groups'): array {
    if (!$this->use_source_meta()) {
      return [];
    }
    return [['key' => $this->prov_key($kind, 'ak_source_system'), 'value' => $this->source_system()]];
  }

  // Meta key that holds the Planning Center event id on an event instance post.
  public function event_id_key(): string {
    return $this->use_source_meta() ? 'pco_event_id' : 'event-id';
  }

  // Meta key a webhook "destroyed" delivery matches on.
  public function destroy_key(string $kind): string {
    if ($kind === 'groups') {
      return $this->use_source_meta() ? $this->prov_key('groups', 'ak_source_id') : 'group-id';
    }
    return $this->event_id_key();
  }

  public function engine(): string {
    return $this->all()['engine'] === 'v2' ? 'v2' : 'legacy';
  }

  public function group_field_map(): string {
    $map = (string) ($this->all()['group_field_map'] ?? '');
    if (trim($map) === '' && $this->use_source_meta()) {
      return self::AK_GROUP_FIELD_MAP;
    }
    return $map;
  }

  // Optional X-PCO-API-Version pins, per app ('groups' => 'YYYY-MM-DD'). Empty = PCO's per-app default (1.x behaviour).
  public function api_version(string $app): string {
    $versions = $this->raw()['api_versions'] ?? [];
    return is_array($versions) ? (string) ($versions[$app] ?? '') : '';
  }

  // Keeps the saved settings (secrets included) as they are and cleans the target fields.
  public function sanitize($input): array {
    if (self::$writing) {
      return is_array($input) ? $input : $this->raw();
    }
    $old = $this->raw();
    if (!is_array($input)) {
      return $old;
    }

    $clean = $old;
    foreach (['app_id', 'app_secret', 'webhook_secret'] as $key) {
      if (array_key_exists($key, $input)) {
        $clean[$key] = trim((string) $input[$key]);
      }
    }
    if (isset($input['frequency'])) {
      $clean['frequency'] = in_array($input['frequency'], ['hourly', 'twicedaily', 'daily'], true) ? $input['frequency'] : 'daily';
    }
    foreach (['sync_enabled', 'use_source_meta', 'import_events'] as $key) {
      $clean[$key] = !empty($input[$key]) ? 1 : 0;
    }
    $group_post_type = sanitize_key((string) ($input['group_post_type'] ?? ''));
    $event_post_type = sanitize_key((string) ($input['event_post_type'] ?? ''));
    $clean['group_post_type'] = $group_post_type !== '' ? $group_post_type : 'groups';
    $clean['event_post_type'] = $event_post_type !== '' ? $event_post_type : 'events';
    $clean['group_field_map'] = sanitize_textarea_field((string) ($input['group_field_map'] ?? ''));
    foreach (['source_system_value', 'group_provenance_prefix', 'event_provenance_prefix'] as $key) {
      if (array_key_exists($key, $input)) {
        $clean[$key] = sanitize_key((string) $input[$key]);
      }
    }

    return $clean;
  }
}
