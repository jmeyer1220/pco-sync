# pco-sync: NOTES

Plugin name in header: **Planning Center Importer**, Version 1.0, Author "Your Name" (header never bumped). Main file `pco-sync.php`, one class `PlanningCenterImporter` plus loose functions.
Written 2026-12-15 by a static read of the **harvest.church live version** (988 lines, committed as 1ddf095). Nothing was run against Planning Center or WordPress except one read-only SQL-generation check (see Bug 2).

## Provenance
- `80de777` "as found": rebuilt from pco-sync-src.zip (local repo 9744f29). 294 lines, an early draft (no import_groups/import_events methods).
- `1ddf095` main: `pco-sync.php` replaced by the harvest.church live file (CRLF kept, same as repo). **Newer than the repo and the source of truth.** Same "Version: 1.0" header, so the version string cannot tell them apart.
- **Not retrieved:** the live `includes/` folder. The main file requires `includes/action-scheduler/action-scheduler.php`; the zip copy has Action Scheduler at `includes/action-scheduler/action-scheduler-3.8.2/action-scheduler.php` (path mismatch; live layout unknown). `product.yaml` in the folder is untracked on purpose.
- Not pushed to GitHub.

## harvest.church live state (reported by Jonathan, not verified by me)
API credentials filled in. Import Frequency = Hourly. **Enable Sync = off.** Note the frequency setting does nothing in this code (cron scheduling is commented out, see below), so imports only run from the admin buttons or a webhook.

## Settings (option `planning_center_settings`, one array, Settings > Planning Center Importer)
app_id, app_secret (PCO Personal Access Token: Basic auth, app id as user, secret as password), frequency (hourly/twicedaily/daily, unused), webhook_secret, sync_enabled. Secrets are stored in plain text in wp_options and shown in password inputs with the value filled in the HTML.

## Admin buttons (POST forms on the settings page, handled in `manual_import()` on every `admin_init`)
Create Taxonomies (pull_group_tags + pull_event_tags), Run Manual Import (import_data), Manual Tag Assignment, Manual Tag Import (logs only, does nothing), Manual Event Import (import_events). **No nonce and no capability check** on any of them.

## Flow
- `import_data()` (needs creds and sync_enabled): enqueues Action Scheduler actions `planning_center_import_groups` and `planning_center_cleanup_missing_posts`, each with the whole options array (including app_secret) as the action argument. The events enqueue is commented out.
- `import_groups`: GET /groups/v2/groups?include=tags,enrollment&where[archive_status]=not_archived, paged with offset+per_page (works: WP turns GET body into a query string). Enqueues `planning_center_import_single_group` only when enrollment status is "open".
- `process_group`: upserts a `groups` post by meta `groups-id`, then sets meta _description, group-id, contact-email, schedule, membership-count, header-image, sign-up-form--link, and replaces tags.
- `import_events`: GET /calendar/v2/events?include=tags&filter=future&where[visible_in_church_center]=true, but the per-event enqueue is commented out, so **no events are imported by the scheduler or the Manual Event Import button**. `process_event` / `fetch_event_instances` (first 8 future instances) / `create_new_event_instance` creates one `events` post per instance (meta instance-id, event-id, start-time, end-time, approval-status, sign-up-form--link, image_url) and still runs from the webhook.
- `cleanup_missing_posts`: meant to delete groups posts no longer in PCO. Broken, see Bug 2.
- Tags: PCO tag groups become taxonomies `group_<slug>` / `event_<slug>`, terms carry term meta `pco_id`; an `init` hook re-registers any such taxonomy found in the DB.
- Cron: the file **clears** the old `planning_center_import_event_groups` hook on every load and the re-schedule block is commented out. The class still registers a callback for that hook, so nothing triggers it.
- Registers CPTs `events` and `groups` (public, archive, slugs events/groups) only if they do not exist.

## REST webhook: POST /wp-json/planning-center/v1/webhook
permission_callback is `__return_true`. Handler returns early (200 "Sync disabled") when sync_enabled is off. Otherwise it reads `data[0].attributes.payload` (a JSON string) and the event name (`data[0].attributes.name`, e.g. groups.v2.events.group.updated). *.created/.updated run import_single_group or import_single_event; *.destroyed force-deletes matching posts (meta group-id / event-id).

## Known bugs (ordered by risk)
1. **SECURITY: webhook is unauthenticated.** `verify_signature()` (line ~977) has the secret check commented out and `return true`, **and the handler never calls it** (grep: one definition, zero calls). The REST route has no permission check. While Enable Sync is on, anyone on the internet can POST to /wp-json/planning-center/v1/webhook and create, update, or permanently delete Events and Groups posts. harvest.church is protected today only because Enable Sync is off. The commented code is also wrong: it hashes `json_encode($body)` (re-encoded) instead of the raw request body.
2. **DESTRUCTIVE: cleanup deletes every group.** `fetch_ids_from_api()` never decodes the response (`$data` is never set), so the ID list is always empty. `delete_missing_posts()` builds `meta_query` without the outer array wrapper, and WordPress ignores it. Verified read-only on a scratch WordPress 7.1.5: the generated SQL has no meta clause, so the query returns **all** published `groups` posts and `wp_delete_post(..., true)` removes them permanently. Fires on every Run Manual Import while Sync is on. Import is queued in parallel, so groups are recreated only if they are "open".
3. **Secrets in logs and DB.** `error_log(print_r($options, true))` in import_data, import_groups and import_events writes app_secret and webhook_secret to debug.log. Options (with secret) are also stored as Action Scheduler args in the DB. The webhook handler logs the whole request body.
4. Group enrollment check reads `included[$index]`, assuming `included` lines up with `data`. It does not (included mixes tags and enrollment objects), so which groups import is unreliable. Use the group's relationships.enrollment id.
5. `fetch_event_tags()` uses undefined `$post_id`, logs the entire HTTP response, and returns null when there are no tags (the caller then iterates null). `assign_tags_to_events()` calls `fetch_event_instances()` with 2 args; it needs 4 (fatal ArgumentCountError).
6. `get_taxonomy_for_tag_group()` fatals when a tag has no matching pco_id term (null ->taxonomy). `fetch_and_import_tags()` passes the wp_insert_term array to update_term_meta (needs term_id).
7. Admin POST handlers on admin_init: no nonce, no capability check. Any logged-in user hitting admin-ajax.php or admin-post.php with the POST field could trigger an import.
8. Event instances are matched only against `post_status = publish` (a trashed/drafted instance is duplicated), no update of title/content for existing instances, max 8 instances, no deletion of past or removed instances.
9. Hard-coded generic meta names and CPT slugs (events, groups); header author "Your Name"; version never bumped; no uninstall; Action Scheduler path mismatch above.

## Living Springs (lifeatlsc.com) fit
Site model (from recon 2026-12-15, public REST): CPTs `ak_event` and `ak_group` already exist, **not** `events` / `groups`. If this plugin is activated as is, it would register a second pair of CPTs (events, groups) with public archives at /events and /groups and the Bricks templates (queries on post type ak_event, meta ak_event_start / ak_event_end) would not see any imported data.
ak_event ACF fields in use (from the Bricks single template export): ak_event_start, ak_event_end (Y-m-d H:i:s), ak_event_all_day, ak_event_location, ak_event_registration_url, plus sync-contract fields ak_source_system, ak_source_id, ak_source_url, ak_sync_status, ak_sync_lock, ak_synced_at, and taxonomies/fields ak_campus, ak_audience. **ak_group's fields are UNVERIFIED** (need wp-admin or an ACF export).

| PCO source | Plugin writes today | Living Springs target |
|---|---|---|
| group id | meta `group-id`, `groups-id` | ak_source_system="planning_center", ak_source_id (idempotency key) |
| group name / description | post title / content | same, post type ak_group |
| contact_email, schedule, memberships_count | contact-email, schedule, membership-count | ak_group fields TBD (verify) |
| public_church_center_web_url | sign-up-form--link | ak_source_url + group link field TBD |
| header_image | header-image (URL only) | sideload to featured image (TBD) |
| event instance starts_at / ends_at | start-time, end-time (UTC ISO strings) | ak_event_start / ak_event_end converted to site timezone, Y-m-d H:i:s (the Bricks queries compare against current_wp_date) |
| event registration_url | sign-up-form--link | ak_event_registration_url |
| event_instance id | instance-id | ak_source_id (one ak_event per instance) |
| tags | taxonomies group_* / event_* | map to ak_campus / ak_audience or skip (decision for Jonathan) |
| (none) | none | ak_event_location (PCO event_instance location, needs include), ak_event_all_day (attribute all_day_event) |

## Change plan (nothing below is done; do not deploy before Jonathan says go)
**Phase 0, before Enable Sync is turned on anywhere (security and data loss), version 1.0.1:**
1. Webhook auth: in the REST callback, read the **raw** body (`$request->get_body()`) and the header `X-PCO-Webhooks-Authenticity`; compute `hash_hmac('sha256', $raw, $webhook_secret)`; compare with `hash_equals()`. If webhook_secret is empty, the header is missing, or the compare fails: return 401/403 and do nothing (no processing, no deletion). PCO docs: the digest is HMAC-SHA256 with the subscription's authenticity_secret as key and the body as message (https://api.planningcenteronline.com/docs/overview/webhooks). So the plugin's "Webhook Secret" must be the authenticity secret shown for the webhook subscription at api.planningcenteronline.com/webhooks. Rewrite verify_signature() accordingly and call it first. Log rejections without the body.
2. Remove the print_r($options) logging and the full-body/full-response logs; stop passing options to Action Scheduler (read the option inside the callback).
3. Cleanup: either disable cleanup_missing_posts or fix it: decode the response, follow links.next, build the ID set, and trash (not force-delete) only posts that have the PCO source id and are absent from the full set; abort if the fetch failed or returned 0 items.
4. Add nonce + manage_options checks to every admin POST handler.
**Phase 1, Living Springs target (version 1.1.0):**
5. Post types and field names configurable per site (settings: event CPT, group CPT, meta/ACF map); do not register events/groups when the configured CPTs exist; register nothing by default on Living Springs. Write ak_event_* / ak_group fields via update_field (field keys from an ACF export) plus the ak_source_* / ak_sync_* contract; idempotent on (ak_source_system, ak_source_id); respect ak_sync_lock.
6. Fix group enrollment filtering, event tag fetch, assign_tags_to_events, get_taxonomy_for_tag_group; convert times to the site timezone.
7. Turn events import back on (calendar/v2/event_instances, filter=future, with location), page via links.next, throttle for PCO's 100 requests / 20 s limit.
8. Restore scheduling off the Frequency setting (Action Scheduler recurring action), only when sync is enabled.
9. Fix the Action Scheduler path (confirm what the live folder has), bump the header version and author.
**Test plan:** CLI tests with stubbed WP for the HMAC check (valid, bad, missing secret, missing header, altered body) and the cleanup query; then a scratch WordPress with ak_event/ak_group stubs and recorded PCO JSON. No live PCO calls with real credentials until Jonathan provides a staging site. Living Springs has **no staging** (lifeatlsc.wpenginepowered.com is the same install).
