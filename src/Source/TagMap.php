<?php
namespace ArtSpeak\PcoSync\Source;

use ArtSpeak\PcoSync\Api\Client;

if (!defined('ABSPATH')) exit;

// The church's own tag vocabulary for one app ('groups' or 'calendar'): tag groups and their tags, keyed by
// app so group and event tag ids never collide. Cached for a day: one small fetch instead of one call per item.
final class TagMap {
  const TTL = DAY_IN_SECONDS;

  private $client;
  private $memo = [];

  public function __construct(Client $client) {
    $this->client = $client;
  }

  public static function cache_key(string $app): string {
    return 'pco_sync_tagmap_' . $app;
  }

  // ['groups' => [tag_group_id => name], 'tags' => [tag_id => ['name' => , 'tag_group_id' => , 'tag_group' => ]]],
  // or null when Planning Center could not be read (callers then keep existing terms).
  public function get(string $app, bool $refresh = false): ?array {
    if (!$refresh && isset($this->memo[$app])) {
      return $this->memo[$app];
    }
    if (!$refresh) {
      $cached = get_transient(self::cache_key($app));
      if (is_array($cached)) {
        return $this->memo[$app] = $cached;
      }
    }
    $groups = $this->client->all_by_links(Client::BASE . "/{$app}/v2/tag_groups");
    if ($groups === null) {
      return null;
    }
    $map = ['groups' => [], 'tags' => []];
    foreach ($groups as $group) {
      $gid = (string) ($group['id'] ?? '');
      if ($gid === '') {
        continue;
      }
      $gname = (string) ($group['attributes']['name'] ?? '');
      $map['groups'][$gid] = $gname;
      $tags = $this->client->all_by_links(Client::BASE . "/{$app}/v2/tag_groups/{$gid}/tags");
      if ($tags === null) {
        return null;
      }
      foreach ($tags as $tag) {
        $tid = (string) ($tag['id'] ?? '');
        if ($tid !== '') {
          $map['tags'][$tid] = ['name' => (string) ($tag['attributes']['name'] ?? ''), 'tag_group_id' => $gid, 'tag_group' => $gname];
        }
      }
    }
    set_transient(self::cache_key($app), $map, self::TTL);
    return $this->memo[$app] = $map;
  }

  public function forget(string $app): void {
    unset($this->memo[$app]);
    delete_transient(self::cache_key($app));
  }
}
