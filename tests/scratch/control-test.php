<?php
// Negative control: run against the v1.0 (main) plugin file to show the tests would catch the old bugs.
require __DIR__ . '/lib.php';
$SECRET_HOOK = 'HOOK-SECRET-k55';
t_reset(); t_settings(['app_id'=>'id','app_secret'=>'s','sync_enabled'=>'1','webhook_secret'=>$SECRET_HOOK]);
$p2 = wp_insert_post(['post_type'=>'groups','post_title'=>'B','post_status'=>'publish']); update_post_meta($p2,'group-id','202');
$del = t_delivery('groups.v2.events.group.destroyed', ['type'=>'Group','id'=>'202']);
$r = t_webhook($del, null);
echo "OLD unsigned destroyed: HTTP ", $r->get_status(), "; post still exists: ", get_post($p2) ? 'yes' : 'NO (deleted)', "\n";
$gs = []; foreach ([1,2,3] as $i) { $p = wp_insert_post(['post_type'=>'groups','post_title'=>"G$i",'post_status'=>'publish']); update_post_meta($p,'groups-id',(string)$i); $gs[]=$p; }
t_routes(['~groups/v2/groups~' => ['body'=>['data'=>[], 'links'=>[]]]]);
(new PlanningCenterImporter())->cleanup_missing_posts([]);
echo "OLD cleanup with empty PCO list: groups left = ", count(array_filter($gs, fn($p)=>get_post($p))), " of 3\n";
