# pco-sync: NOTES

Plugin name in header: **Planning Center Importer**, **Version 1.1.0** (branch `fix/security-and-targets`, local only, not merged, not pushed, not deployed). Author header is still the placeholder "Your Name". Main file `pco-sync.php`, one class `PlanningCenterImporter` plus loose functions.

**2.0.0-dev** is on local branch `feat/2.0` (on top of fix/security-and-targets and proposal/2.0). See the 2.0 section at the end. Design: docs/PROPOSAL-2.0.md.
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
Event fields confirmed against PCO docs: EventInstance has all_day_event, location, church_center_url, starts_at, ends_at (UTC). Correction (2.0 work, PCO Calendar v2 docs): the PCO **Event does have a registration_url attribute**. 1.x reads it from the EventInstance, where it does not exist, so sign-up-form--link stays empty there. The 2.0 engine reads it from the included Event and writes ak_event_registration_url only when it is non-empty.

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

## 2.0 (branch feat/2.0, local only; now 2.0.0-beta.1)

Jonathan's decisions of 2026-12-15 are recorded in docs/PROPOSAL-2.0.md. Nothing has been pushed, merged or deployed. Every test uses mock Planning Center responses.

### Commits
| Commit | Branch | What |
|---|---|---|
| `3687bfd`, `10131cd` | proposal/2.0 | Proposal, then the recorded decisions |
| `e7011ce` | feat/2.0 | Phase 1: split into src/ classes, behaviour-preserving (1.x defaults), vendored kit, unit tests |
| `01a78fb` | feat/2.0 | AK preset: source system `pco`, provenance prefix settings, ak_sync_status ok/error, default AK group field map |
| (tip) | feat/2.0 | Phase 2: v2 engine (opt-in), filters, tag cache, delta cursor, run lock and log, CLI, docs |

### Layout
- `pco-sync.php` is the bootstrap plus the `PlanningCenterImporter` facade. Its public methods are unchanged, and the global webhook functions remain as wrappers.
- `src/` is in namespace `ArtSpeak\PcoSync` and loaded by `src/autoload.php`:
  - Settings, Api/Client, Api/Response, Support/Time.
  - Mapping/GroupMapper, Mapping/EventMapper, Mapping/Filters.
  - Store/Upserter, Store/Cleanup, Taxonomy/Tags, Source/TagMap.
  - Sync/Importer (the 1.x flow), Sync/Runner (the v2 flow), Sync/State.
  - Webhook/Controller, Admin/App, Admin/Forms, Admin/Screens (2.0 screens; 1.x SettingsPage retired), Admin/Kit, Cli/Command, Plugin.
- `vendor/artspeak-admin-ui/` is an unmodified copy of the kit. The source and commit are in `vendor/artspeak-admin-ui.SOURCE`. Change the kit in its own repo first, never this copy.

### Engine switch
- Setting `engine`: `legacy` is the default and is exactly the 1.x flow. `v2` is opt-in, so harvest.church behaves as before until someone turns it on.
- **Legacy:**
  - Groups are included when enrollment is open (`Filters::LEGACY_GROUP_RULES`).
  - Tags become `group_*` taxonomies automatically.
  - Events: 1.x behaviour.
- **v2 groups:**
  - One list call with `fields[Group]` to get tag_ids. If that call fails, it falls back to one tags call per group.
  - Inclusion rules come from the `group_rules` setting (enrollment_open, visibility_public, group_types_include/exclude, tags_any, tags_none). No rule is applied by default.
  - Filters come from the `group_filters` setting.
- **v2 events:**
  - `/calendar/v2/event_instances` with a rolling window (`event_window_months`: default 6, clamped to 3-6 unless `event_window_max` overrides it).
  - Includes event and tags, with a delta cursor on updated_at (5-minute overlap).
  - Skips instances not visible in Church Center and canceled instances.
  - Every instance becomes its own post. There is no repeater recurrence.
- **Filters:**
  - Each filter is `{source: "tag_group:<id>" | "group_type", taxonomy, term_labels: {"PCO name": "label"}}`.
  - Terms are created with the PCO name unless a label override is set.
  - Term meta `pco_name` and `pco_key` (`app:tag:id`) let a later rename or override update the same term instead of creating a new one.
  - Term names are compared after html_entity_decode, because WordPress stores `&` as `&amp;`.
- **Change detection:**
  - Post meta `_pco_hash` holds a content hash, and unchanged rows are not written.
  - A dry run (`--dry-run`) prints field diffs and writes nothing.
- **Cleanup:** only in full mode. It compares against every listed group, so a group excluded by rules is not trashed. The 50% guard still applies.
- **Triggers:**
  - A webhook upsert queues `pco_sync_run` (kind, delta, webhook), debounced 60 s through Action Scheduler.
  - Destroyed deliveries still trash inline.
  - The `webhook_last` cursor is stored.
  - The scheduled reconcile is Sync\Schedule (see Phases 3-5 below).
- **State:**
  - Lock option `pco_sync_lock` (900 s TTL).
  - Cursors in `pco_sync_state`.
  - Run log in option `pco_sync_runs`, keeping the last 50. The proposal called for a table; an option was enough for now.
  - Tag map in transient `pco_sync_tagmap_{app}` (1 day).
- **CLI:** `wp pco sync [--kind=groups|events|all] [--mode=full|delta] [--dry-run]` and `wp pco status`.
- **Credentials:** wp-config constants `PCO_SYNC_APP_ID`, `PCO_SYNC_SECRET` and `PCO_SYNC_WEBHOOK_SECRET` override the saved option.
- **API client:**
  - Paces itself from the X-PCO-API-Request-Rate headers and slows down at 80%.
  - Retries a 429 up to 5 times, honouring Retry-After capped at 60 s.
  - Optional version pins per product (`api_versions`; none by default).

### Living Springs (AK) preset, from live wp-admin as reported by Jonathan on 2026-12-15
- Provenance:
  - ak_source_system is `pco` (setting `source_system_value`).
  - Also written: ak_source_id, ak_source_url, ak_sync_status (`ok` on write, `error` on a failed update), ak_synced_at, ak_sync_lock.
  - Rows whose source system is manual or another system are never touched. There are 3 manual groups now.
- **Clone prefix unverified:** the ACF clone may store the fields as `ak_group_provenance_ak_source_id` and so on. Set `group_provenance_prefix` / `event_provenance_prefix` once a real row is checked. Both default to empty.
- **Events:** ak_event_start, ak_event_end, ak_event_all_day, ak_event_location, ak_event_registration_url (written only when non-empty).
- **Groups:**
  - The default map is schedule → ak_group_meeting_cadence and public_church_center_web_url → ak_group_signup_url.
  - ak_group_next_meet is not filled yet.
  - There are no leader, contact or location fields.
- **Taxonomies:**
  - ak_event uses ak_audience and ak_campus. ak_group uses ak_ministry_area, ak_audience and ak_campus. All are empty on the site.
  - They are mapped through `group_filters` / `event_filters`. AK mode has no automatic taxonomies.

### 2.0.0-beta.1: Phases 3-5 (branch feat/2.0, local only)
**Phase 3: safety-net schedule** (`src/Sync/Schedule.php`)
- Recurring Action Scheduler actions on hook `pco_sync_run`, group `pco-sync`:
  - Daily full sync at `reconcile_time` (site time zone, default 03:00), args `[all, full, schedule]`.
  - Hourly quick sync, args `[all, delta, schedule]`. 2.0 engine only.
- `hourly_delta` takes `auto`, `on` or `off`. `auto` runs the hourly sync only when webhooks are off, meaning the 2.0 engine with no webhook secret.
- Webhooks stay the primary trigger.
- `ensure()` is idempotent and reschedules when the wanted schedule or time changes. Admin loads run `maybe_ensure()` (signature option `pco_sync_schedule_sig`); deactivation clears the schedule.
- Every run goes through `Plugin::handle_run_hook`:
  - The master switch applies to everything except manual runs.
  - The run lock is respected. A locked run is logged with status `locked`.
  - A locked webhook run is retried 60 s later as `webhook_retry`, so the change is not lost.
  - With the 1.x engine, a scheduled full run queues the 1.x import (logged `queued`) and quick-sync requests are ignored.
- Proved on the plugin's own bundled Action Scheduler 3.8.2 in the scratch DB (`tests/scratch/run-as.sh`). That test checks that the recurring rows exist, that `ActionScheduler::runner()->process_action()` runs the sync, that the next run gets queued, and that a held lock skips the run.

**Phase 4: admin screens** (`src/Admin/App.php`, `Forms.php`, `Screens.php`). These replace `SettingsPage.php` and its five 1.x buttons.
- Settings > Planning Center (`admin.php?page=artspeak-pco-sync`) has six screens. The five sub-screens are hidden routes (`artspeak-pco-sync-{connection,content,filters,schedule,activity}`), so kit assets and the `asp-app` body class apply. The old slug `planning-center-importer` redirects to Overview.
- **Overview:** status rows, last run and errors, Sync now (native `<dialog>` confirm with the safe action autofocused), and Preview changes (dry run shown as kit diffs, stored for one hour per user).
- **Connection:** secrets are masked (`asp-secret`, never echoed) and kept with `Settings::keep_or_replace`. Each has a remove checkbox. wp-config constants make their fields read-only. The screen also shows the webhook URL and has Test connection: one read per app, reporting the HTTP status only.
- **What to sync:**
  - Preset, applied through a dialog.
  - Engine and post types.
  - Group rules: open enrollment, public, group types, tags any/none. None is hard-coded.
  - Event window (3-6 months), Church Center only, field map, provenance prefixes.
- **Filters:** each PCO tag group (plus Group type) maps to a site taxonomy, "not a filter", or a new one named after the tag group. Filter label and per-term overrides are posted by PCO id and stored by PCO name. Legacy sites also get "Automatic (1.x)".
- **Schedule & cleanup:** master switch, webhook status, daily time, hourly quick sync, cleanup on or off, and a stuck-lock clear behind a danger dialog.
- **Activity:** the run table and the upgrade record.
- Every change goes through `admin-post.php` (`pco_sync_save` per screen, `pco_sync_action` per op), with nonce `{action}_{screen|op}` and the manage_options capability.
- Notices are kept per user in a transient, never in the URL.
- `Settings::save()` bypasses the 1.x options.php sanitizer, which is still registered for compatibility.
- Only kit pieces and native `<dialog>`/`<details>` are used: no screen CSS or JS, and the kit itself is unchanged.
- **Preview gate:** the schedule and cleanup can be turned on only after a preview that read Planning Center in full. `State` cursor `preview_at` is set only when `read_failed` is false.

**Phase 5: migration and presets** (`src/Migration.php`, `src/Presets.php`)
- Option `pco_sync_schema` = 2. The migration runs once, on activation or the first `init`.
- A 1.x option is matched to a preset:
  - **Legacy:** harvest.church shape. Engine `legacy`, `group_rules` and `group_filters` left unset, so 1.x behaviour is unchanged.
  - **AK:** use_source_meta or an ak_ post type. Engine `v2`, empty rules and filters, post types and prefix kept.
- After migration, `schedule_enabled` is 0 and `cleanup` is `off`. The 1.x import no longer queues its cleanup job while cleanup is off, and `Store\Cleanup::run` does nothing then.
- Credentials and `sync_enabled` are kept. The unused `frequency` is removed.
- The record is saved in `pco_sync_migration` and contains no secrets.
- A preset sets targets and the engine only. Credentials, schedule and cleanup are left alone. Switching to Legacy removes rules and filters.
- Version is 2.0.0-beta.2.

**New settings keys:** `preset`, `schedule_enabled`, `reconcile_time`, `hourly_delta`, `auth_mode` (`pat` default when missing; `oauth` when connected via OAuth; `PCO_SYNC_APP_ID` / `PCO_SYNC_SECRET` constants always force `pat`), and `cleanup` can be `off`.

**OAuth 2.0 authentication (2.0.0-beta.2, `docs/OAUTH-SPEC.md`)**
- Auth layer in `src/Auth/`: `Provider` interface, `PatProvider` (Basic auth), `OAuthProvider` (Bearer auth with proactive refresh at <300 s, single 401 retry, and clone guardrail), `TokenStore` (options `pco_sync_oauth` and `pco_sync_oauth_fp`, both non-autoloaded), `Crypto` (AEAD via libsodium XChaCha20-Poly1305 with OpenSSL AES-256-GCM fallback, keyed from `wp_salt('auth')`), `RefreshLock` (atomic `pco_sync_token_lock`, 60 s TTL, double-checked re-read after acquiring lock), `BrokerClient` (default `https://connect.artspeakcreative.com`, overridable via `PCO_SYNC_BROKER_URL` / `PCO_SYNC_OAUTH_BROKER` constants and `pco_sync_broker_url` filter; never ships a `client_secret`), and `ConnectController` (`admin_post_pco_sync_oauth_{connect,return,disconnect,use_pat,claim_site}` with `jti` replay transient).
- Staging-clone guardrail: binds tokens to normalized `home_url()`, `wp_get_environment_type()`, and `pco_sync_oauth_fp`, plus `PCO_SYNC_OAUTH_PAUSE` constant override. On mismatch, pauses without calling the broker and offers "Connect this site separately" or "This is the live site (it moved)" behind a native `<dialog>`.
- Connection screen (`src/Admin/Screens.php`) renders Disconnected (OAuth primary), Connected (OAuth), Connected (PAT), Needs reconnect, and Paused (copied site) states, keeping PAT inside a collapsible `<details>` Advanced block. `wp pco status` shows connection summary and `wp pco connection` prints connection health (never tokens or secrets).

### Unverified (needs a real PCO account, read-only)
- The `fields[Group]=...,tag_ids` syntax. The fallback path is tested.
- `/groups/v2/group_types` response shape (used for the rules and filters lists).
- Webhook event names.
- Whether instance-included tags equal event tags.
- Whether a parent Event edit bumps the instance `updated_at`.
- Real payload shapes, and MySQL (the scratch site uses SQLite).
- Real WP-Cron and Action Scheduler queue-runner timing on a live host. The scratch test runs actions directly.
- Live Planning Center OAuth flow against the ArtSpeak broker (`https://connect.artspeakcreative.com`): connect, consent scopes (`groups calendar`), token rotation after 2 h, disconnect/revoke, and whether a second OAuth grant for the same PCO user leaves the first grant valid.

### Not built yet
- Run-log retention UI (the log keeps the last 50 runs).
- Multi-site or multiple PCO accounts.

### Tests
`tests/run-all.sh` runs:
- Unit tests: 105 (includes 37 OAuth unit tests).
- Scratch suites: phase0 58, phase1 45, ak 16, v2 50, phase3 24, migration 24, admin 48, oauth 24.
- `as-real`: 10, on the bundled Action Scheduler.
- `cpt`: 4.
- A CLI dry-run smoke test.

Screenshots: `tests/screens/shoot.sh` seeds the scratch site from mocks, serves it with `php -S`, logs in with headless Chrome (playwright-core installed outside the repo), saves PNGs to /workspace/pco-sync-shots/, and runs three end-to-end checks:
- Connection save.
- Preview with no PCO access (fails safely).
- Forged nonce (403).
