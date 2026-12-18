<?php
namespace ArtSpeak\PcoSync\Cli;

use ArtSpeak\PcoSync\Plugin;

if (!defined('ABSPATH')) exit;

/**
 * Planning Center sync from the command line (server cron can call this instead of WP-Cron).
 */
final class Command {
  private $plugin;

  public function __construct(Plugin $plugin) {
    $this->plugin = $plugin;
  }

  /**
   * Run a sync with the 2.0 engine.
   *
   * ## OPTIONS
   * [--kind=<kind>]
   * : all, groups or events. Default all.
   * [--mode=<mode>]
   * : full or delta. Default full.
   * [--dry-run]
   * : Show what would change; write nothing.
   *
   * ## EXAMPLES
   *     wp pco sync --dry-run
   *     wp pco sync --kind=events --mode=delta
   */
  public function sync($args, $assoc) {
    $kind = in_array($assoc['kind'] ?? 'all', ['all', 'groups', 'events'], true) ? ($assoc['kind'] ?? 'all') : 'all';
    $mode = ($assoc['mode'] ?? 'full') === 'delta' ? 'delta' : 'full';
    $report = $this->plugin->runner->run($kind, $mode, !empty($assoc['dry-run']), 'cli');
    foreach ($report['changes'] as $c) {
      \WP_CLI::log(sprintf('%-7s %-6s %s %s', $c['action'], $c['kind'], $c['source_id'] ?? ('post ' . $c['post_id']), $c['title']));
      foreach ($c['diff'] as $field => $pair) {
        \WP_CLI::log(sprintf('          %s: "%s" -> "%s"', $field, $pair[0], $pair[1]));
      }
    }
    $counts = [];
    foreach ($report['counts'] as $k => $v) {
      $counts[] = "{$k} {$v}";
    }
    \WP_CLI::log(implode(', ', $counts) . "; API calls {$report['api_calls']}" . ($report['dry_run'] ? ' (dry run)' : ''));
    foreach ($report['errors'] as $e) {
      \WP_CLI::warning($e);
    }
    $report['status'] === 'ok' ? \WP_CLI::success('Done.') : \WP_CLI::error('Finished with status ' . $report['status'] . '.', false);
  }

  /**
   * Show Planning Center connection status (no secrets or tokens).
   */
  public function connection($args, $assoc) {
    $st = $this->plugin->provider()->status();
    $rows = [
      ['field' => 'auth_mode', 'value' => (string) ($st['mode'] ?? 'pat')],
      ['field' => 'connected', 'value' => !empty($st['connected']) ? 'yes' : 'no'],
      ['field' => 'status', 'value' => (string) ($st['status'] ?? 'unknown')],
    ];
    if (($st['mode'] ?? '') === 'oauth') {
      foreach (['org_name', 'org_subdomain', 'connected_by', 'connected_at', 'refreshed_at', 'scope', 'bound_home'] as $k) {
        if (($st[$k] ?? '') !== '') {
          $rows[] = ['field' => $k, 'value' => (string) $st[$k]];
        }
      }
      if (!empty($st['error_message'])) {
        $rows[] = ['field' => 'note', 'value' => (string) $st['error_message']];
      }
    }
    \WP_CLI\Utils\format_items('table', $rows, ['field', 'value']);
  }

  /**
   * Show the connection summary and most recent sync runs.
   */
  public function status($args, $assoc) {
    $st = $this->plugin->provider()->status();
    $summary = sprintf('Connection: %s (%s)', (string) ($st['mode'] ?? 'pat'), (string) ($st['status'] ?? 'unknown'));
    if (($st['mode'] ?? '') === 'oauth' && ($st['org_name'] ?? '') !== '') {
      $summary .= ' · ' . (string) $st['org_name'];
    }
    \WP_CLI::log($summary);
    $rows = [];
    foreach (array_slice($this->plugin->state->runs(), 0, 10) as $r) {
      $c = (array) ($r['counts'] ?? []);
      $rows[] = ['started' => $r['started'] ?? '', 'trigger' => $r['trigger'] ?? '', 'kind' => $r['kind'] ?? '', 'mode' => $r['mode'] ?? '', 'status' => $r['status'] ?? '', 'created' => $c['created'] ?? 0, 'updated' => $c['updated'] ?? 0, 'unchanged' => $c['unchanged'] ?? 0, 'trashed' => $c['trashed'] ?? 0, 'api_calls' => $r['api_calls'] ?? 0];
    }
    if (!$rows) {
      \WP_CLI::log('No runs yet.');
      return;
    }
    \WP_CLI\Utils\format_items('table', $rows, array_keys($rows[0]));
  }
}
