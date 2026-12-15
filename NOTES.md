# pco-sync: NOTES

Plugin name in header: **Planning Center Importer**, **Version 1.1.0** (branch `fix/security-and-targets`, local only, not merged, not pushed, not deployed). Author header is still the placeholder "Your Name". Main file `pco-sync.php`, one class `PlanningCenterImporter` plus loose functions.
Static read of the harvest.church live file on 2026-12-15, then fixes and tests the same day.

## Commits
| Commit | Branch | What |
|---|---|---|
| `80de777` | main | As found: rebuilt from pco-sync-src.zip (local repo 9744f29), 294-line early draft |
| `1ddf095` | main | harvest.church live `pco-sync.php` (988 lines, "Version: 1.0"), CRLF kept |
| `71e40a8` | main | First NOTES.md (bug list and plan) |
| `b6e4657` | fix/security-and-targets | **1.0.1** Phase 0: security and data-loss fixes, scratch tests |
| (tip of branch) | fix/security-and-targets | **1.1.0** Phase 1: configurable targets, source-id idempotency, Living Springs fields; NOTES + INVENTORY |

The live `includes/` folder was never retrieved. The plugin now loads Action Scheduler from `includes/action-scheduler/action-scheduler.php` or `includes/action-scheduler/action-scheduler-3.8.2/action-scheduler.php` (the zip layout), whichever exists. `product.yaml` in the folder is untracked on purpose.

## harvest.church live state (reported by Jonathan, not verified by me)
Credentials filled in, Import Frequency Hourly, **Enable Sync off**. Frequency is unused (cron scheduling is commented out and the file clears the old hook on load), so imports run only from the admin buttons or a webhook. With the v1.0 file, the unauthenticated webhook and the cleanup bug (below) were only harmless because Sync is off.

## Settings (option `planning_center_settings`; Settings > Planning Center Importer)
| Key | Meaning | Default |
|---|---|---|
| app_id, app_secret | PCO Personal Access Token (Basic auth: app id as user, secret as password). Stored in plain text in wp_options. | |
| frequency | hourly/twicedaily/daily. **Unused.** | |
| webhook_secret | Must be the **authenticity secret of the PCO webhook subscription** (api.planningcenteronline.com/webhooks). | empty = every webhook rejected |
| sync_enabled | Master switch for imports and webhooks | off |
| group_post_type / event_post_type | Where imports write (new in 1.1.0) | groups / events |
| use_source_meta | "Living Springs Fields" (new): match on ak_source_system + ak_source_id and write ak_* fields | off |
| import_events | Queue event imports (new). The events import was switched off in the live file. | off |
| group_field_map | **UNVERIFIED stub.** `pco_attribute=field_name` per line, dots for nested values (header_image.medium). Used only with use_source_meta. Nothing is mapped until it is filled in. | empty |

Saving the form goes through `sanitize_settings()` (keeps secrets and unknown keys, trims ids, restricts frequency, `sanitize_key` on post types, 0/1 on checkboxes). A v1.0-shaped form post keeps groups/events.

## Flow (v1.1.0)
- `import_data()` (needs creds + sync_enabled): enqueues `planning_center_import_groups`, `planning_center_import_events` (only if import_events) and `planning_center_cleanup_missing_posts`, **with no arguments**. Callbacks read the saved settings themselves and ignore any legacy argument.
- `import_groups`: GET /groups/v2/groups?include=tags,enrollment&where[archive_status]=not_archived, offset + per_page 100. A group is queued only when its enrollment is open. The enrollment is found through `relationships.enrollment.data.id` matched to the included object of type Enrollment (the old code matched on array index, which is wrong).
- `process_group` / `process_event`: upsert through `upsert_post()` keyed on the PCO id (below), then meta, then tags.
- Events: `import_events` -> single events -> up to 8 future instances (/calendar/v2/events/{id}/event_instances), one post per instance id.
- Tags: PCO tag groups become taxonomies `group_<slug>` / `event_<slug>` (attached to the configured post types), terms carry term meta `pco_id`. Re-tagging a group clears the plugin's taxonomies and re-adds PCO's tags; if the tags call fails, existing tags are kept.
- Cleanup (groups only): fetches the **complete** PCO group id list (follows `links.next`), aborts if any page fails, if the list is empty, or if more than 50% of imported posts would be removed (filter `planning_center_cleanup_max_fraction`); then **trashes** (never deletes) imported posts whose id is absent. Only posts that carry the source id (and, in Living Springs mode, ak_source_system = planning_center) are candidates. Hand-made posts are never touched.
- Webhook `POST /wp-json/planning-center/v1/webhook`: see Security.

## Idempotency and target modes
| | Default (harvest.church, unchanged) | Living Springs mode (use_source_meta) |
|---|---|---|
| Group match key | meta groups-id (also writes group-id) | ak_source_id + ak_source_system=planning_center |
| Event instance match key | meta instance-id | ak_source_id + ak_source_system |
| Event id on instance | event-id | pco_event_id |
| Group meta | _description, group-id, contact-email, schedule, membership-count, header-image, sign-up-form--link | ak_source_system, ak_source_id, ak_source_url, ak_synced_at + group_field_map |
| Event meta | start-time/end-time (raw UTC ISO), approval-status, sign-up-form--link, image_url | ak_event_start, ak_event_end (site timezone, Y-m-d H:i:s), ak_event_all_day (0/1), ak_event_location, ak_source_url (church_center_url), ak_synced_at |
| Existing post on update | forced to publish (as before) | status left as the editor set it (trash is restored) |
| ak_sync_lock | ignored | locked posts are skipped |
| Taxonomies cleared on re-tag | all taxonomies of the type (as before) | only group_* / event_* (ak_campus, ak_audience kept) |
| Post types registered | events / groups if missing (as before) | none (only when the configured type is literally events/groups) |
A source id that already exists as a trashed post is restored, not duplicated (the v1.0 lookup used post_status any, which skips trash).
Event fields confirmed against PCO docs: EventInstance has all_day_event, location, church_center_url, starts_at, ends_at (UTC). The PCO **Event has no registration_url attribute**: v1.0 read one that never exists, so sign-up-form--link on events is always empty and ak_event_registration_url is not filled.

## Security (fixed in 1.0.1)
- Webhook: `permission_callback` = `planning_center_webhook_permission`. It requires header `X-PCO-Webhooks-Authenticity` = HMAC-SHA256 (hex) of the **raw request body** keyed with webhook_secret, compared with hash_equals. Empty secret, missing/empty header or mismatch: 401 and nothing runs. Rejections are logged without the body. PCO docs: https://api.planningcenteronline.com/docs/overview/webhooks.
- Secrets: no `print_r($options)`, no full response or webhook body logging; options are no longer passed as Action Scheduler arguments (those are stored in the database in plain text).
- Admin buttons (manual_import on admin_init): ignored unless one of the button fields is posted; then requires manage_options (403 otherwise) and the nonce `planning_center_admin_action` (each form has it).
- Destroyed webhooks **trash** only posts carrying exactly that id (an empty id does nothing).
- Still open: the settings page prints saved secrets into the password inputs' value attribute (visible to admins in page source).

## After deploying: clean up what v1.0 left behind
1. v1.0 wrote the API secret and webhook secret to the PHP/WordPress debug log (print_r of options). Check wp-content/debug.log on harvest.church and delete old logs.
2. v1.0 stored the settings array (with app_secret) as the argument of queued Action Scheduler actions. Purge finished/pending actions of hooks planning_center_import_groups, _import_events and _cleanup_missing_posts (WooCommerce/Tools > Scheduled Actions).
3. Consider rotating the PCO Personal Access Token.

## Remaining known issues (not changed)
- Cron/frequency: imports are manual or webhook only. `frequency` does nothing.
- Events: only the first 8 future instances; no cleanup of removed or past instances (event cleanup stays commented out).
- The groups call asks for `include=tags,enrollment`; PCO's Group docs list enrollment, group_type, location as includes, so "tags" may be ignored. Tags come from the per-group tags call anyway. Not changed, effect unverified.
- `filter=future` and `where[visible_in_church_center]=true` on /calendar/v2/events are from the v1.0 file and unverified.
- `pco_id` term meta is looked up without saying whether it is a group tag or an event tag; group and event tag ids could collide.
- Two Action Scheduler workers importing the same new item at once could create two posts (no lock).
- The webhook handler imports inline (including the tags call), so a slow PCO response delays the webhook reply.
- Rate limit 100 requests / 20 s per PCO user is not throttled.
- No uninstall routine; header author/version placeholders.

## Tests (scratch WordPress, mock PCO responses, no live calls)
Run from the repo: `tests/scratch/run.sh phase0` (58 checks), `tests/scratch/run.sh phase1` (45), `tests/scratch/run-cpt.sh` (4). Needs a SQLite WordPress (default /workspace/pco-sync-scratch/wp, a throwaway copy) and wp-cli. `mock-pco.php` (copied into mu-plugins there) stubs Action Scheduler and answers every planningcenteronline.com request from the test. `control-test.php` is a negative control to run against the v1.0 file (it shows the unsigned delete and the delete-all cleanup). Note: the SQLite scratch DB rewrites ISO datetime meta values to "Y-m-d H:i:s"; MySQL does not.
Covered: HMAC accept/reject cases, destroyed/updated webhooks, cleanup failure modes and the 50% guard, no secret in logs or action args, nonce and capability, enrollment parsing, tag assignment, idempotency, trash restore, Living Springs fields and timezone (CST and CDT), ACF write path, ak_sync_lock, other-system posts untouched, settings sanitizer, unknown post type, events switch, CPT registration in a fresh process.
**Not covered:** real PCO payloads and real Action Scheduler runs (stubbed), MySQL, the admin page in a browser, large data sets, Bricks templates reading the fields.

## Living Springs: what is still unverified
- ak_group field names, and whether ak_source_*, ak_synced_at, ak_sync_lock exist on ak_group. The field map is empty until Jonathan confirms.
- ak_sync_lock and ak_synced_at semantics/format are assumed (any non-empty lock = locked; synced_at = site-local Y-m-d H:i:s). ak_sync_status is not written (values unknown).
- Tag mapping to ak_campus / ak_audience is not done (tags become group_* / event_* taxonomies).
- Living Springs has no staging (lifeatlsc.wpenginepowered.com is the same install).
