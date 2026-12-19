<?php
namespace ArtSpeak\PcoSync\Admin;

use ArtSpeak\Framework\UI\Button;
use ArtSpeak\Framework\UI\ChoiceField;
use ArtSpeak\Framework\UI\Dialog;
use ArtSpeak\Framework\UI\Diff;
use ArtSpeak\Framework\UI\FieldGroup;
use ArtSpeak\Framework\UI\Panel;
use ArtSpeak\Framework\UI\Section;
use ArtSpeak\Framework\UI\SelectField;
use ArtSpeak\Framework\UI\Table;
use ArtSpeak\Framework\UI\TextField;
use ArtSpeak\PcoSync\Auth\TokenStore;
use ArtSpeak\PcoSync\Mapping\Filters;
use ArtSpeak\PcoSync\Plugin;
use ArtSpeak\PcoSync\Presets;
use ArtSpeak\PcoSync\Sync\Schedule;
use ArtSpeak\PcoSync\Sync\State;

if (!defined('ABSPATH')) exit;

// Views for the six screens. Only kit pieces (asp-*) and native elements (<dialog>, <details>); no screen CSS or JS.
// Saved secrets are never printed. Every form posts to admin-post.php with its own nonce.
final class Screens {
  const SHOW_CHANGES = 50;

  private $p;
  private $app;

  public function __construct(Plugin $plugin, App $app) {
    $this->p = $plugin;
    $this->app = $app;
  }

  public function render(string $screen, array $notices): void {
    if (!class_exists('\ArtSpeak\Framework\UI\Panel')) {
      echo '<div class="wrap"><h1>Planning Center</h1><p>The ArtSpeak admin UI kit is missing (vendor/artspeak-admin-ui). Reinstall the plugin.</p></div>';
      return;
    }
    $method = 'screen_' . $screen;
    $intro = [
      'overview' => 'Planning Center is the source. This site keeps a copy of the groups and events you choose, in your church\'s own words.',
      'connection' => 'How this site signs in to Planning Center, and where Planning Center sends change notices.',
      'content' => 'Which groups and events come over, and which posts they become.',
      'filters' => 'Turn your Planning Center tag groups into the filters visitors see. Names come from Planning Center; change a label here only when the site should say it differently.',
      'schedule' => 'Webhooks bring changes in as they happen. The schedule is the safety net that catches anything they miss.',
      'activity' => 'Recent sync runs, newest first.',
    ];
    $nav = [];
    foreach (App::PAGES as $id => [$slug, $label]) {
      $nav[] = ['id' => $id, 'label' => $label, 'url' => App::url($id)];
    }
    Panel::open([
      'product' => 'Planning Center Sync',
      'kicker' => 'v' . PCO_SYNC_VERSION,
      'nav' => $nav,
      'current' => $screen,
      'heading' => App::PAGES[$screen][1],
      'lede' => $intro[$screen],
      'toc' => $this->toc($screen),
      'elsewhere' => [],
      'nav_aria' => 'Planning Center Sync screens',
    ]);
    $this->notices($notices);
    $this->$method();
    Panel::close();
  }

  private function toc(string $screen): array {
    $items = [
      'overview' => ['status' => 'Status', 'preview' => 'Preview changes', 'last-run' => 'Last run'],
      'connection' => ['account' => 'Account', 'webhook' => 'Webhook', 'advanced' => 'Advanced'],
      'content' => ['preset' => 'Preset', 'engine' => 'Sync engine', 'targets' => 'Where posts go', 'groups' => 'Groups', 'events' => 'Events', 'advanced' => 'Advanced'],
      'filters' => ['filters-groups' => 'Group filters', 'filters-events' => 'Event filters'],
      'schedule' => ['automatic' => 'Automatic sync', 'webhooks' => 'Webhooks', 'safety-net' => 'Safety-net schedule', 'cleanup' => 'Cleanup'],
      'activity' => ['runs' => 'Runs', 'upgrade' => 'Upgrade'],
    ][$screen];
    $out = [];
    foreach ($items as $id => $label) {
      $out[] = ['label' => $label, 'href' => '#' . $id];
    }
    return $out;
  }

  // ---------------- Shared bits ----------------

  private function notices(array $notices): void {
    foreach ($notices as [$type, $text]) {
      $error = $type === 'error';
      printf('<div class="asp-finding %s" role="%s"><div class="asp-finding__main"><span class="asp-finding__post">%s</span></div></div>', $error ? 'sev-fix' : 'sev-info', $error ? 'alert' : 'status', esc_html($text));
    }
  }

  private function note(string $severity, string $text, string $title = ''): void {
    // Kit finding: __post is the headline, __rule the muted line (__text is reserved for quoted source text).
    echo '<div class="asp-finding sev-' . esc_attr($severity) . '"><div class="asp-finding__main">';
    if ($title !== '') {
      echo '<span class="asp-finding__post">' . esc_html($title) . '</span><div class="asp-finding__rule">' . esc_html($text) . '</div>';
    } else {
      echo '<span class="asp-finding__post">' . esc_html($text) . '</span>';
    }
    echo '</div></div>';
  }

  private function pill(string $severity, string $text): string {
    return '<span class="asp-pill ' . esc_attr($severity) . '">' . esc_html($text) . '</span>';
  }

  private function row(string $name, string $desc, string $pill_html = '', string $sev = 'info'): void {
    echo '<div class="asp-rule sev-' . esc_attr($sev) . '"><div class="asp-rule__bar"><div class="asp-rule__name">' . esc_html($name);
    if ($desc !== '') {
      echo '<span class="asp-rule__desc">' . esc_html($desc) . '</span>';
    }
    echo '</div>' . $pill_html . '</div></div>'; // $pill_html is built by pill() and already escaped
  }

  private function hidden(string $name, string $value): void {
    printf('<input type="hidden" name="%s" value="%s" />', esc_attr($name), esc_attr($value));
  }

  private function form_open(string $screen, string $id = ''): void {
    printf('<form method="post" action="%s"%s>', esc_url(admin_url('admin-post.php')), $id !== '' ? ' id="' . esc_attr($id) . '"' : '');
    $this->hidden('action', 'pco_sync_save');
    $this->hidden('screen', $screen);
    wp_nonce_field(App::nonce_action('pco_sync_save', $screen));
  }

  private function form_close(string $label = 'Save changes'): void {
    echo '<div class="asp-rule__actions">';
    Button::render(['label' => $label]);
    echo '</div></form>';
  }

  // A one-button form for an action. $args: variant, back, fields (extra hidden fields), id, label.
  private function action_form(string $op, string $label, array $args = []): void {
    $id = (string) ($args['id'] ?? '');
    printf('<form method="post" action="%s"%s>', esc_url(admin_url('admin-post.php')), $id !== '' ? ' id="' . esc_attr($id) . '"' : '');
    $this->hidden('action', 'pco_sync_action');
    $this->hidden('op', $op);
    $this->hidden('back', (string) ($args['back'] ?? 'overview'));
    foreach ((array) ($args['fields'] ?? []) as $k => $v) {
      $this->hidden((string) $k, (string) $v);
    }
    wp_nonce_field(App::nonce_action('pco_sync_action', $op));
    if (empty($args['no_button'])) {
      Button::render(['label' => $label, 'variant' => (string) ($args['variant'] ?? 'primary')]);
    }
    echo '</form>';
  }

  // A button that opens a native <dialog>; the dialog's confirm button submits a hidden action form.
  private function confirm_action(string $op, string $label, string $title, string $body, array $args = []): void {
    $dialog = 'pco-dlg-' . str_replace('_', '-', $op);
    $form = $dialog . '-form';
    $danger = !empty($args['danger']);
    Button::render(['label' => $label, 'type' => 'button', 'variant' => $danger ? 'danger' : (string) ($args['variant'] ?? 'primary'), 'command' => 'show-modal', 'commandfor' => $dialog]);
    $this->action_form($op, $label, $args + ['id' => $form, 'no_button' => true]);
    Dialog::open($dialog, ['title' => $title, 'danger' => $danger]);
    echo '<p>' . esc_html($body) . '</p>';
    Dialog::actions_open();
    Button::render(['label' => 'Cancel', 'type' => 'button', 'variant' => 'quiet', 'command' => 'close', 'commandfor' => $dialog, 'autofocus' => true]);
    Button::render(['label' => (string) ($args['confirm'] ?? $label), 'variant' => $danger ? 'danger' : 'primary', 'form' => $form]);
    Dialog::actions_close();
    Dialog::close();
  }

  private function when($value): string {
    if ($value === true) {
      return 'running now';
    }
    if (!$value) {
      return '';
    }
    $ts = is_numeric($value) ? (int) $value : strtotime((string) $value);
    return $ts ? wp_date('M j, Y g:i a T', $ts) : '';
  }

  private function counts_text(array $counts): string {
    $parts = [];
    foreach (['created', 'updated', 'unchanged', 'skipped', 'trashed', 'failed'] as $k) {
      if (!empty($counts[$k])) {
        $parts[] = (int) $counts[$k] . ' ' . $k;
      }
    }
    return $parts ? implode(', ', $parts) : 'no changes';
  }

  private function status_pill(string $status): string {
    $map = ['ok' => ['info', 'ok'], 'error' => ['fix', 'error'], 'locked' => ['warn', 'skipped (locked)'], 'queued' => ['info', 'queued']];
    [$sev, $text] = $map[$status] ?? ['warn', $status];
    return $this->pill($sev, $text);
  }

  private function previewed(): bool {
    return $this->p->state->cursor('preview_at') !== '';
  }

  // ---------------- Overview ----------------

  private function screen_overview(): void {
    $s = $this->p->settings;
    $runs = $this->p->state->runs();
    $last = $runs[0] ?? null;
    $next = $this->p->schedule->next_runs();

    $auth_status = $this->p->provider()->status();
    if ($s->auth_mode() === 'oauth' && ($auth_status['status'] ?? '') === TokenStore::STATUS_PAUSED_CLONE) {
      $bound = (string) ($auth_status['bound_home'] ?? '');
      $this->note('warn', ($auth_status['pause_reason'] ?? '') === 'constant'
        ? 'Planning Center OAuth is paused on this site by PCO_SYNC_OAUTH_PAUSE in wp-config.php.'
        : 'This site is a copy of ' . ($bound !== '' ? $bound : 'another site') . '. Planning Center sync is paused here so it cannot disconnect the live site.', 'Sync paused (copied site)');
    } elseif ($s->auth_mode() === 'oauth' && ($auth_status['status'] ?? '') === TokenStore::STATUS_NEEDS_RECONNECT) {
      $this->note('fix', 'Planning Center access has expired or was removed. Reconnect to resume syncing.', 'Needs reconnect');
    } elseif ($s->auth_mode() === 'oauth' && ($auth_status['status'] ?? '') === TokenStore::STATUS_BROKER_UNREACHABLE) {
      $this->note('warn', 'Could not reach the ArtSpeak connection service.', 'Connection service unreachable');
    } elseif (!$s->has_credentials()) {
      $this->note('warn', 'Connect your Planning Center account on the Connection screen to start.', 'Not connected');
    }
    if (!$this->previewed()) {
      $this->note('warn', 'Run Preview changes to see what a full sync would do. The schedule and cleanup stay off until a preview has run.', 'Preview first');
    }

    Section::open('status', 'Status');
    $this->row('Sync', $s->sync_enabled() ? 'Webhooks and the schedule run automatically.' : 'Nothing runs automatically. Turn it on under Schedule & cleanup.', $this->pill($s->sync_enabled() ? 'info' : 'warn', $s->sync_enabled() ? 'on' : 'off'), $s->sync_enabled() ? 'info' : 'warn');
    $this->row('Preset', Presets::LABELS[$s->preset()] . ' · ' . ($s->engine() === 'v2' ? '2.0 engine' : '1.x compatible engine') . ' · groups → ' . $s->post_type_for('groups') . ($s->import_events() ? ', events → ' . $s->post_type_for('events') : ', events off'), $this->pill('site', $s->preset()));
    $hook_last = $this->p->state->cursor('webhook_last');
    $managed_count = count($this->p->webhooks->public_subscriptions());
    if ($this->p->schedule->webhooks_on()) {
      $via = $managed_count > 0 ? $managed_count . ' managed' : 'manual secret';
      $summary = 'Groups: webhooks ON (' . $via . ')' . ($s->import_events() ? ' · Events: hourly quick sync (Planning Center has no Calendar event webhooks)' : '') . '. ';
      $this->row('Webhooks', $summary . ($hook_last ? 'Last delivery ' . $this->when($hook_last) . '.' : 'No delivery received yet.'), $this->pill('info', 'primary'));
    } else {
      $this->row('Webhooks', $s->engine() === 'v2' ? 'Off. Enable automatic webhooks on the Connection screen, or rely on the hourly quick sync when the schedule is on.' : 'The 1.x compatible engine imports each webhook delivery directly.', $this->pill('warn', 'off'), 'warn');
    }
    $sched = [];
    if ($next['full']) {
      $sched[] = 'full sync ' . $this->when($next['full']);
    }
    if ($next['delta']) {
      $sched[] = 'quick sync ' . $this->when($next['delta']);
    }
    $this->row('Schedule', $sched ? 'Next: ' . implode('; ', $sched) . '.' : 'Not scheduled.', $this->pill($sched ? 'info' : 'warn', $sched ? 'on' : 'off'), $sched ? 'info' : 'warn');
    $cleanup = $s->get('cleanup', 'trash') === 'trash';
    $this->row('Cleanup', $cleanup ? 'Full syncs move posts that left Planning Center to the trash (stops if more than half would go).' : 'Off. Posts that leave Planning Center stay until removed by hand.', $this->pill($cleanup ? 'info' : 'warn', $cleanup ? 'trash' : 'off'), $cleanup ? 'info' : 'warn');
    Section::close();

    echo '<div class="asp-toolbar"><div class="asp-meta">';
    echo $last ? 'Last run <b>' . esc_html($this->when($last['started'] ?? '')) . '</b> · ' . esc_html($this->counts_text((array) ($last['counts'] ?? []))) : 'No runs yet';
    echo '</div><div class="asp-rule__actions">';
    $this->action_form('preview', 'Preview changes', ['variant' => 'quiet']);
    $this->confirm_action('sync_now', 'Sync now', 'Run a full sync now?', $s->engine() === 'v2'
      ? 'This reads Planning Center and updates this site\'s groups' . ($s->import_events() ? ' and events' : '') . ($cleanup ? ', and moves posts that left Planning Center to the trash.' : '.') . ' It runs in the background; Activity shows the result.'
      : 'This queues the 1.x import of every open group' . ($s->import_events() ? ' and event' : '') . '. It runs in the background.', ['confirm' => 'Sync now']);
    echo '</div></div>';

    Section::open('preview', 'Preview changes');
    $this->preview_block();
    Section::close();

    Section::open('last-run', 'Last run', 0, (bool) $last);
    if (!$last) {
      echo '<div class="asp-empty">No sync has run yet.</div>';
    } else {
      $this->row(ucfirst((string) ($last['trigger'] ?? '')) . ' · ' . ($last['kind'] ?? '') . ' · ' . ($last['mode'] ?? ''), $this->when($last['started'] ?? '') . ' · ' . $this->counts_text((array) ($last['counts'] ?? [])) . ' · ' . (int) ($last['api_calls'] ?? 0) . ' API calls', $this->status_pill((string) ($last['status'] ?? '')), ($last['status'] ?? '') === 'error' ? 'fix' : 'info');
      foreach ((array) ($last['errors'] ?? []) as $error) {
        $this->note('fix', (string) $error);
      }
      echo '<p class="asp-hint"><a class="asp-link" href="' . esc_url(App::url('activity')) . '">All runs</a></p>';
    }
    Section::close();
  }

  private function preview_block(): void {
    $report = $this->app->preview();
    if (!$report) {
      echo '<div class="asp-empty">No preview yet. Preview changes reads Planning Center and lists what a full sync would create, update or move to the trash. Nothing is written.</div>';
      return;
    }
    $c = (array) ($report['counts'] ?? []);
    echo '<div class="asp-toolbar"><div class="asp-meta">Previewed <b>' . esc_html($this->when($report['started'] ?? '')) . '</b> · <b>' . (int) ($c['created'] ?? 0) . '</b> new · <b>' . (int) ($c['updated'] ?? 0) . '</b> changed · <b>' . (int) ($c['trashed'] ?? 0) . '</b> to trash · ' . (int) ($c['unchanged'] ?? 0) . ' unchanged · ' . (int) ($c['skipped'] ?? 0) . ' skipped by your rules</div>';
    $this->action_form('clear_preview', 'Clear', ['variant' => 'quiet']);
    echo '</div>';
    foreach ((array) ($report['errors'] ?? []) as $error) {
      $this->note('warn', (string) $error);
    }
    $changes = (array) ($report['changes'] ?? []);
    if (!$changes) {
      echo '<div class="asp-empty">Everything already matches Planning Center.</div>';
      return;
    }
    $labels = ['create' => ['info', 'New'], 'update' => ['warn', 'Changed'], 'trash' => ['fix', 'Move to trash']];
    foreach (array_slice($changes, 0, self::SHOW_CHANGES) as $change) {
      [$sev, $label] = $labels[$change['action'] ?? ''] ?? ['info', (string) ($change['action'] ?? '')];
      echo '<div class="asp-finding sev-' . esc_attr($sev) . '"><div class="asp-finding__main">';
      echo '<span class="asp-finding__post">' . esc_html((string) ($change['title'] ?? '')) . ' <span class="asp-finding__path">' . esc_html(($change['kind'] ?? '') . (isset($change['source_id']) ? ' · PCO ' . $change['source_id'] : '')) . '</span></span>';
      echo '<div class="asp-finding__rule">' . esc_html($label) . '</div>';
      foreach ((array) ($change['diff'] ?? []) as $field => $pair) {
        echo '<div class="asp-finding__rule"><span class="asp-finding__path">' . esc_html((string) $field) . '</span></div>';
        Diff::render($this->short((string) ($pair[0] ?? '')), $this->short((string) ($pair[1] ?? '')));
      }
      echo '</div></div>';
    }
    if (count($changes) > self::SHOW_CHANGES) {
      echo '<p class="asp-hint">' . esc_html(sprintf('Showing the first %d of %d changes. Run "wp pco sync --dry-run" for the full list.', self::SHOW_CHANGES, count($changes))) . '</p>';
    }
  }

  private function short(string $value): string {
    $text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($value)));
    if ($text === '') {
      return '(empty)';
    }
    return mb_strlen($text) > 140 ? mb_substr($text, 0, 139) . '…' : $text;
  }

  // ---------------- Connection ----------------

  private function oauth_form(string $action, string $label, array $args = []): void {
    $id = (string) ($args['id'] ?? '');
    printf('<form method="post" action="%s"%s>', esc_url(admin_url('admin-post.php')), $id !== '' ? ' id="' . esc_attr($id) . '"' : '');
    $this->hidden('action', 'pco_sync_oauth_' . $action);
    wp_nonce_field('pco_sync_oauth_' . $action);
    if (empty($args['no_button'])) {
      Button::render(['label' => $label, 'variant' => (string) ($args['variant'] ?? 'primary')]);
    }
    echo '</form>';
  }

  private function confirm_oauth(string $action, string $label, string $title, string $body, array $args = []): void {
    $dialog = 'pco-dlg-oauth-' . str_replace('_', '-', $action);
    $form = $dialog . '-form';
    $danger = !empty($args['danger']);
    Button::render(['label' => $label, 'type' => 'button', 'variant' => $danger ? 'danger' : (string) ($args['variant'] ?? 'primary'), 'command' => 'show-modal', 'commandfor' => $dialog]);
    $this->oauth_form($action, $label, $args + ['id' => $form, 'no_button' => true]);
    Dialog::open($dialog, ['title' => $title, 'danger' => $danger]);
    echo '<p>' . esc_html($body) . '</p>';
    Dialog::actions_open();
    Button::render(['label' => 'Cancel', 'type' => 'button', 'variant' => 'quiet', 'command' => 'close', 'commandfor' => $dialog, 'autofocus' => true]);
    Button::render(['label' => (string) ($args['confirm'] ?? $label), 'variant' => $danger ? 'danger' : 'primary', 'form' => $form]);
    Dialog::actions_close();
    Dialog::close();
  }

  private function screen_connection(): void {
    $s = $this->p->settings;
    $raw = $s->raw();
    $const = $s->from_constants();
    $pat_from_const = !empty($const['app_id']) || !empty($const['app_secret']);
    $mode = $s->auth_mode();
    $oauth_raw = $this->p->token_store->read_raw();
    $oauth_status = $this->p->oauth_provider->status();

    Section::open('account', 'Planning Center account');
    if ($mode === 'oauth' && is_array($oauth_raw)) {
      $st = (string) ($oauth_status['status'] ?? TokenStore::STATUS_OK);
      if ($st === TokenStore::STATUS_NEEDS_RECONNECT) {
        $this->note('fix', 'Planning Center access has expired or was removed. Reconnect to resume syncing.', 'Needs reconnect');
      } elseif ($st === TokenStore::STATUS_PAUSED_CLONE) {
        $bound = (string) ($oauth_status['bound_home'] ?? '');
        $pause_msg = ($oauth_status['pause_reason'] ?? '') === 'constant'
          ? 'Planning Center OAuth is paused on this site by PCO_SYNC_OAUTH_PAUSE in wp-config.php.'
          : 'This site is a copy of ' . ($bound !== '' ? $bound : 'another site') . '. Planning Center sync is paused here so it cannot disconnect the live site.';
        $this->note('warn', $pause_msg, 'Sync paused (copied site)');
        echo '<div class="asp-rule__actions">';
        $this->oauth_form('connect', 'Connect this site separately', ['variant' => 'primary']);
        if (($oauth_status['pause_reason'] ?? '') !== 'constant') {
          $this->confirm_oauth(
            'claim_site',
            'This is the live site (it moved)',
            'Mark this site as the live connection?',
            'Only do this if the live site moved to this address. Doing this on a staging copy will cause staging to rotate tokens and disconnect the live site.',
            ['variant' => 'quiet', 'confirm' => 'Mark this site as live']
          );
        }
        echo '</div>';
        echo '<p class="asp-hint">For staging copies, connecting with a Personal Access Token under Advanced is also safe and will not affect the live site.</p>';
      } elseif ($st === TokenStore::STATUS_BROKER_UNREACHABLE) {
        $this->note('warn', 'Could not reach the ArtSpeak connection service. Syncing will resume once it is reachable again.', 'Connection service unreachable');
      }

      $health_map = [
        TokenStore::STATUS_OK => ['info', 'ok'],
        TokenStore::STATUS_NEEDS_RECONNECT => ['fix', 'needs reconnect'],
        TokenStore::STATUS_PAUSED_CLONE => ['warn', 'paused (copied site)'],
        TokenStore::STATUS_BROKER_UNREACHABLE => ['warn', 'connection service unreachable'],
      ];
      [$pill_sev, $pill_label] = $health_map[$st] ?? ['warn', $st];
      $org_label = trim((string) ($oauth_status['org_name'] ?? ''));
      $org_sub = trim((string) ($oauth_status['org_subdomain'] ?? ''));
      $org_desc = $org_label !== '' ? $org_label . ($org_sub !== '' ? ' (' . $org_sub . ')' : '') : 'Connected organization';
      $this->row('Organization', $org_desc, $this->pill($pill_sev, $pill_label), $pill_sev);
      if (($oauth_status['connected_by'] ?? '') !== '') {
        $this->row('Connected by', (string) $oauth_status['connected_by']);
      }
      if (($oauth_status['connected_at'] ?? '') !== '') {
        $this->row('Connected on', $this->when($oauth_status['connected_at']));
      }
      $scopes = trim((string) ($oauth_status['scope'] ?? 'groups calendar'));
      $this->row('Scopes granted', implode(', ', preg_split('/\s+/', $scopes) ?: ['groups', 'calendar']));
      $refreshed = ($oauth_status['refreshed_at'] ?? '') !== '' ? 'Last refreshed ' . $this->when($oauth_status['refreshed_at']) . '.' : 'Renews automatically during sync.';
      $this->row('Access renews automatically', $refreshed);

      echo '<div class="asp-rule__actions">';
      $this->action_form('test_connection', 'Test connection', ['back' => 'connection', 'variant' => 'quiet']);
      $this->oauth_form('connect', 'Reconnect', ['variant' => $st === TokenStore::STATUS_NEEDS_RECONNECT ? 'primary' : 'quiet']);
      $this->confirm_oauth(
        'disconnect',
        'Disconnect',
        'Disconnect from Planning Center?',
        'This revokes access with Planning Center and removes the saved tokens from this site. Imported groups and events are left alone.',
        ['danger' => true, 'confirm' => 'Disconnect']
      );
      echo '</div>';
    } elseif ($mode === 'pat' && ($s->has_pat_credentials() || $pat_from_const)) {
      $desc = $pat_from_const
        ? 'Connected with a Personal Access Token set in wp-config.php.'
        : 'Connected with a Personal Access Token.';
      $this->row('Personal Access Token', $desc, $this->pill('info', 'ok'), 'info');
      echo '<div class="asp-rule__actions">';
      if (!$pat_from_const) {
        $this->oauth_form('connect', 'Switch to Connect with Planning Center', ['variant' => 'primary']);
      }
      $this->action_form('test_connection', 'Test connection', ['back' => 'connection', 'variant' => 'quiet']);
      echo '</div>';
    } else {
      echo '<p class="asp-hint">Sign in with your church\'s Planning Center account and approve access to Groups, Calendar, and Webhooks.</p>';
      echo '<div class="asp-rule__actions">';
      $this->oauth_form('connect', 'Connect with Planning Center', ['variant' => 'primary']);
      echo '</div>';
    }
    Section::close();

    Section::open('webhook', 'Webhook');
    $url = rest_url('planning-center/v1/webhook');
    $managed_subs = $this->p->webhooks->public_subscriptions();
    $has_managed = $this->p->webhooks->has_active();
    $guard = $this->p->webhooks->guard_check();
    $legacy_secret_set = !empty($const['webhook_secret']) || ($raw['webhook_secret'] ?? '') !== '';

    if ($has_managed) {
      $desc = count($managed_subs) . ' Planning Center subscription' . (count($managed_subs) === 1 ? '' : 's') . ' active for Groups.';
      if ($s->import_events()) {
        $desc .= ' Events stay on the hourly quick sync (Planning Center Calendar has no event webhooks).';
      }
      $this->row('Automatic webhooks', $desc, $this->pill('info', 'on'), 'info');
      foreach ($managed_subs as $sub) {
        $this->row((string) $sub['name'], (string) $sub['url'], $this->pill(!empty($sub['active']) ? 'info' : 'warn', !empty($sub['active']) ? 'active' : 'inactive'), !empty($sub['active']) ? 'info' : 'warn');
      }
    } else {
      $desc = 'Registers this site with Planning Center for Groups changes and stores each subscription\'s authenticity secret automatically.';
      if ($s->import_events()) {
        $desc .= ' Events stay on the hourly quick sync (Planning Center Calendar has no event webhooks).';
      }
      $this->row('Automatic webhooks', $desc, $this->pill('warn', 'off'), 'warn');
    }

    if ($mode === 'oauth' && is_array($oauth_raw) && !$this->p->webhooks->oauth_has_webhooks_scope()) {
      $this->note('warn', 'Your current Planning Center connection was authorized before Webhooks access was added. Click Reconnect above to grant Webhooks access, then enable automatic webhooks.', 'Webhooks scope needed');
    }
    if (!$guard['ok'] && $s->has_credentials()) {
      $this->note('warn', (string) $guard['message'], 'Automatic webhooks paused');
    }
    if ($guard['ok']) {
      echo '<div class="asp-rule__actions">';
      if (!$has_managed) {
        $this->action_form('webhooks_enable', 'Enable automatic webhooks', ['back' => 'connection', 'variant' => 'primary']);
      } else {
        $this->action_form('webhooks_enable', 'Re-sync webhooks', ['back' => 'connection', 'variant' => 'quiet']);
        $this->confirm_action(
          'webhooks_disable',
          'Disable webhooks',
          'Disable automatic webhooks?',
          'This removes this site\'s managed webhook subscriptions in Planning Center and clears their saved secrets from WordPress.',
          ['back' => 'connection', 'danger' => true, 'confirm' => 'Disable webhooks']
        );
      }
      echo '</div>';
    }

    $manual_open = !$has_managed && $legacy_secret_set;
    echo '<details' . ($manual_open ? ' open' : '') . '><summary>Manual webhook secret (legacy / PAT)</summary>';
    $this->form_open('connection', 'pco-manual-webhook-form');
    FieldGroup::open('', 'Webhook URL', 'For manual or legacy PAT setups: add this URL in Planning Center Webhooks, then paste that subscription\'s authenticity secret below.', 'pco-webhook-url');
    echo '<input type="url" id="pco-webhook-url" value="' . esc_attr($url) . '" readonly />';
    FieldGroup::close();
    $this->secret_field('webhook_secret', 'Webhook authenticity secret', 'PCO_SYNC_WEBHOOK_SECRET', $const['webhook_secret'], ($raw['webhook_secret'] ?? '') !== '');
    $this->form_close('Save manual secret');
    echo '</details>';
    Section::close();

    $pat_open = ($mode === 'pat' && ($s->has_pat_credentials() || $pat_from_const));
    Section::open('advanced', 'Advanced');
    echo '<details' . ($pat_open ? ' open' : '') . '><summary>Advanced: use a Personal Access Token</summary>';
    $this->form_open('connection', 'pco-pat-form');
    echo '<p class="asp-hint">Use a Planning Center personal access token with read access to Groups' . ($s->import_events() ? ' and Calendar' : '') . '. Saved secrets are never shown again; leave a field blank to keep it.</p>';
    FieldGroup::open('', 'Application ID', $const['app_id'] ? 'Set in wp-config.php (PCO_SYNC_APP_ID).' : '', 'pco-app-id');
    if ($const['app_id']) {
      echo '<input type="text" id="pco-app-id" value="' . esc_attr__('Set in wp-config.php') . '" disabled />';
    } else {
      TextField::render(['id' => 'pco-app-id', 'name' => 'app_id', 'value' => (string) ($raw['app_id'] ?? '')]);
    }
    FieldGroup::close();
    $this->secret_field('app_secret', 'Secret', 'PCO_SYNC_SECRET', $const['app_secret'], ($raw['app_secret'] ?? '') !== '');
    $this->form_close('Save credentials');
    echo '</details>';
    Section::close();

    if ($mode === 'oauth' && $s->has_pat_credentials() && !$pat_from_const) {
      echo '<div class="asp-rule__actions">';
      $this->oauth_form('use_pat', 'Use a Personal Access Token instead', ['variant' => 'quiet']);
      echo '</div>';
    }
  }

  private function secret_field(string $key, string $label, string $constant, bool $from_constant, bool $saved): void {
    FieldGroup::open('', $label, $from_constant ? "Set in wp-config.php ({$constant})." : ($saved ? 'Saved and hidden.' : 'Not set.'), 'pco-' . $key);
    if ($from_constant) {
      echo '<input type="password" class="asp-secret" id="pco-' . esc_attr($key) . '" value="" disabled />';
    } else {
      TextField::render(['type' => 'password', 'id' => 'pco-' . $key, 'name' => $key, 'saved' => $saved]);
    }
    FieldGroup::close();
    if ($saved && !$from_constant) {
      ChoiceField::render(['name' => $key . '_clear', 'label' => 'Remove the saved ' . strtolower($label)]);
    }
  }

  // ---------------- What to sync ----------------

  private function screen_content(): void {
    $s = $this->p->settings;
    $all = $s->all();

    Section::open('preset', 'Preset');
    echo '<p class="asp-hint">A preset sets the post types, ID fields and engine for a kind of site. Credentials, rules, schedule and cleanup are not changed.</p>';
    $form = 'pco-preset-form';
    printf('<form method="post" action="%s" id="%s">', esc_url(admin_url('admin-post.php')), esc_attr($form));
    $this->hidden('action', 'pco_sync_action');
    $this->hidden('op', 'apply_preset');
    $this->hidden('back', 'content');
    wp_nonce_field(App::nonce_action('pco_sync_action', 'apply_preset'));
    $hints = [
      'legacy' => 'groups / events post types, 1.x ID fields, open-enrollment groups only, every tag group as a group_* filter. Same results as 1.x.',
      'ak' => 'ak_group / ak_event with AK Provenance fields (ak_source_system = pco), 2.0 engine. You choose the rules and which tag groups fill ak_ministry_area, ak_audience and ak_campus.',
    ];
    foreach (Presets::LABELS as $key => $label) {
      ChoiceField::render(['type' => 'radio', 'name' => 'preset', 'value' => $key, 'label' => $label . ($s->preset() === $key ? ' (current)' : ''), 'hint' => $hints[$key], 'checked' => $s->preset() === $key]);
    }
    echo '</form><div class="asp-rule__actions">';
    Button::render(['label' => 'Apply preset', 'type' => 'button', 'variant' => 'quiet', 'command' => 'show-modal', 'commandfor' => 'pco-dlg-preset']);
    echo '</div>';
    Dialog::open('pco-dlg-preset', ['title' => 'Apply this preset?']);
    echo '<p>Post types, ID fields and the engine change to the preset\'s values. Switching to Legacy also removes saved group rules and filters. Run a preview afterwards.</p>';
    Dialog::actions_open();
    Button::render(['label' => 'Cancel', 'type' => 'button', 'variant' => 'quiet', 'command' => 'close', 'commandfor' => 'pco-dlg-preset', 'autofocus' => true]);
    Button::render(['label' => 'Apply preset', 'form' => $form]);
    Dialog::actions_close();
    Dialog::close();
    Section::close();

    $this->form_open('content');
    Section::open('engine', 'Sync engine');
    ChoiceField::render(['type' => 'radio', 'name' => 'engine', 'value' => 'legacy', 'label' => '1.x compatible', 'hint' => 'One background job per group or event, as before. Webhook deliveries import directly.', 'checked' => $s->engine() === 'legacy']);
    ChoiceField::render(['type' => 'radio', 'name' => 'engine', 'value' => 'v2', 'label' => '2.0', 'hint' => 'Batched reads, skips unchanged posts, rolling event window. Webhooks queue a quick sync.', 'checked' => $s->engine() === 'v2']);
    Section::close();

    Section::open('targets', 'Where posts go');
    $types = [];
    foreach (get_post_types(['public' => true], 'objects') as $type) {
      if ($type->name !== 'attachment') {
        $types[$type->name] = $type->labels->singular_name . ' (' . $type->name . ')';
      }
    }
    foreach (['group_post_type' => 'Groups become', 'event_post_type' => 'Events become'] as $key => $label) {
      $value = $s->post_type_for($key === 'group_post_type' ? 'groups' : 'events');
      $options = $types;
      if (!isset($options[$value])) {
        $options[$value] = $value . ' (not registered yet)';
      }
      FieldGroup::open('', $label, '', 'pco-' . $key);
      SelectField::render('pco-' . $key, $key, $options, $value);
      FieldGroup::close();
    }
    Section::close();

    Section::open('groups', 'Groups');
    $rules = $s->get('group_rules', null);
    $rules = is_array($rules) ? $rules : Filters::LEGACY_GROUP_RULES;
    echo '<p class="asp-hint">With no rules checked, every group that is not archived comes over. Rules only narrow the list.</p>';
    ChoiceField::render(['name' => 'rule_enrollment_open', 'label' => 'Only groups open for sign-up', 'hint' => 'Planning Center enrollment status is open.', 'checked' => !empty($rules['enrollment_open'])]);
    ChoiceField::render(['name' => 'rule_visibility_public', 'label' => 'Only groups listed publicly', 'hint' => 'Planning Center visibility is public (shown in Church Center).', 'checked' => !empty($rules['visibility_public'])]);
    $types_pco = $this->p->tag_map->cached_group_types();
    $map = $this->p->tag_map->cached('groups');
    if ($types_pco === null || $map === null) {
      $this->note('info', 'Load your group types and tag groups from Planning Center (Filters screen, "Reload from Planning Center") to choose by group type or tag.');
    }
    if ($types_pco) {
      echo '<details class="asp-rule__edit"' . (!empty($rules['group_types_include']) ? ' open' : '') . '><summary>Only these group types</summary><div class="asp-rule__fields">';
      foreach ($types_pco as $id => $name) {
        ChoiceField::render(['name' => 'group_types_include[]', 'value' => (string) $id, 'label' => $name, 'checked' => in_array((string) $id, array_map('strval', (array) ($rules['group_types_include'] ?? [])), true)]);
      }
      echo '</div></details>';
    }
    if ($map && $map['tags']) {
      foreach (['tags_any' => 'Only groups with any of these tags', 'tags_none' => 'Leave out groups with any of these tags'] as $key => $label) {
        $chosen = array_map('strval', (array) ($rules[$key] ?? []));
        echo '<details class="asp-rule__edit"' . ($chosen ? ' open' : '') . '><summary>' . esc_html($label) . '</summary><div class="asp-rule__fields">';
        foreach ($map['groups'] as $gid => $gname) {
          echo '<div class="asp-field__label">' . esc_html($gname) . '</div>';
          foreach ($map['tags'] as $tid => $tag) {
            if ((string) $tag['tag_group_id'] === (string) $gid) {
              ChoiceField::render(['name' => $key . '[]', 'value' => (string) $tid, 'label' => $tag['name'], 'checked' => in_array((string) $tid, $chosen, true)]);
            }
          }
        }
        echo '</div></details>';
      }
    }
    Section::close();

    Section::open('events', 'Events');
    ChoiceField::render(['name' => 'import_events', 'label' => 'Import events from Planning Center Calendar', 'checked' => $s->import_events()]);
    $max = (int) apply_filters('pco_sync/event_window_months_max', 6);
    $months = [];
    for ($m = 3; $m <= max(3, $max); $m++) {
      $months[(string) $m] = $m . ' months ahead';
    }
    FieldGroup::open('', 'How far ahead', 'Each upcoming occurrence becomes its own post. Past occurrences are not imported.', 'pco-window');
    SelectField::render('pco-window', 'event_window_months', $months, (string) Filters::window_months($all['event_window_months'] ?? 6, $max));
    FieldGroup::close();
    ChoiceField::render(['name' => 'event_visible', 'label' => 'Only events shown in Church Center', 'checked' => !empty(($all['event_rules'] ?? [])['visible_in_church_center'] ?? true)]);
    Section::close();

    Section::open('advanced', 'Advanced', 0, false);
    FieldGroup::open('', 'Group field map', 'One per line: planning_center_attribute=meta_or_acf_field. Blank uses the preset default.', 'pco-field-map');
    TextField::render(['type' => 'textarea', 'id' => 'pco-field-map', 'name' => 'group_field_map', 'value' => (string) ($all['group_field_map'] ?? '')]);
    FieldGroup::close();
    if ($s->use_source_meta()) {
      foreach (['group_provenance_prefix' => 'Group provenance field prefix', 'event_provenance_prefix' => 'Event provenance field prefix'] as $key => $label) {
        FieldGroup::open('', $label, 'Only if the AK Provenance clone prefixes field names (for example ak_group_provenance_). Check one saved post first.', 'pco-' . $key);
        TextField::render(['id' => 'pco-' . $key, 'name' => $key, 'value' => (string) ($all[$key] ?? '')]);
        FieldGroup::close();
      }
    }
    Section::close();
    $this->form_close();
  }

  // ---------------- Filters ----------------

  private function screen_filters(): void {
    $s = $this->p->settings;
    echo '<div class="asp-toolbar"><div class="asp-meta">Tag groups and group types are read from Planning Center and kept for a day.</div>';
    $this->action_form('refresh_tags', 'Reload from Planning Center', ['back' => 'filters', 'variant' => 'quiet']);
    echo '</div>';

    $this->form_open('filters');
    $kinds = ['groups' => ['filters-groups', 'Group filters', 'groups', 'group_filters']];
    if ($s->import_events()) {
      $kinds['events'] = ['filters-events', 'Event filters', 'calendar', 'event_filters'];
    }
    foreach ($kinds as $kind => [$anchor, $title, $app, $key]) {
      Section::open($anchor, $title);
      $map = $this->p->tag_map->cached($app);
      $saved = $s->get($key, null);
      $auto = $kind === 'groups' && !is_array($saved) && !$s->use_source_meta();
      if ($kind === 'groups' && !$s->use_source_meta()) {
        ChoiceField::render(['type' => 'radio', 'name' => 'mode[groups]', 'value' => 'auto', 'label' => 'Automatic (1.x)', 'hint' => 'Every Planning Center tag group becomes a group_* filter with its Planning Center name.', 'checked' => $auto]);
        ChoiceField::render(['type' => 'radio', 'name' => 'mode[groups]', 'value' => 'choose', 'label' => 'Choose', 'hint' => 'Pick which tag groups become filters, and where.', 'checked' => !$auto]);
      } else {
        $this->hidden("mode[{$kind}]", 'choose');
      }
      if ($map === null) {
        echo '<div class="asp-empty">Tag groups have not been loaded yet. Use "Reload from Planning Center" above.</div>';
        Section::close();
        continue;
      }
      $by_source = [];
      foreach (is_array($saved) ? $saved : [] as $filter) {
        $by_source[(string) ($filter['source'] ?? '')] = $filter;
      }
      $taxonomies = $this->taxonomy_options($kind);
      foreach ($map['groups'] as $gid => $gname) {
        $tags = [];
        foreach ($map['tags'] as $tid => $tag) {
          if ((string) $tag['tag_group_id'] === (string) $gid) {
            $tags[(string) $tid] = $tag['name'];
          }
        }
        $this->filter_row($kind, 'tag_group:' . $gid, $gname, count($tags) . ' tags in Planning Center', $tags, $by_source, $taxonomies, $auto);
      }
      if ($kind === 'groups') {
        $types = $this->p->tag_map->cached_group_types() ?? [];
        $this->filter_row($kind, 'group_type', 'Group type', count($types) . ' group types in Planning Center', $types, $by_source, $taxonomies, $auto);
      }
      Section::close();
    }
    $this->form_close();
  }

  private function taxonomy_options(string $kind): array {
    $options = ['' => 'Not a site filter'];
    foreach (get_object_taxonomies($this->p->settings->post_type_for($kind), 'objects') as $tax) {
      if ($tax->public || $tax->show_ui) {
        $options[$tax->name] = $tax->label . ' (' . $tax->name . ')';
      }
    }
    $options['__new'] = 'New filter named after this tag group';
    return $options;
  }

  private function filter_row(string $kind, string $source, string $pco_name, string $desc, array $terms, array $by_source, array $taxonomies, bool $auto): void {
    $filter = $by_source[$source] ?? null;
    $taxonomy = $filter ? (string) $filter['taxonomy'] : '';
    if ($taxonomy !== '' && !isset($taxonomies[$taxonomy])) {
      $taxonomies[$taxonomy] = $taxonomy . ' (created by this plugin)';
    }
    $base = "filters[{$kind}][{$source}]";
    $id = 'pco-f-' . $kind . '-' . sanitize_html_class(str_replace(':', '-', $source));
    echo '<div class="asp-rule ' . ($taxonomy !== '' ? 'sev-info' : 'sev-warn') . '"><div class="asp-rule__bar"><div class="asp-rule__name">' . esc_html($pco_name) . '<span class="asp-rule__desc">' . esc_html($desc . ($auto ? ' · automatic: group_' . sanitize_title($pco_name) : '')) . '</span></div>';
    echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html(sprintf('Site filter for %s', $pco_name)) . '</label>';
    SelectField::render($id, $base . '[taxonomy]', $taxonomies, $taxonomy);
    echo '</div>';
    echo '<details class="asp-rule__edit"><summary>Labels on this site</summary><div class="asp-rule__fields">';
    FieldGroup::open('', 'Filter label', 'Blank keeps the Planning Center name.', $id . '-label');
    TextField::render(['id' => $id . '-label', 'name' => $base . '[label]', 'value' => (string) ($filter['label'] ?? ''), 'placeholder' => $pco_name]);
    FieldGroup::close();
    $labels = (array) ($filter['term_labels'] ?? []);
    foreach ($terms as $tid => $name) {
      FieldGroup::open('', $name, '', $id . '-t-' . sanitize_html_class((string) $tid));
      TextField::render(['id' => $id . '-t-' . sanitize_html_class((string) $tid), 'name' => $base . '[terms][' . $tid . ']', 'value' => (string) ($labels[$name] ?? ''), 'placeholder' => $name]);
      FieldGroup::close();
    }
    if (!$terms) {
      echo '<p class="asp-hint">No values in Planning Center yet.</p>';
    }
    echo '</div></details></div>';
  }

  // ---------------- Schedule & cleanup ----------------

  private function screen_schedule(): void {
    $s = $this->p->settings;
    $previewed = $this->previewed();
    $next = $this->p->schedule->next_runs();
    if (!$previewed) {
      $this->note('warn', 'The daily sync and cleanup unlock after you run Preview changes on the Overview screen.', 'Preview first');
    }
    if (!Schedule::available()) {
      $this->note('fix', 'Action Scheduler is not loaded, so nothing can be scheduled. It ships with this plugin in includes/action-scheduler.', 'Scheduler missing');
    }

    $this->form_open('schedule');
    Section::open('automatic', 'Automatic sync');
    ChoiceField::render(['name' => 'sync_enabled', 'label' => 'Sync automatically', 'hint' => 'Master switch for webhooks and the schedule. Sync now still works when this is off.', 'checked' => $s->sync_enabled()]);
    Section::close();

    Section::open('webhooks', 'Webhooks');
    $managed_count = count($this->p->webhooks->public_subscriptions());
    if ($this->p->schedule->webhooks_on()) {
      $last = $this->p->state->cursor('webhook_last');
      $via = $managed_count > 0 ? $managed_count . ' automatic subscription' . ($managed_count === 1 ? '' : 's') : 'manual secret';
      $desc = 'Groups: webhooks ON (' . $via . '). Each delivery queues one quick sync about a minute later.'
        . ($s->import_events() ? ' Events: hourly quick sync (Planning Center Calendar has no event webhooks).' : '')
        . ' ' . ($last ? 'Last delivery ' . $this->when($last) . '.' : 'No delivery received yet.');
      $this->row('Primary trigger', $desc, $this->pill('info', 'on'));
    } else {
      $this->row('Off', $s->engine() === 'v2' ? 'Enable automatic webhooks (or add a manual secret) on the Connection screen to make webhooks the primary trigger for Groups.' : 'The 1.x compatible engine imports each delivery directly.', $this->pill('warn', 'off'), 'warn');
    }
    echo '<p class="asp-hint"><a class="asp-link" href="' . esc_url(App::url('connection')) . '#webhook">Manage webhooks on Connection</a></p>';
    Section::close();

    Section::open('safety-net', 'Safety-net schedule');
    ChoiceField::render(['name' => 'schedule_enabled', 'label' => 'Daily full sync', 'hint' => 'Reads everything once a day and fixes anything a webhook missed.' . ($s->engine() === 'legacy' ? ' (1.x compatible engine: queues the 1.x import.)' : ''), 'checked' => $s->schedule_enabled(), 'disabled' => !$previewed]);
    $hours = [];
    for ($h = 0; $h < 24; $h++) {
      $hours[sprintf('%02d:00', $h)] = date('g:i a', mktime($h, 0, 0, 1, 1, 2026));
    }
    $time = (string) $s->get('reconcile_time', '03:00');
    if (!isset($hours[$time])) {
      $hours[$time] = $time;
    }
    FieldGroup::open('', 'Daily sync time', 'Site time zone: ' . wp_timezone_string() . '.', 'pco-time');
    SelectField::render('pco-time', 'reconcile_time', $hours, $time);
    FieldGroup::close();
    $hourly = (string) $s->get('hourly_delta', 'auto');
    echo '<div class="asp-field__label">Hourly quick sync (2.0 engine)</div>';
    ChoiceField::render(['type' => 'radio', 'name' => 'hourly_delta', 'value' => 'auto', 'label' => 'Automatic (recommended)', 'hint' => 'Runs hourly for Events when Events are enabled (Planning Center has no Calendar event webhooks), and for Groups when webhooks are off.', 'checked' => $hourly === 'auto']);
    ChoiceField::render(['type' => 'radio', 'name' => 'hourly_delta', 'value' => 'on', 'label' => 'Always', 'checked' => $hourly === 'on']);
    ChoiceField::render(['type' => 'radio', 'name' => 'hourly_delta', 'value' => 'off', 'label' => 'Never', 'checked' => $hourly === 'off']);
    $parts = [];
    if ($next['full']) {
      $parts[] = 'full sync ' . $this->when($next['full']);
    }
    if ($next['delta']) {
      $parts[] = 'quick sync ' . $this->when($next['delta']);
    }
    echo '<p class="asp-meta">' . esc_html($parts ? 'Next: ' . implode('; ', $parts) : 'Nothing scheduled.') . '</p>';
    Section::close();

    Section::open('cleanup', 'Cleanup');
    $cleanup = $s->get('cleanup', 'trash');
    ChoiceField::render(['type' => 'radio', 'name' => 'cleanup', 'value' => 'trash', 'label' => 'Move posts that left Planning Center to the trash', 'hint' => 'Full syncs only. Stops if more than half the imported posts would go. Hand-made posts are never touched.', 'checked' => $cleanup === 'trash', 'disabled' => !$previewed]);
    ChoiceField::render(['type' => 'radio', 'name' => 'cleanup', 'value' => 'off', 'label' => 'Off', 'checked' => $cleanup !== 'trash']);
    Section::close();
    $this->form_close();

    $held = (int) get_option(State::LOCK, 0);
    if ($held) {
      Section::open('lock', 'Sync lock');
      $this->row('A sync is running or stopped without finishing', 'Locked since ' . $this->when($held) . '. Locks expire on their own after 15 minutes.', $this->pill('warn', 'locked'), 'warn');
      $this->confirm_action('clear_lock', 'Clear the lock', 'Clear the sync lock?', 'Only do this if no sync is running. Two syncs at once can create duplicate posts.', ['back' => 'schedule', 'danger' => true]);
      Section::close();
    }
  }

  // ---------------- Activity ----------------

  private function screen_activity(): void {
    Section::open('runs', 'Runs');
    $rows = [];
    foreach ($this->p->state->runs() as $run) {
      $c = (array) ($run['counts'] ?? []);
      $errors = (array) ($run['errors'] ?? []);
      $rows[] = [
        'started' => $this->when($run['started'] ?? ''),
        'trigger' => (string) ($run['trigger'] ?? ''),
        'what' => trim(($run['kind'] ?? '') . ' · ' . ($run['mode'] ?? ''), ' ·'),
        'status' => ['html' => $this->status_pill((string) ($run['status'] ?? '')) . ($errors ? ' <span class="asp-table__mono">' . esc_html(implode(' ', $errors)) . '</span>' : '')],
        'created' => (int) ($c['created'] ?? 0),
        'updated' => (int) ($c['updated'] ?? 0),
        'unchanged' => (int) ($c['unchanged'] ?? 0),
        'trashed' => (int) ($c['trashed'] ?? 0),
        'failed' => (int) ($c['failed'] ?? 0),
        'calls' => (int) ($run['api_calls'] ?? 0),
      ];
    }
    Table::render([
      'started' => 'Started', 'trigger' => 'Trigger', 'what' => 'What', 'status' => 'Status',
      'created' => ['label' => 'New', 'num' => true], 'updated' => ['label' => 'Changed', 'num' => true], 'unchanged' => ['label' => 'Same', 'num' => true],
      'trashed' => ['label' => 'Trashed', 'num' => true], 'failed' => ['label' => 'Failed', 'num' => true], 'calls' => ['label' => 'API calls', 'num' => true],
    ], $rows, 'No sync has run yet.', 'Last ' . State::KEEP_RUNS . ' runs');
    Section::close();

    $record = $this->p->migration->record();
    Section::open('upgrade', 'Upgrade', 0, (bool) $record);
    if (!$record) {
      echo '<div class="asp-empty">No upgrade recorded.</div>';
    } else {
      $this->row('From ' . ($record['from'] ?? '') . ' to ' . ($record['to'] ?? ''), $this->when($record['at'] ?? ''), $this->pill('info', 'done'));
      foreach ((array) ($record['changes'] ?? []) as $change) {
        $this->note('info', (string) $change);
      }
    }
    Section::close();
  }
}
