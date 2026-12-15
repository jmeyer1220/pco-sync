<?php
use ArtSpeak\PcoSync\Api\Client;
use ArtSpeak\PcoSync\Settings;

update_option(Settings::OPTION, ['app_id' => 'appid', 'app_secret' => 'sekret']);
$s = new Settings();

// Auth header and no version pin by default
$log = []; $slept = [];
$c = new Client($s, fake_transport([['#/groups/v2/groups#', ['body' => ['data' => []]]]], $log), function ($n) use (&$slept) { $slept[] = $n; });
$r = $c->get(Client::BASE . '/groups/v2/groups');
ok('client: Basic auth from settings', ($log[0]['headers']['Authorization'] ?? '') === 'Basic ' . base64_encode('appid:sekret'));
ok('client: no X-PCO-API-Version unless pinned', !isset($log[0]['headers']['X-PCO-API-Version']));
ok('client: ok() on 200', $r->ok() && $r->items() === []);

// Version pin per app
update_option(Settings::OPTION, ['app_id' => 'appid', 'app_secret' => 'sekret', 'api_versions' => ['groups' => '2026-11-10']]);
$log = [];
$c = new Client($s, fake_transport([['#.#', ['body' => ['data' => []]]]], $log), function () {});
$c->get(Client::BASE . '/groups/v2/groups'); $c->get(Client::BASE . '/calendar/v2/events');
ok('client: groups pinned', ($log[0]['headers']['X-PCO-API-Version'] ?? '') === '2026-11-10');
ok('client: calendar not pinned', !isset($log[1]['headers']['X-PCO-API-Version']));
update_option(Settings::OPTION, ['app_id' => 'appid', 'app_secret' => 'sekret']);

// 429 then 200: waits Retry-After and retries
$log = []; $slept = [];
$c = new Client($s, fake_transport([['#.#', function ($url, $n) {
  return $n === 1 ? ['code' => 429, 'headers' => ['Retry-After' => '7'], 'body' => ['errors' => []]] : ['body' => ['data' => [['id' => '1']]]];
}]], $log), function ($n) use (&$slept) { $slept[] = $n; });
$r = $c->get(Client::BASE . '/groups/v2/groups');
ok('client: retried after 429', $r->ok() && count($log) === 2 && $c->calls() === 2);
ok('client: waited Retry-After seconds', $slept === [7]);

// 429 forever: gives up after MAX_RETRIES and returns the 429
$log = []; $slept = [];
$c = new Client($s, fake_transport([['#.#', ['code' => 429, 'headers' => ['retry-after' => '999'], 'body' => []]]], $log), function ($n) use (&$slept) { $slept[] = $n; });
$r = $c->get(Client::BASE . '/groups/v2/groups');
ok('client: stops after max retries', $r->code === 429 && count($log) === Client::MAX_RETRIES + 1);
ok('client: wait capped', max($slept) === Client::MAX_WAIT);

// Near the limit: slows down 1 s, from headers not hard-coded numbers
$log = []; $slept = [];
$c = new Client($s, fake_transport([['#.#', ['headers' => ['X-PCO-API-Request-Rate-Limit' => '100', 'X-PCO-API-Request-Rate-Count' => '85'], 'body' => ['data' => []]]]], $log), function ($n) use (&$slept) { $slept[] = $n; });
$c->get(Client::BASE . '/groups/v2/groups');
ok('client: slows near the rate limit', $slept === [1]);
$log = []; $slept = [];
$c = new Client($s, fake_transport([['#.#', ['headers' => ['X-PCO-API-Request-Rate-Limit' => '1000', 'X-PCO-API-Request-Rate-Count' => '85'], 'body' => ['data' => []]]]], $log), function ($n) use (&$slept) { $slept[] = $n; });
$c->get(Client::BASE . '/groups/v2/groups');
ok('client: no slowdown when headroom (limit read from header)', $slept === []);

// Transport error
$log = [];
$c = new Client($s, fake_transport([], $log), function () {});
$r = $c->get(Client::BASE . '/x/v2/y');
ok('client: transport error surfaced', $r->is_transport_error() && !$r->ok());

// all_by_links follows next, null on a failed page
$log = [];
$pages = function ($url) {
  if (strpos($url, 'offset=100') !== false) return ['body' => ['data' => [['id' => '3']], 'links' => []]];
  return ['body' => ['data' => [['id' => '1'], ['id' => '2']], 'links' => ['next' => Client::BASE . '/groups/v2/groups?offset=100&per_page=100']]];
};
$c = new Client($s, fake_transport([['#.#', $pages]], $log), function () {});
$items = $c->all_by_links(Client::BASE . '/groups/v2/groups');
ok('client: all_by_links collects every page', is_array($items) && array_column($items, 'id') === ['1', '2', '3']);
ok('client: all_by_links adds per_page=100', strpos($log[0]['url'], 'per_page=100') !== false);
$log = [];
$c = new Client($s, fake_transport([['#offset=100#', ['code' => 500, 'body' => []]], ['#.#', $pages]], $log), function () {});
ok('client: all_by_links null when a later page fails', $c->all_by_links(Client::BASE . '/groups/v2/groups') === null);
$log = [];
$c = new Client($s, fake_transport([['#.#', ['body' => ['data' => [['id' => 'x']], 'links' => ['next' => Client::BASE . '/groups/v2/groups?offset=1']]]]], $log), function () {});
ok('client: all_by_links null when the page cap is hit', $c->all_by_links(Client::BASE . '/groups/v2/groups', 100, 3) === null && count($log) === 3);

// each_page_by_offset: stops on a short page; false on error
$log = []; $seen = 0;
$c = new Client($s, fake_transport([['#offset=0&#', ['body' => ['data' => array_fill(0, 2, ['id' => 'a'])]]], ['#offset=2&#', ['body' => ['data' => [['id' => 'b']]]]]], $log), function () {});
$res = $c->each_page_by_offset(Client::BASE . '/groups/v2/groups?x=1', function ($page) use (&$seen) { $seen += count($page['data']); }, 2);
ok('client: offset paging until a short page', $res === true && $seen === 3 && count($log) === 2);
$log = [];
$c = new Client($s, fake_transport([['#.#', ['code' => 401, 'body' => []]]], $log), function () {});
ok('client: offset paging false on non-200', $c->each_page_by_offset(Client::BASE . '/groups/v2/groups', function () {}) === false);
ok('client: app_of', Client::app_of(Client::BASE . '/calendar/v2/event_instances?x=1') === 'calendar');
