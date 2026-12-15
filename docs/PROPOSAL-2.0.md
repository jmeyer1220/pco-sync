# pco-sync 2.0: redesign proposal

Status: **proposal only.** No code written, nothing on any site, nothing pushed. Written 2026-12-15 against branch `fix/security-and-targets` (1.1.0). Planning Center facts below were checked on 2026-12-15 against the official API guides (api.planningcenteronline.com/docs/overview/*) and the machine-readable API reference (`https://api.planningcenteronline.com/{groups,calendar,webhooks}/v2/documentation`). Anything not confirmed there is marked **UNCONFIRMED**.

---

## Decisions (Jonathan, 2026-12-15): these override the rest of this document

1. **What hurts:** "all of it". Build all phases; no single priority.
2. **Groups use the church's own language.** Inclusion rules and site filters are config-driven from that church's PCO **tag groups** and **group types**: the admin lists them from the API; the site owner picks which tag groups (and/or group types) become site filter taxonomies; PCO names are kept as term names, with an optional label override per taxonomy and per term. **No hard-coded enrollment rule.** "Enrollment open" and "Visible in the public Church Center directory" are optional inclusion rules (off unless chosen), alongside include/exclude by group type and by tag. The Legacy preset turns "enrollment open" on, so harvest.church behaves as today.
3. **Events:** rolling window, configurable **3 to 6 months, default 6** (min 3, max 6; a `pco_sync/event_window_months_max` filter can override the cap).
4. **Webhooks are the primary trigger.** A verified delivery never imports inline: it queues a debounced delta sync (one Action Scheduler action, coalesced for about 60 s). The scheduled run becomes a **reconcile safety net** (default every 6 hours; full window scan daily) that catches missed or failed deliveries. The Connection screen shows webhook health (last delivery, last signature failure).
5. **Kit:** yes to adding the password field and PHP helpers to artspeak-admin-ui (Phase 0).

Approved: build locally (Phases 0 and 1, Phase 2 with mocked PCO data). No pushes, merges, or site changes without a separate go.

---

## 1. Why it hurts now (from the code)

1. **One 1,400-line class does everything**: HTTP, paging, mapping, saving, tags, cleanup, settings page, webhook. Every fix touches everything, so every change is risky.
2. **It re-imports everything, every time.** Each run re-fetches every group and every event and rewrites every post, meta row and tag, even when nothing changed in Planning Center.
3. **It makes one API call per item on top of the list call.** For each group it calls `/groups/{id}/tags`; for each event it calls `/events/{id}/tags` and `/events/{id}/event_instances`. The `include=tags` it asks for on groups does not exist (Group's includes are only enrollment, group_type, location), so the per-group call is the only way it gets tags.
4. **It fans out into one Action Scheduler job per group and per event.** 100 items = 100+ queued jobs, each a full WordPress bootstrap, drained a batch at a time by WP-Cron. A "sync" takes minutes, and there's no single place to see whether it finished.
5. **There is no real schedule.** The Frequency setting does nothing; cron is commented out. Imports only happen when someone presses a button or a webhook arrives.
6. **Five buttons with unclear jobs** (Create Taxonomies, Manual Import, Tag Assignment, Tag Import, Event Import), some of which have to be pressed in the right order.
7. **No visibility.** Results go to `error_log` only: no last-run time, no counts, no errors on screen, no preview of what a run will change.
8. **No rate-limit handling, no API version pin, no overlap lock.** Two runs can create duplicate posts; a 429 just fails; PCO's per-app default version applies silently (Groups `2026-11-10` already removed `listed` / `publicly_visible`).
9. **Site differences are code branches** (`use_source_meta` if/else), not configuration. Adding a third church means more ifs.
10. **Leftovers** listed in NOTES.md: events import off, no event cleanup, secrets echoed into the settings form, tag-id collision between group and event tags, inline webhook processing.

(1.0.1 already fixed the security and data-loss bugs: webhook HMAC, safe cleanup, secrets out of logs. 2.0 keeps those guarantees.)

---

## 2. Target architecture

### 2.1 Small classes, one job each (`includes/`, namespace `ArtSpeak\PcoSync`)

| Class | Job |
|---|---|
| `Api\Client` | Basic-auth GET with `X-PCO-API-Version` pinned per app; follows `links.next` (per_page 100); reads `X-PCO-API-Request-Rate-Count/Limit` and slows near the limit; on 429 waits `Retry-After` and retries (max 5); counts calls per run. Never hard-codes the limit (PCO says not to). |
| `Source\Groups`, `Source\EventInstances` | Build the one list request per kind and yield normalized records (id, attributes, included enrollment/event/tags). |
| `Source\TagMap` | Caches tag_groups + tags (id to name, group) in a transient for 24 h; one small fetch per day instead of one per item. |
| `Mapping\Profile` | The site's config (section 3): post type, match key, field map, taxonomy map, filters. |
| `Mapping\Mapper` | Record + Profile to a `PostPlan` (title, content, status rule, meta, terms). Pure function, unit-testable without WordPress. |
| `Store\Upserter` | Finds the post by source id (one bulk lookup per run, not one query per item), compares a content hash (`_pco_hash` meta) and **skips unchanged posts**; writes through ACF when the field exists, else post meta; respects `ak_sync_lock`; restores from trash instead of duplicating. |
| `Store\Cleanup` | 1.0.1 guards kept (abort on failed/empty list or >50% removal, trash never delete, only plugin-owned posts) and extended to event instances (ended, canceled, or gone from the window). |
| `Sync\Runner` | One run = fetch, map, upsert in batches, cleanup, log. Holds a lock (option with expiry) so runs never overlap. Supports `dry_run` (writes nothing, returns the plan as a diff). |
| `Sync\Scheduler` | One recurring Action Scheduler action (`as_schedule_recurring_action`) at the chosen interval; reschedules on save; cleared on deactivate. Server cron can call WP-CLI instead. |
| `Webhook\Controller` | Same REST route; HMAC check unchanged; **primary trigger**: answers 200 immediately and enqueues one debounced delta sync (coalesced about 60 s). Never imports inline. Records last delivery for the health display. |
| `Log\RunLog` | Table `{prefix}pco_sync_runs` (started, finished, trigger, status, created/updated/unchanged/trashed/skipped counts, api_calls, errors JSON). Keeps 90 days. |
| `Cli\Command` | `wp pco sync [--kind=groups|events] [--dry-run] [--verbose]`, `wp pco status`, `wp pco test-connection`, `wp pco profile export|import`. |
| `Admin\*` | Screens on the ArtSpeak UI kit (section 4). |

Patterns borrowed: churchworks-sermons (Application/Import/Admin split, dedupe on source id, CLI tests with fixtures, failure caching), as-ccb-sync 2.2.0 (run lock, safe defaults: no schedule and cleanup off until set), ak-event-repeater (presets, AS/cron hook cleared on deactivation).

### 2.2 Fetch strategy (the efficiency win)

**Groups.** Planning Center's Group has **no `updated_at` attribute and no `where[updated_at]`** in any listed version, so true delta sync isn't possible for groups. It doesn't need it: one list call returns up to 100 groups.
`GET /groups/v2/groups?where[archive_status]=not_archived&include=enrollment,group_type,location&per_page=100` plus a sparse-fieldset request for `tag_ids` (the docs say tag_ids is "only available when requested with the ?fields param"; exact `fields[Group]=…` syntax **UNCONFIRMED**, test with a real token). Tags then resolve from the cached TagMap: **zero per-group calls**. Changes are detected locally by hash, so unchanged groups cost no writes.

**Events.** Switch from per-event calls to the top-level instances endpoint, confirmed in the docs:
`GET /calendar/v2/event_instances?filter=future&include=event,tags&order=starts_at&where[starts_at][lte]={window end}&per_page=100`
EventInstance supports `where[updated_at]` with gt/gte/lt/lte and `order=updated_at`, so frequent runs can ask only for `where[updated_at][gte]={cursor}` (cursor = last successful run start minus 5 min overlap). A full window scan still runs once a day, because an edit to the parent Event may not bump the instance's `updated_at` (**UNCONFIRMED**). Event's `visible_in_church_center` comes back on the included Event and is filtered in code (querying on an included association, `where[event][…]`, is a documented JSON-API pattern but **UNCONFIRMED** for this endpoint).

Correction to NOTES.md: Event **does** list `registration_url` in the Calendar reference for both 2022-07-07 and 2026-06-22, so it can map to `ak_event_registration_url` / `sign-up-form--link` (still verify with real data).

**Batching.** One Runner job processes everything in batches of ~50 posts per Action Scheduler action (with `wp_defer_term_counting` / `wp_suspend_cache_invalidation` around each batch), instead of one job per item.

### 2.3 Before vs after (estimate)

Assumptions: a mid-size church with 80 non-archived groups (60 with open enrollment), 6 tag groups, 40 future visible events averaging 8 upcoming instances (320 instances), and 0 to 5 changes per hour.

| | 1.x today | 2.0 hourly run | 2.0 daily full run |
|---|---|---|---|
| Groups API calls | 1 list + 60 tag calls + 1 cleanup list = **62** | 1 | 1 (+7 TagMap refresh) |
| Events API calls (if enabled) | 1 list + 40 tag calls + 40 instance calls = **81** | 1 (delta) | 4 (320 / 100) |
| **Total API calls** | **~143** | **~2** | **~12** |
| Action Scheduler jobs | ~100 (1 per item) + 3 | 1 | ~8 (batches) |
| Posts rewritten | all ~380, every run | only changed (0 to 5) | only changed |
| Wall time | minutes (queue drains via WP-Cron) | a few seconds | well under a minute |
| Runs automatically | no (Frequency is dead) | yes | yes |

So roughly **70x fewer API calls per hourly run, ~12x fewer even on the full daily run, ~100x fewer background jobs, and near-zero database writes when nothing changed.** These are estimates from the code paths and the docs, not measurements; Phase 2 measures them on real data (RunLog records api_calls and timings per run).

Rate limit check: 100 requests / 20 s per user is the documented default (offset above 30,000: 75 / 20 s), and PCO says limits can change without notice, so the Client reads the headers. 2.0's worst case (~12 calls) is far below it; 1.x's ~143 bursts could hit it.

---

## 3. Mapping model: one profile per site

All site differences become one settings object (`pco_sync_profile` option, exportable as JSON via CLI and admin):

```json
{
  "groups": {
    "enabled": true,
    "post_type": "ak_group",
    "match": { "meta": "ak_source_id", "system_meta": "ak_source_system", "system": "planning_center" },
    "include": { "rules": [], "group_types": [], "tags_any": [], "tags_none": [] },
    "optional_rules_available": ["enrollment_open", "visibility_public"],
    "status_on_create": "publish", "status_on_update": "keep",
    "fields": {
      "post_title": "name", "post_content": "description",
      "ak_source_url": "public_church_center_web_url",
      "ak_group_schedule": "schedule", "ak_group_image": "header_image.medium"
    },
    "filters": [
      { "source": "tag_group:12", "pco_name": "Campus", "taxonomy": "ak_campus", "label": null },
      { "source": "tag_group:15", "pco_name": "Life Stage", "taxonomy": "group_life_stage", "label": "Season of life", "term_labels": { "Young Adults": "20s & 30s" } },
      { "source": "group_type", "taxonomy": "ak_group_type", "label": null }
    ]
  },
  "events": { "enabled": true, "post_type": "ak_event", "window_months": 6, "...": "..." }
}
```
(Field names above are illustrative; the real ak_group/ak_event names come from the AK Church Content ACF JSON and are **unverified**.)

**Presets** (shipped JSON, pick one then adjust):
- **Legacy (1.x)**: exactly today's harvest.church behavior: `groups`/`events` post types, meta keys `groups-id`, `group-id`, `instance-id`, `event-id`, `contact-email`, `schedule`, `membership-count`, `header-image`, `sign-up-form--link`, `start-time`, `end-time`, taxonomies `group_*`/`event_*` from tag groups. Default after upgrade.
- **AK Church Content**: `ak_group`/`ak_event` with `ak_source_*`, `ak_synced_at`, `ak_sync_lock`, `ak_event_start/end/all_day/location` (site time), tag groups mapped onto existing taxonomies (ak_campus, ak_audience) instead of creating new ones.

Transforms are a short fixed list (`site_time`, `date`, `bool01`, `html`, `plain`, `url`, `first`), not code. A filter `pco_sync/post_plan` lets a site plugin adjust a plan in PHP if ever needed. harvest.church and Living Springs then differ **only in settings**.

---

## 4. Admin UX on the ArtSpeak admin UI kit

### What the kit actually has (artspeak-admin-ui, main `180ca95`, read 2026-12-15)
- PHP components: `Panel`, `Tabs`/`Tab`, `Section`, `FieldGroup`, `SelectField`, `TextField` (text/search/url/email/textarea), `ToggleField`.
- CSS-only pieces (no PHP class): `.asp-btn` (+`--quiet`, `--danger`), `.asp-choice`, `.asp-table-wrap/.asp-table`, `.asp-progress` + native `<progress>`, `.asp-diff` (`<del>`/`<ins>`), `.asp-pill`, `.asp-empty`, `.asp-toolbar`, `.asp-finding`, `.asp-rule`.
- Kit rules: masthead tabs are **real `admin.php?page=` routes, each with its own save**, not a client-side switcher; assets load on hooks containing `artspeak` (or via `artspeak_ui_enqueue`/`artspeak_ui_active`); missing pieces are added to the kit first, never to the vendored copy.
- No vendored copy of artspeak-admin-ui exists yet in any plugin on the box; artspeak-style and resource-gate vendor the older `artspeak-framework` snapshot (same components).

**Kit gaps to fill upstream first (small PR to artspeak-admin-ui):** `TextField` type `password` that never renders a saved value (placeholder "Saved" + "Replace" link), and optional thin PHP helpers for Button, Table, Progress, Diff, Choice. Without these, pco-sync would hand-write the markup with kit classes (allowed, but less repeatable).

**Loading:** vendor unmodified at `vendor/artspeak-admin-ui/`. If `ARTSPEAK_FRAMEWORK_PATH` is already defined (Framework plugin or another ArtSpeak plugin), use it; otherwise define it to the vendored copy (artspeak-style's pattern). Works standalone. Don't define `ARTSPEAK_FRAMEWORK_VERSION` as the plugin's version (the as-ccb-sync collision noted in INVENTORY).

### Screens (one menu item "Planning Center", page slugs `artspeak-pco-*`, masthead nav across them)

| Screen | Contents | Kit pieces |
|---|---|---|
| **Overview** (default) | Last run (time, trigger, status pill), counts created/updated/unchanged/trashed, API calls, next scheduled run, errors as findings; **Sync now** and **Preview changes (dry run)**. Empty state with setup checklist when not connected. | Panel, Section, `.asp-table`, `.asp-pill`, `.asp-finding`, `.asp-btn`, `.asp-progress`, `.asp-empty` |
| **Connection** | App ID, Secret (masked, never echoed), webhook secret (masked), "Use wp-config constants" note when `PCO_SYNC_APP_ID`/`PCO_SYNC_SECRET` are defined (fields then read-only), **Test connection** (calls `/groups/v2` and `/calendar/v2`, shows org name, version pins, rate-limit headroom), webhook URL to copy. | FieldGroup, TextField (password after kit PR), `.asp-btn--quiet`, `.asp-pill` |
| **What to sync** | Toggles for Groups and Events; group inclusion rules built from this church's PCO group types and tags, plus optional "enrollment open" and "public in Church Center" rules; a "Site filters" list of the church's tag groups (pick which become taxonomies, keep PCO names, optional label overrides); event filters (visible in Church Center, approved, window 3 to 6 months, default 6); preset picker. | ToggleField, SelectField, `.asp-choice` |
| **Mapping** | Per kind: post type, match key, field rows (PCO attribute to WP field, populated from ACF field groups of that post type when ACF is active), tag group to taxonomy rows; Export/Import profile JSON. | Section, `.asp-rule` rows with `.asp-rule__fields`, SelectField, TextField |
| **Schedule & cleanup** | Webhook status (primary trigger) and reconcile interval (off / hourly / every 6 h, default / daily), "server cron" hint with the WP-CLI line, cleanup mode (off / trash missing), max-removal guard, event grace period. Turning cleanup on opens a confirm dialog. | SelectField, ToggleField, `.asp-btn--danger` + `.asp-choice.is-danger` |
| **Activity** | Run table (last 90 days), click a run for its item list; dry-run diffs shown per post. | `.asp-table`, `.asp-diff`, `.asp-toolbar`, `.asp-search` |

The five buttons go away: taxonomies are created on demand from the mapping, tags come with each run, events are a toggle.

**Front-end pattern choices** (checked against the modern-web-guidance guides: dialog, declarative-dialog-popover-control, validate-input-after-interaction, accessible-error-announcement):
- Confirmations (turn on cleanup, clear log) use native `<dialog>` opened with `command="show-modal" commandfor=…`. Invoker commands are Baseline only since Dec 2025, so feature-detect `'commandForElement' in HTMLButtonElement.prototype` and fall back to a few lines of `showModal()` in `plugin-ui.js` (vendored, no CDN in wp-admin).
- Sync now and dry run are normal POST forms to `admin-post.php` (work without JS). With JS, the Overview polls a small REST status route and updates the native `<progress>` plus a `role="status"` live region.
- Field validation uses `:user-invalid` with `aria-invalid` kept in sync; no custom validation library.
- Any new visual piece (e.g. run-status card) is added to the kit, not to a plugin stylesheet.

---

## 5. Migration, versioning, tests, phases

### Migration from 1.x without data loss (harvest.church first)
- Keep folder/slug `pco-sync` and main file `pco-sync.php`, so WordPress treats 2.0 as an update (no reactivation, no orphaned posts).
- On first load, a one-time migration copies `planning_center_settings` into the new options with the **Legacy (1.x)** preset, keeps the old option for rollback, and keeps `sync_enabled` as it was (off on harvest.church), schedule **off** and cleanup **off** until someone turns them on.
- Posts are matched by the same meta keys 1.x wrote (`groups-id`, `instance-id`, or `ak_source_id`), so nothing is re-keyed or duplicated. `_pco_hash` is written on first touch.
- Term meta: keep `pco_id`, add `pco_tag_key` (`groups:123`/`calendar:123`) to end the collision; lookups prefer the new key.
- Webhook route `planning-center/v1/webhook` stays (alias of the new route) so existing PCO subscriptions keep working.
- Rollout gate: on harvest.church run `wp pco sync --dry-run` (or the Preview button) first; expected diff is close to zero beyond hash backfill. Only then enable the schedule. Requires Jonathan's go on that site.
- Cleanup of v1.0 leftovers (debug.log, AS actions holding the secret, token rotation) stays as listed in NOTES.md.

**Version:** 2.0.0 (new settings model, new admin, new runner). 1.1.0 is not shipped separately unless Living Springs needs groups before 2.0 is ready.

### Test plan
- **Unit (no WordPress):** Mapper and transforms against recorded PCO JSON fixtures (one per kind, per preset); Client paging, 429/Retry-After and header-based slowdown with a fake transport.
- **Integration (scratch WordPress, existing `tests/scratch` harness, mock PCO):** port the 107 existing checks (HMAC, cleanup guards, idempotency, trash restore, lock, Living Springs timezone); add: unchanged run writes 0 posts, delta cursor, event cleanup window, overlap lock, migration from a 1.x options + posts snapshot (zero diff), dry run writes nothing.
- **Real API, read-only:** `wp pco test-connection` and `wp pco sync --dry-run` with a real token on a scratch site to confirm the UNCONFIRMED items (fields[Group], parent-Event edits vs instance updated_at, webhook event names via `GET /webhooks/v2/available_events`), and to measure API calls and time.
- **Admin:** keyboard and screen reader pass on each screen; no secret in page source; works with and without the ArtSpeak Framework plugin active.

### Build order (rough effort)

| Phase | What | Points |
|---|---|---|
| 0 | Kit PR to artspeak-admin-ui: password field, optional Button/Table/Progress/Diff/Choice helpers, dialog fallback in plugin-ui.js | 1.50 |
| 1 | Core split: Client (paging, version pin, rate-limit backoff), Mapper, Profile + Legacy preset, Upserter (bulk lookup, hash skip, lock), RunLog; parity with 1.1.0 tests | 5.00 |
| 2 | Efficient fetch: single groups list + TagMap, event_instances endpoint + delta cursor + daily full scan, event cleanup, batching; real-API dry run to confirm UNCONFIRMED items and measure | 3.50 |
| 3 | Scheduler (recurring AS + lock), debounced webhook, WP-CLI commands | 2.50 |
| 4 | Admin screens on the kit (6 screens, masked secrets, wp-config constants, dry-run diff, activity) | 4.00 |
| 5 | Migration routine + AK Church Content preset + Living Springs profile (after ak_group/ak_event fields are confirmed) | 2.00 |
| 6 | Release prep: readme/changelog, zip, rollout checklists for harvest.church and Living Springs (deploys only with Jonathan's go) | 1.00 |
| | **Total** | **19.50** |

Phases 1 to 3 are usable from WP-CLI before the new admin exists; Phase 4 can start in parallel once Phase 0 lands.

---

## 6. Open questions for Jonathan

Answered 2026-12-15 (see Decisions at the top): 1 what hurts, 2 groups, 3 events window, 4 webhooks, 5 kit.

Still open:
6. **Living Springs fields:** the ak_group / ak_event ACF field names. No AK Church Content or haven-design-system ACF JSON for ak_group / ak_event exists on the shared box (checked 2026-12-15; only the CPT names are recorded in plugins/_notes/living-springs-youtube-pco-recon-2026-12-15.md). A separate read of the live wp-admin is underway.
7. **Credentials on WP Engine:** OK to support (and prefer) wp-config constants for the PCO token instead of the database?

Naming (optional): keep the `pco-sync` slug for a clean upgrade, but rename the display name to **"ChurchWorks – Planning Center"** to match churchworks-sermons.

---

## Appendix: Planning Center facts used

| Fact | Status |
|---|---|
| Rate limit 100 req / 20 s per user; 75 / 20 s above offset 30,000; headers `X-PCO-API-Request-Rate-Limit/-Period/-Count`, `Retry-After` on 429; don't hard-code | Confirmed (Rate Limiting guide) |
| per_page max 100 (default 25) on Group, Event, EventInstance, Tag | Confirmed (reference) |
| `where[attr][gt|gte|lt|lte]` on date_time attributes | Confirmed (Dates & Times guide) |
| Group: no updated_at; queries only archive_status, name, visibility; includes enrollment, group_type, location; tag_ids via ?fields | Confirmed (Groups 2026-11-10); fields syntax UNCONFIRMED |
| Groups 2026-11-10 removed `listed`, `publicly_visible`; use `visibility` | Confirmed |
| `include=tags` on groups list | Not supported (not in Group includes) |
| Enrollment has `status`, `strategy`, limits | Confirmed |
| `/calendar/v2/event_instances` top-level; includes event, event_times, resource_bookings, tags; where created_at/ends_at/kind/starts_at/updated_at; order created_at/ends_at/starts_at/updated_at; filter `future` (and others) | Confirmed (Calendar 2026-06-22) |
| `/calendar/v2/events` filter `future`; where updated_at, visible_in_church_center; Event has registration_url | Confirmed (2022-07-07 and 2026-06-22) |
| Versioning by `X-PCO-API-Version: YYYY-MM-DD` header or per-app default; matched equal-or-less | Confirmed (Versioning guide) |
| Webhooks: POST only; `X-PCO-Webhooks-Authenticity` = HMAC-SHA256 of body with subscription authenticity_secret; non-200 retried up to 16 times; 410 deactivates; no rate limit on webhooks; one subscription per event name | Confirmed (Webhooks guide, webhooks/v2 reference) |
| Exact webhook event names for groups and calendar | UNCONFIRMED: list with `GET /webhooks/v2/available_events` using the token |
| Whether editing a parent Event bumps its instances' updated_at | UNCONFIRMED |
| `where[event][visible_in_church_center]` on event_instances | UNCONFIRMED |
