<?php
namespace ArtSpeak\PcoSync\Admin;

use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Plugin;
use ArtSpeak\PcoSync\Presets;
use ArtSpeak\PcoSync\Settings;

if (!defined('ABSPATH')) exit;

// 2.0 admin: six screens on the ArtSpeak admin UI kit (separate admin.php?page= routes, as the kit expects).
// Every change goes through admin-post.php with a per-action nonce and manage_options. Notices are kept per
// user in a short transient, so nothing the user typed is reflected through the URL.
final class App {
  const CAP = 'manage_options';
  const LEGACY_SLUG = 'planning-center-importer';
  const PAGES = [
    'overview' => ['artspeak-pco-sync', 'Overview'],
    'connection' => ['artspeak-pco-sync-connection', 'Connection'],
    'content' => ['artspeak-pco-sync-content', 'What to sync'],
    'filters' => ['artspeak-pco-sync-filters', 'Filters'],
    'schedule' => ['artspeak-pco-sync-schedule', 'Schedule & cleanup'],
    'activity' => ['artspeak-pco-sync-activity', 'Activity'],
  ];
  const OPS = ['sync_now', 'preview', 'test_connection', 'refresh_tags', 'apply_preset', 'clear_lock', 'clear_preview', 'oauth_disconnect', 'use_pat', 'claim_site', 'webhooks_enable', 'webhooks_disable'];
  const PREVIEW_TTL = HOUR_IN_SECONDS;

  private $plugin;
  private $kit = false;

  public function __construct(Plugin $plugin) {
    $this->plugin = $plugin;
  }

  public function hooks(string $plugin_file): void {
    $this->kit = Kit::load($plugin_file);
    add_action('admin_menu', [$this, 'menu']);
    add_action('admin_init', [$this, 'register_setting']);
    add_action('admin_post_pco_sync_save', [$this, 'post_save']);
    add_action('admin_post_pco_sync_action', [$this, 'post_action']);
    $this->plugin->connect->hooks();
    add_action('admin_init', [$this->plugin->schedule, 'maybe_ensure']);
    if ($this->kit) {
      add_action('admin_enqueue_scripts', ['\ArtSpeak\Framework\UI\Panel', 'enqueue']);
      add_filter('admin_body_class', ['\ArtSpeak\Framework\UI\Panel', 'body_class']);
    }
    // Keep Settings > Planning Center highlighted on the hidden sub-screens.
    add_filter('parent_file', function ($file) {
      return $this->screen_from_page((string) ($_GET['page'] ?? '')) ? 'options-general.php' : $file;
    });
    add_filter('submenu_file', function ($file) {
      return $this->screen_from_page((string) ($_GET['page'] ?? '')) ? self::PAGES['overview'][0] : $file;
    });

  }

  // The option keeps its 1.x sanitizer for options.php posts; the 2.0 screens save through Settings::save().
  public function register_setting(): void {
    register_setting(Settings::OPTION, Settings::OPTION, ['sanitize_callback' => [$this->plugin->settings, 'sanitize']]);
  }

  public static function url(string $screen, array $args = []): string {
    $slug = self::PAGES[$screen][0] ?? self::PAGES['overview'][0];
    return add_query_arg(array_merge(['page' => $slug], $args), admin_url('admin.php'));
  }

  public function screen_from_page(string $page): string {
    foreach (self::PAGES as $screen => [$slug]) {
      if ($slug === $page) {
        return $screen;
      }
    }
    return '';
  }

  public function menu(): void {
    add_options_page('Planning Center', 'Planning Center', self::CAP, self::PAGES['overview'][0], [$this, 'render']);
    foreach (self::PAGES as $screen => [$slug, $title]) {
      if ($screen !== 'overview') {
        $hook = add_submenu_page('', 'Planning Center: ' . $title, $title, self::CAP, $slug, [$this, 'render']);
        if ($hook) {
          // Hidden pages get no admin title from the menu; set it so admin-header.php has one.
          add_action('load-' . $hook, function () use ($title) {
            $GLOBALS['title'] = 'Planning Center: ' . $title;
          });
        }
      }
    }
    // Old bookmark (Settings > Planning Center Importer) lands on the new Overview.
    $hook = add_submenu_page('', 'Planning Center', 'Planning Center', self::CAP, self::LEGACY_SLUG, '__return_null');
    if ($hook) {
      add_action('load-' . $hook, function () {
        wp_safe_redirect(self::url('overview'));
        exit;
      });
    }
  }

  public function render(): void {
    if (!current_user_can(self::CAP)) {
      wp_die(esc_html__('Sorry, you are not allowed to manage Planning Center sync.'), 403);
    }
    $screen = $this->screen_from_page((string) ($_GET['page'] ?? '')) ?: 'overview';
    (new Screens($this->plugin, $this))->render($screen, $this->take_notices());
  }

  // ---------------- POST handling ----------------

  public function post_save(): void {
    wp_safe_redirect($this->handle('pco_sync_save', wp_unslash($_POST)));
    exit;
  }

  public function post_action(): void {
    wp_safe_redirect($this->handle('pco_sync_action', wp_unslash($_POST)));
    exit;
  }

  public static function nonce_action(string $action, string $what): string {
    return $action . '_' . $what;
  }

  // Checks capability and nonce (wp_die on failure), applies the change, and returns where to go next.
  public function handle(string $action, array $post): string {
    if (!current_user_can(self::CAP)) {
      wp_die(esc_html__('Sorry, you are not allowed to manage Planning Center sync.'), 403);
    }
    if ($action === 'pco_sync_save') {
      $screen = (string) ($post['screen'] ?? '');
      if (!in_array($screen, Forms::SCREENS, true)) {
        wp_die('Unknown screen.', 400);
      }
      check_admin_referer(self::nonce_action($action, $screen));
      $this->save($screen, $post);
      return self::url($screen);
    }
    if ($action === 'pco_sync_action') {
      $op = (string) ($post['op'] ?? '');
      if (!in_array($op, self::OPS, true)) {
        wp_die('Unknown action.', 400);
      }
      check_admin_referer(self::nonce_action($action, $op));
      $back = (string) ($post['back'] ?? 'overview');
      $this->run_op($op, $post);
      return self::url(isset(self::PAGES[$back]) ? $back : 'overview');
    }
    wp_die('Unknown request.', 400);
  }

  private function save(string $screen, array $post): void {
    $p = $this->plugin;
    $ctx = [
      'previewed' => $p->state->cursor('preview_at') !== '',
      'max_months' => (int) apply_filters('pco_sync/event_window_months_max', 6),
      'tag_maps' => ['groups' => $p->tag_map->cached('groups'), 'calendar' => $p->tag_map->cached('calendar'), 'group_types' => $p->tag_map->cached_group_types()],
      'constants' => $p->settings->from_constants(),
    ];
    [$new, $notices] = Forms::apply($screen, $post, $p->settings->raw(), $ctx);
    $p->settings->save($new);
    $p->schedule->ensure();
    foreach ($notices as [$type, $text]) {
      $this->notice($type, $text);
    }
    if (!$notices) {
      $this->notice('ok', 'Saved.');
    }
  }

  private function run_op(string $op, array $post): void {
    $p = $this->plugin;
    switch ($op) {
      case 'sync_now':
        $this->notice('ok', $p->sync_now());
        break;
      case 'preview':
        $report = $p->preview();
        set_transient($this->preview_key(), $report, self::PREVIEW_TTL);
        $failed = !$report['api_calls'] || !empty($report['read_failed']);
        $this->notice($failed ? 'error' : 'ok', $failed ? 'Preview could not read Planning Center: ' . implode(' ', $report['errors']) : 'Preview ready. Nothing was changed.');
        break;
      case 'clear_preview':
        delete_transient($this->preview_key());
        break;
      case 'test_connection':
        foreach ($this->test_connection() as [$type, $text]) {
          $this->notice($type, $text);
        }
        break;
      case 'refresh_tags':
        $ok = $p->tag_map->get('groups', true) !== null && $p->tag_map->group_types(true) !== null;
        if ($p->settings->import_events()) {
          $ok = $ok && $p->tag_map->get('calendar', true) !== null;
        }
        $this->notice($ok ? 'ok' : 'error', $ok ? 'Tag groups and group types reloaded from Planning Center.' : 'Could not read tag groups from Planning Center. Check the connection.');
        break;
      case 'apply_preset':
        $preset = (string) ($post['preset'] ?? '');
        if (!Presets::exists($preset)) {
          $this->notice('error', 'Unknown preset.');
          break;
        }
        $p->settings->save(Presets::apply($preset, $p->settings->raw()));
        $p->schedule->ensure();
        $this->notice('ok', 'Preset applied: ' . Presets::LABELS[$preset] . '. Review What to sync and Filters, then run a preview.');
        break;
      case 'clear_lock':
        $p->state->release_lock();
        $this->notice('ok', 'Sync lock cleared.');
        break;
      case 'oauth_disconnect':
        $p->connect->handle_disconnect(get_current_user_id(), $post, false);
        break;
      case 'use_pat':
        $p->connect->handle_use_pat(get_current_user_id(), $post, false);
        break;
      case 'claim_site':
        $p->connect->handle_claim_site(get_current_user_id(), $post, false);
        break;
      case 'webhooks_enable':
        $res = $p->webhooks->enable();
        $p->schedule->ensure();
        if (!empty($res['ok'])) {
          $parts = [];
          if (!empty($res['created'])) $parts[] = $res['created'] . ' created';
          if (!empty($res['adopted'])) $parts[] = $res['adopted'] . ' active';
          if (!empty($res['rotated'])) $parts[] = $res['rotated'] . ' secret rotated';
          if (!empty($res['activated'])) $parts[] = $res['activated'] . ' reactivated';
          $summary = $parts ? ' (' . implode(', ', $parts) . ')' : '';
          $this->notice('ok', 'Automatic Planning Center webhooks synced' . $summary . '.');
        } else {
          $this->notice('error', (string) ($res['error'] ?: 'Could not enable Planning Center webhooks.'));
        }
        break;
      case 'webhooks_disable':
        $res = $p->webhooks->disable(false);
        $p->schedule->ensure();
        if (!empty($res['ok'])) {
          $this->notice('ok', 'Automatic Planning Center webhooks disabled (' . (int) ($res['deleted'] ?? 0) . ' removed).');
        } else {
          $this->notice('error', (string) ($res['error'] ?: 'Could not disable Planning Center webhooks.'));
        }
        break;
    }
  }

  // One small read per app. Reports the HTTP status only, never the response body.
  public function test_connection(): array {
    $p = $this->plugin;
    $is_oauth = $p->settings->auth_mode() === 'oauth';
    if ($is_oauth) {
      $st = $p->provider()->status();
      if (in_array($st['status'] ?? '', [TokenStore::STATUS_PAUSED_CLONE, TokenStore::STATUS_NEEDS_RECONNECT], true)) {
        return [['error', (string) ($st['error_message'] ?: 'Reconnect Planning Center on this screen.')]];
      }
    }
    if (!$p->settings->has_credentials()) {
      return [['error', $is_oauth ? 'Connect to Planning Center first.' : 'Add the Application ID and Secret first.']];
    }
    $out = [];
    $apps = ['Groups' => '/groups/v2/groups?per_page=1'];
    if ($p->settings->import_events()) {
      $apps['Calendar'] = '/calendar/v2/events?per_page=1';
    }
    foreach ($apps as $name => $path) {
      $res = $p->client->get(Client::BASE . $path);
      if ($res->ok()) {
        $out[] = ['ok', "{$name}: connected."];
      } elseif ($res->is_transport_error()) {
        if ($is_oauth) {
          $after = $p->provider()->status();
          if (($after['status'] ?? '') === TokenStore::STATUS_BROKER_UNREACHABLE) {
            $out[] = ['error', "{$name}: could not reach the ArtSpeak connection service."];
            continue;
          }
          if (($after['status'] ?? '') === TokenStore::STATUS_NEEDS_RECONNECT) {
            $out[] = ['error', "{$name}: Planning Center access has expired or was removed. Reconnect to resume syncing."];
            continue;
          }
        }
        $out[] = ['error', "{$name}: could not reach Planning Center."];
      } elseif (in_array($res->code, [401, 403], true)) {
        if ($is_oauth) {
          if ($res->code === 401) {
            $out[] = ['error', "{$name}: Planning Center refused the connection (HTTP 401). Reconnect on this screen."];
          } else {
            $out[] = ['error', "{$name}: Planning Center refused access to {$name} (HTTP 403). Check that the connected Planning Center user can read {$name}."];
          }
        } else {
          $out[] = ['error', "{$name}: Planning Center refused the credentials (HTTP {$res->code}). Check the Application ID and Secret, and that the token can read {$name}."];
        }
      } else {
        $out[] = ['error', "{$name}: Planning Center answered HTTP {$res->code}."];
      }
    }
    return $out;
  }

  // ---------------- Notices and preview (per user) ----------------

  public function preview_key(): string {
    return 'pco_sync_preview_' . get_current_user_id();
  }

  public function preview(): ?array {
    $report = get_transient($this->preview_key());
    return is_array($report) ? $report : null;
  }

  public function notice(string $type, string $text): void {
    $key = 'pco_sync_notice_' . get_current_user_id();
    $list = get_transient($key);
    $list = is_array($list) ? $list : [];
    $list[] = [$type, $text];
    set_transient($key, $list, 5 * MINUTE_IN_SECONDS);
  }

  public function take_notices(): array {
    $key = 'pco_sync_notice_' . get_current_user_id();
    $list = get_transient($key);
    delete_transient($key);
    return is_array($list) ? $list : [];
  }
}
