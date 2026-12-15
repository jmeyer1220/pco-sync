<?php
// Tiny assert helpers for the scratch tests (run through wp eval-file).
$GLOBALS['t_fail'] = 0; $GLOBALS['t_pass'] = 0;
function ok(string $name, $cond, $detail = ''): void {
  if ($cond) { $GLOBALS['t_pass']++; echo "PASS $name\n"; }
  else { $GLOBALS['t_fail']++; echo "FAIL $name" . ($detail !== '' ? "  [$detail]" : '') . "\n"; }
}
function t_done(): void {
  echo "\n" . $GLOBALS['t_pass'] . " passed, " . $GLOBALS['t_fail'] . " failed\n";
  exit($GLOBALS['t_fail'] ? 1 : 0);
}
function t_reset(): void {
  foreach (get_posts(['post_type' => 'any', 'post_status' => ['publish','draft','pending','private','future','trash'], 'posts_per_page' => -1, 'fields' => 'ids']) as $id) wp_delete_post($id, true);
  foreach (get_posts(['post_type' => ['groups', 'events', 'ak_group', 'ak_event'], 'post_status' => ['publish','draft','pending','private','future','trash'], 'posts_per_page' => -1, 'fields' => 'ids']) as $id) wp_delete_post($id, true);
  $GLOBALS['as_calls'] = []; $GLOBALS['http_log'] = []; $GLOBALS['pco_mock'] = null;
}
// Term id for a name, creating it when missing (the scratch DB persists between runs).
function t_term(string $name, string $tax): int {
  $e = term_exists($name, $tax);
  if ($e) return (int) (is_array($e) ? $e['term_id'] : $e);
  $n = wp_insert_term($name, $tax);
  return (int) $n['term_id'];
}
function t_routes(array $routes): void {
  $GLOBALS['pco_mock'] = function($url) use ($routes) {
    foreach ($routes as $pattern => $res) if (preg_match($pattern, $url)) return is_callable($res) ? $res($url) : $res;
    return null;
  };
}
function t_posts(string $type): array {
  return get_posts(['post_type' => $type, 'post_status' => ['publish','draft','pending','private','future','trash'], 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC']);
}
function t_group_item(string $id, string $name = 'Group'): array {
  return ['type' => 'Group', 'id' => $id, 'attributes' => ['name' => $name, 'description' => "About $name", 'contact_email' => 'g@example.org', 'schedule' => 'Weekly', 'memberships_count' => 4, 'header_image' => ['medium' => "https://img.example/$id.jpg"], 'public_church_center_web_url' => "https://church.example/groups/$id"], 'relationships' => ['enrollment' => ['data' => ['type' => 'Enrollment', 'id' => "e$id"]]]];
}
function t_delivery(string $name, array $item): string {
  return json_encode(['data' => [['id' => 'd1', 'type' => 'EventDelivery', 'attributes' => ['name' => $name, 'attempt' => 1, 'payload' => json_encode(['data' => $item])]]]]);
}
function t_webhook(string $raw, ?string $sig) {
  $req = new WP_REST_Request('POST', '/planning-center/v1/webhook');
  $req->set_header('content-type', 'application/json');
  if ($sig !== null) $req->set_header('X-PCO-Webhooks-Authenticity', $sig);
  $req->set_body($raw);
  return rest_do_request($req);
}
function t_settings(array $o): void { update_option('planning_center_settings', $o); }
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
