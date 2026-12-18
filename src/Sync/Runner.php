<?php
namespace ArtSpeak\PcoSync\Sync;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Mapping\EventMapper;
use ArtSpeak\PcoSync\Mapping\Filters;
use ArtSpeak\PcoSync\Mapping\GroupMapper;
use ArtSpeak\PcoSync\Settings;
use ArtSpeak\PcoSync\Source\TagMap;
use ArtSpeak\PcoSync\Store\Cleanup;
use ArtSpeak\PcoSync\Store\Upserter;

if (!defined('ABSPATH')) exit;

// 2.0 sync engine: one list request per kind (no per-item API calls, no per-item jobs), church-language
// rules and filters, content hash so unchanged posts are not rewritten, rolling event window with delta
// cursor, guarded cleanup, dry run. Used when setting engine = v2; Legacy engine stays the default.
final class Runner {
  const HASH_KEY = '_pco_hash';
  const DELTA_OVERLAP = 300;
  const MAX_CHANGES = 200;
  const GROUP_ATTRIBUTES = ['name', 'description', 'contact_email', 'schedule', 'memberships_count', 'header_image', 'public_church_center_web_url', 'visibility', 'tag_ids'];

  private $settings;
  private $client;
  private $upserter;
  private $tags;
  private $state;
  private $report;
  private $dry_run = false;

  public function __construct(Settings $settings, Client $client, Upserter $upserter, TagMap $tags, State $state) {
    $this->settings = $settings;
    $this->client = $client;
    $this->upserter = $upserter;
    $this->tags = $tags;
    $this->state = $state;
  }

  // $kind: all | groups | events. $mode: full | delta. Returns the run report (also logged unless dry run).
  public function run(string $kind = 'all', string $mode = 'full', bool $dry_run = false, string $trigger = 'manual'): array {
    $this->dry_run = $dry_run;
    $calls_before = $this->client->calls();
    $this->report = [
      'started' => gmdate('c'), 'finished' => '', 'trigger' => $trigger, 'kind' => $kind, 'mode' => $mode,
      'dry_run' => $dry_run, 'status' => 'ok', 'api_calls' => 0, 'errors' => [], 'changes' => [], 'read_failed' => false,
      'counts' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'locked' => 0, 'trashed' => 0, 'failed' => 0],
    ];

    if ($this->settings->auth_mode() === 'oauth') {
      $st = $this->client->provider()->status();
      if (in_array($st['status'] ?? '', [TokenStore::STATUS_PAUSED_CLONE, TokenStore::STATUS_NEEDS_RECONNECT], true)) {
        return $this->finish('error', (string) ($st['error_message'] ?: 'Planning Center connection needs attention.'));
      }
    }
    if (!$this->settings->has_credentials()) {
      return $this->finish('error', $this->settings->auth_mode() === 'oauth' ? 'Not connected to Planning Center. Connect on the Connection screen.' : 'Missing API credentials.');
    }
    if (!$dry_run && !$this->state->acquire_lock()) {
      return $this->finish('locked', 'Another sync is running.');
    }
    try {
      if ($kind === 'all' || $kind === 'groups') {
        $this->sync_groups($mode);
      }
      if (($kind === 'all' || $kind === 'events') && $this->settings->import_events()) {
        $this->sync_events($mode);
      }
    } finally {
      if (!$dry_run) {
        $this->state->release_lock();
      }
    }
    $this->report['api_calls'] = $this->client->calls() - $calls_before;
    return $this->finish($this->report['errors'] ? 'error' : 'ok');
  }

  private function finish(string $status, string $error = ''): array {
    if ($error !== '') {
      $this->report['errors'][] = $error;
    }
    $this->report['status'] = $status;
    $this->report['finished'] = gmdate('c');
    if (!$this->dry_run && $status !== 'locked') {
      $log = $this->report;
      unset($log['changes']);
      $this->state->log_run($log);
    }
    return $this->report;
  }

  // ---------------- Groups ----------------

  private function group_list_url(bool $sparse): string {
    $url = Client::BASE . '/groups/v2/groups?where[archive_status]=not_archived&include=enrollment,group_type';
    if ($sparse) {
      // tag_ids is "only available when requested with the ?fields param" (Groups reference). The exact
      // sparse-fieldset form is UNVERIFIED against real data; a failure falls back to per-group tag calls.
      $attrs = array_unique(array_merge(self::GROUP_ATTRIBUTES, $this->field_map_roots(), ['enrollment', 'group_type']));
      $url .= '&fields[Group]=' . implode(',', $attrs);
    }
    return $url;
  }

  private function field_map_roots(): array {
    $roots = [];
    foreach (preg_split('/\R/', $this->settings->group_field_map()) ?: [] as $line) {
      $line = trim($line);
      if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
        continue;
      }
      $root = trim(explode('.', explode('=', $line, 2)[0])[0]);
      if ($root !== '' && preg_match('/^[a-z_]+$/', $root)) {
        $roots[] = $root;
      }
    }
    return $roots;
  }

  private function sync_groups(string $mode): void {
    $sparse = $this->settings->get('group_tags_via', 'fields') === 'fields';
    $pages = $this->client->pages_by_links($this->group_list_url($sparse));
    if ($pages === null && $sparse) {
      $this->report['errors'][] = 'Group list with fields[Group] failed; retried without it (tags fetched per group).';
      $sparse = false;
      $pages = $this->client->pages_by_links($this->group_list_url(false));
    }
    if ($pages === null) {
      $this->report['errors'][] = 'Could not read the Planning Center group list.';
      $this->report['read_failed'] = true;
      return;
    }

    $items = [];
    $statuses = [];
    $types = [];
    foreach ($pages as $page) {
      $statuses += GroupMapper::enrollment_statuses($page);
      foreach (($page['included'] ?? []) as $inc) {
        if (($inc['type'] ?? '') === 'GroupType' && isset($inc['id'])) {
          $types[(string) $inc['id']] = ['id' => (string) $inc['id'], 'name' => (string) ($inc['attributes']['name'] ?? '')];
        }
      }
      foreach (($page['data'] ?? []) as $item) {
        $items[] = $item;
      }
    }

    $has_tag_ids = false;
    foreach ($items as $item) {
      if (isset($item['attributes']) && array_key_exists('tag_ids', $item['attributes'])) {
        $has_tag_ids = true;
        break;
      }
    }

    $filters = $this->group_filters();
    $tag_map = $filters || $this->rules_need_tags() ? $this->tags->get('groups') : null;
    $rules = $this->group_rules();
    $seen = [];

    foreach ($items as $item) {
      $id = (string) ($item['id'] ?? '');
      if ($id === '') {
        continue;
      }
      $seen[] = $id;
      $tag_ids = $has_tag_ids ? Filters::tag_ids($item) : (($filters || $this->rules_need_tags()) ? $this->group_tag_ids_by_call($id) : []);
      if ($tag_ids === null) {
        $this->count('failed');
        $this->report['errors'][] = "Tags for group {$id} could not be read; group left as is.";
        continue;
      }
      list($include, $reason) = Filters::include_group($item, $rules, $statuses, $tag_ids);
      if (!$include) {
        $this->count('skipped');
        continue;
      }
      $type = $types[Filters::group_type_id($item)] ?? null;
      $terms = ($filters && $tag_map !== null) ? Filters::terms_for('groups', $filters, $tag_ids, $tag_map, $type) : null;
      $this->save('groups', $id, $this->group_plan($item, $terms));
    }

    if ($mode === 'full') {
      $this->cleanup('groups', $seen);
    }
  }

  private function group_plan(array $item, ?array $terms): array {
    $source_meta = $this->settings->use_source_meta();
    return [
      'title' => GroupMapper::title($item),
      'content' => GroupMapper::content($item),
      'meta' => $source_meta ? [] : GroupMapper::legacy_meta($item),
      'fields' => $source_meta ? GroupMapper::field_map_values($this->settings->group_field_map(), $item['attributes'] ?? []) : [],
      'source_url' => GroupMapper::source_url($item),
      'terms' => $terms,
    ];
  }

  // null when the call failed
  private function group_tag_ids_by_call(string $group_id): ?array {
    $items = $this->client->all_by_links(Client::BASE . "/groups/v2/groups/{$group_id}/tags");
    return $items === null ? null : array_map(function ($t) { return (string) ($t['id'] ?? ''); }, $items);
  }

  private function group_rules(): array {
    $rules = $this->settings->get('group_rules', null);
    return is_array($rules) ? $rules : Filters::LEGACY_GROUP_RULES;
  }

  private function rules_need_tags(): bool {
    $rules = $this->group_rules();
    return !empty($rules['tags_any']) || !empty($rules['tags_none']);
  }

  // Saved filters, or (Legacy, no filters saved) every PCO tag group as a group_* taxonomy like 1.x.
  private function group_filters(): array {
    $saved = $this->settings->get('group_filters', null);
    if (is_array($saved)) {
      return $saved;
    }
    if ($this->settings->use_source_meta()) {
      return []; // AK sites choose which tag groups become filters
    }
    $map = $this->tags->get('groups');
    $out = [];
    foreach (($map['groups'] ?? []) as $gid => $name) {
      $out[] = ['source' => "tag_group:{$gid}", 'taxonomy' => 'group_' . sanitize_title($name), 'label' => $name];
    }
    return $out;
  }

  // ---------------- Events ----------------

  public function window_end(): string {
    $max = (int) apply_filters('pco_sync/event_window_months_max', 6);
    $months = Filters::window_months($this->settings->get('event_window_months', 6), $max);
    return gmdate('Y-m-d\TH:i:s\Z', strtotime("+{$months} months"));
  }

  private function sync_events(string $mode): void {
    $started = time();
    $cursor = $this->state->cursor('events_updated_since');
    $delta = $mode === 'delta' && $cursor !== '';
    $url = Client::BASE . '/calendar/v2/event_instances?filter=future&include=event,tags&order=starts_at&where[starts_at][lte]=' . rawurlencode($this->window_end());
    if ($delta) {
      $since = gmdate('Y-m-d\TH:i:s\Z', max(0, strtotime($cursor) - self::DELTA_OVERLAP));
      $url .= '&where[updated_at][gte]=' . rawurlencode($since);
    }
    $pages = $this->client->pages_by_links($url);
    if ($pages === null) {
      $this->report['errors'][] = 'Could not read Planning Center event instances.';
      $this->report['read_failed'] = true;
      return;
    }

    $events = [];
    $instances = [];
    foreach ($pages as $page) {
      foreach (($page['included'] ?? []) as $inc) {
        if (($inc['type'] ?? '') === 'Event' && isset($inc['id'])) {
          $events[(string) $inc['id']] = $inc;
        }
      }
      foreach (($page['data'] ?? []) as $item) {
        $instances[] = $item;
      }
    }

    $filters = $this->settings->get('event_filters', null);
    $filters = is_array($filters) ? $filters : [];
    $tag_map = $filters ? $this->tags->get('calendar') : null;
    $only_visible = (bool) (($this->settings->get('event_rules', [])['visible_in_church_center'] ?? true));
    $seen = [];

    foreach ($instances as $instance) {
      $id = (string) ($instance['id'] ?? '');
      $a = $instance['attributes'] ?? [];
      $event_id = (string) ($instance['relationships']['event']['data']['id'] ?? '');
      $event = $events[$event_id] ?? null;
      if ($id === '' || !$event || empty($a['starts_at'])) {
        $this->count('skipped');
        continue;
      }
      if (!empty($a['canceled']) || ($only_visible && empty($event['attributes']['visible_in_church_center']))) {
        $this->count('skipped'); // not seen: a previously imported copy is cleaned up on the next full run
        continue;
      }
      $seen[] = $id;
      $tag_ids = array_map(function ($t) { return (string) ($t['id'] ?? ''); }, (array) ($instance['relationships']['tags']['data'] ?? []));
      $terms = ($filters && $tag_map !== null) ? Filters::terms_for('calendar', $filters, $tag_ids, $tag_map) : null;
      $this->save('events', $id, $this->event_plan($instance, $event, $terms));
    }

    if (!$delta) {
      $this->cleanup('events', $seen);
    }
    if (!$this->dry_run && !$this->report['errors']) {
      $this->state->set_cursor('events_updated_since', gmdate('c', $started));
    }
  }

  private function event_plan(array $instance, array $event, ?array $terms): array {
    $a = $instance['attributes'] ?? [];
    $event_meta = EventMapper::event_meta($event);
    $event_id = (string) $event['id'];
    $start = (string) ($a['starts_at'] ?? '');
    $end = (string) ($a['ends_at'] ?? '');
    if ($this->settings->use_source_meta()) {
      $fields = EventMapper::ak_instance_fields($a, $start, $end);
      if ($event_meta['sign-up-form--link'] !== '') {
        $fields['ak_event_registration_url'] = $event_meta['sign-up-form--link'];
      }
      return [
        'title' => (string) ($event['attributes']['name'] ?? ''),
        'content' => (string) ($event['attributes']['description'] ?? ''),
        'meta' => [$this->settings->event_id_key() => $event_id],
        'fields' => $fields,
        'source_url' => (string) ($a['church_center_url'] ?? ''),
        'terms' => $terms,
      ];
    }
    return [
      'title' => (string) ($event['attributes']['name'] ?? ''),
      'content' => (string) ($a['recurrence_description'] ?? ''), // 1.x stored this as the post content
      'meta' => [$this->settings->event_id_key() => $event_id] + EventMapper::legacy_instance_meta((string) $instance['id'], $start, $end, $event_meta),
      'fields' => [],
      'source_url' => '',
      'terms' => $terms,
    ];
  }

  // ---------------- Writing ----------------

  public static function plan_hash(array $plan): string {
    return md5(wp_json_encode($plan));
  }

  private function save(string $kind, string $id, array $plan): void {
    $hash = self::plan_hash($plan);
    $post_id = $this->upserter->find_post_id($kind, $id);
    $source_meta = $this->settings->use_source_meta();

    if ($post_id && $source_meta && get_post_meta($post_id, $this->settings->prov_key($kind, 'ak_sync_lock'), true)) {
      $this->count('locked');
      return;
    }
    if ($post_id && get_post_status($post_id) !== 'trash' && get_post_meta($post_id, self::HASH_KEY, true) === $hash) {
      $this->count('unchanged');
      return;
    }
    if ($this->dry_run) {
      $this->count($post_id ? 'updated' : 'created');
      $this->record_change($kind, $id, $post_id, $plan);
      return;
    }

    $saved = $this->upserter->upsert($kind, $id, $plan['title'], $plan['content']);
    if (!$saved) {
      $this->count('failed');
      return;
    }
    $this->upserter->write_meta($saved, $plan['meta']);
    $this->upserter->write_fields($saved, $plan['fields']);
    if ($source_meta) {
      $this->upserter->write_source_fields($kind, $saved, $plan['source_url']);
    }
    if (is_array($plan['terms'])) {
      $this->apply_terms($saved, $kind, $plan['terms']);
    }
    update_post_meta($saved, self::HASH_KEY, $hash);
    $this->count($post_id ? 'updated' : 'created');
  }

  private function record_change(string $kind, string $id, int $post_id, array $plan): void {
    if (count($this->report['changes']) >= self::MAX_CHANGES) {
      return;
    }
    $diff = [];
    $old_title = $post_id ? (string) get_post_field('post_title', $post_id) : '';
    if ($old_title !== $plan['title']) {
      $diff['post_title'] = [$old_title, $plan['title']];
    }
    foreach ($plan['meta'] + $plan['fields'] as $key => $value) {
      $old = $post_id ? (string) get_post_meta($post_id, $key, true) : '';
      if ($old !== (string) $value) {
        $diff[$key] = [$old, (string) $value];
      }
    }
    $this->report['changes'][] = ['kind' => $kind, 'source_id' => $id, 'post_id' => $post_id, 'action' => $post_id ? 'update' : 'create', 'title' => $plan['title'], 'diff' => $diff];
  }

  // Replace the post's terms in each configured taxonomy. Terms keep the PCO name unless a label override
  // is set; term meta pco_key ("groups:tag:12") ties a term to its PCO tag even after a rename.
  private function apply_terms(int $post_id, string $kind, array $by_taxonomy): void {
    foreach ($by_taxonomy as $taxonomy => $terms) {
      if (!taxonomy_exists($taxonomy)) {
        register_taxonomy($taxonomy, $this->settings->post_type_for($kind), ['label' => $taxonomy, 'public' => true, 'hierarchical' => false]);
      }
      $ids = [];
      foreach ($terms as $term) {
        $term_id = $this->term_id($taxonomy, $term);
        if ($term_id) {
          $ids[] = $term_id;
        }
      }
      wp_set_object_terms($post_id, $ids, $taxonomy, false);
    }
  }

  private function term_id(string $taxonomy, array $term): int {
    $found = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'ids', 'number' => 1, 'meta_query' => [['key' => 'pco_key', 'value' => $term['pco_key']]]]);
    if (!is_wp_error($found) && $found) {
      $term_id = (int) $found[0];
      $current = get_term($term_id, $taxonomy);
      if ($current && !is_wp_error($current) && html_entity_decode($current->name, ENT_QUOTES) !== $term['name']) {
        wp_update_term($term_id, $taxonomy, ['name' => $term['name']]); // label override changed
      }
      return $term_id;
    }
    $existing = term_exists($term['name'], $taxonomy);
    if ($existing) {
      $term_id = (int) (is_array($existing) ? $existing['term_id'] : $existing);
    } else {
      $created = wp_insert_term($term['name'], $taxonomy, ['description' => 'Imported from Planning Center']);
      if (is_wp_error($created)) {
        return 0;
      }
      $term_id = (int) $created['term_id'];
    }
    update_term_meta($term_id, 'pco_key', $term['pco_key']);
    update_term_meta($term_id, 'pco_name', $term['pco_name']);
    return $term_id;
  }

  private function cleanup(string $kind, array $seen): void {
    if ($this->settings->get('cleanup', 'trash') !== 'trash') {
      return;
    }
    if (!$seen) {
      $this->report['errors'][] = "Cleanup skipped for {$kind}: Planning Center returned nothing.";
      return;
    }
    $meta_key = $this->settings->source_id_key($kind);
    $imported = get_posts([
      'post_type' => $this->settings->post_type_for($kind),
      'post_status' => Upserter::LIVE_STATUSES,
      'posts_per_page' => -1,
      'fields' => 'ids',
      'meta_query' => array_merge([['key' => $meta_key, 'compare' => 'EXISTS']], $this->settings->source_system_clauses($kind)),
    ]);
    $missing = Cleanup::missing($imported, function ($p) use ($meta_key) { return (string) get_post_meta($p, $meta_key, true); }, $seen);
    if (!$missing) {
      return;
    }
    $max = (float) apply_filters('planning_center_cleanup_max_fraction', 0.5);
    if (!Cleanup::within_guard(count($imported), count($missing), $max)) {
      $this->report['errors'][] = 'Cleanup stopped: ' . count($missing) . ' of ' . count($imported) . " {$kind} posts would be removed (safety limit).";
      return;
    }
    foreach ($missing as $post_id) {
      if ($this->dry_run) {
        $this->report['changes'][] = ['kind' => $kind, 'post_id' => $post_id, 'action' => 'trash', 'title' => get_the_title($post_id), 'diff' => []];
      } else {
        wp_trash_post($post_id);
      }
      $this->count('trashed');
    }
  }

  private function count(string $key): void {
    $this->report['counts'][$key]++;
  }
}
