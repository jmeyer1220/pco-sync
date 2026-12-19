# pco-sync 2.0: OAuth 2.0 "Connect with Planning Center" (spec)

Status: **spec only.** No plugin code changed, nothing committed, pushed or deployed. Written 2026-12-18 against branch `feat/2.0` at `693d04d` (2.0.0-beta.1).
Planning Center facts were checked on 2026-12-18 against the official Authentication guide (api.planningcenteronline.com/docs/overview/authentication), the Webhooks guide, and the machine-readable references (`/webhooks/v2/open_api/2022-10-20`, `/current/v2/documentation`). Anything not confirmed there is marked **UNCONFIRMED**.

---

## 1. Goal and auth modes

**Goal.** A church admin clicks **Connect with Planning Center** on the Connection screen, signs in to their own Planning Center account, approves access, and lands back in wp-admin connected. Nobody at the church has to create a Personal Access Token or add Jonathan to their PCO account.

**Two modes, one client.**

| Mode | Setting `auth_mode` | Credential | Who uses it |
|---|---|---|---|
| **OAuth** (primary for new installs) | `oauth` | Access + refresh tokens issued to the ArtSpeak OAuth app, obtained through the broker | New 2.0 installs, churches that reconnect |
| **Personal Access Token** (kept) | `pat` | `app_id` + `app_secret` (Basic auth), from the option or the `PCO_SYNC_APP_ID` / `PCO_SYNC_SECRET` wp-config constants | Every existing install (harvest.church, Living Springs), sites that prefer it, staging copies |

Rules:
- **Missing `auth_mode` means `pat`.** The migration does not write `auth_mode`, so an upgraded site behaves exactly as before. `Settings::has_credentials()` keeps its current meaning in PAT mode.
- If `PCO_SYNC_APP_ID` or `PCO_SYNC_SECRET` is defined, the site is in PAT mode and the constants win, as today. The Connection screen says so.
- Switching modes never deletes the other mode's credentials. Switching back to PAT is a button.
- PCO's own guidance supports this: "You may not use a Personal Access Token if you are integrating with multiple churches—instead use OAuth." A plugin shared with many churches should default to OAuth.
- The plugin never contains the OAuth app's `client_secret`. It ships only the broker base URL.

---

## 2. Planning Center OAuth app setup (ArtSpeak's PCO org)

Jonathan already has an ArtSpeak PCO test org. Only an Organization Administrator of that org can create OAuth apps.

| Item | Value |
|---|---|
| App name | "ArtSpeak Planning Center Sync" (shown on the church's consent screen) |
| Type | **Confidential**, with **PKCE (S256)**. PCO recommends confidential + PKCE. |
| Redirect URI (single) | `https://<broker-host>/oauth/pco/callback` |
| Scopes requested | `groups calendar` (space-separated) |
| Scopes **not** requested | `people` and every other product |

**Why no `people` scope.** pco-sync only reads Groups and Calendar:
- Groups: `/groups/v2/groups` (with `include=enrollment,group_type` or `tags,enrollment`), `/groups/v2/groups/{id}/tags`, `/groups/v2/group_types`, `/groups/v2/tag_groups[/{id}/tags]`.
- Calendar: `/calendar/v2/event_instances`, `/calendar/v2/events`, `/calendar/v2/events/{id}/event_instances`, `/calendar/v2/events/{id}/tags`, `/calendar/v2/tag_groups[/{id}/tags]`.
- No file under `src/` calls `/people/v2`.

Org name and the connecting person's name come from the **Current API**, `GET /current/v2/me?include=organization`. PCO documents it as needing no scopes and imposing no permissions; it returns the person's first name, last name and email, and the organization's name, subdomain and time zone. So the consent screen asks only for Groups and Calendar.

**Open points to confirm in the ArtSpeak test org (read-only):**
- Whether the app must be reviewed or approved by PCO before churches outside ArtSpeak's org can authorize it (**UNCONFIRMED**).
- Whether requesting `calendar` when the church does not use Calendar causes a consent error (**UNCONFIRMED**). Fallback: request `groups calendar` only when "Import events" is on, otherwise `groups`; turning events on later would then need a reconnect.
- Whether the consenting user needs a minimum Groups/Calendar permission level for reads to succeed (**UNCONFIRMED**). The token acts as that user, and "permissions are dependent on the access of this user."

Token facts used below (confirmed):
- `access_token` expires after 2 hours (`expires_in: 7200`).
- `refresh_token` is honoured up to 90 days after its access token was issued. Each refresh returns a **new** `refresh_token`.
- Revocation: `POST /oauth/revoke`. Introspection: `POST /oauth/introspect`. Both need `client_id` + `client_secret`, so only the broker can call them.

---

## 3. ArtSpeak OAuth broker

### 3.1 Shape
- A tiny service on an ArtSpeak HTTPS host. Two equal options: **Vercel** (route handlers under `/oauth/pco/*`, Node runtime) or a **Cloudflare Worker**. Vercel is what Jonathan has available.
- **Stateless.** No database, KV or cache. Everything that must survive a redirect travels in a signed or encrypted value.
- Holds, as environment secrets only: `PCO_CLIENT_ID`, `PCO_CLIENT_SECRET`, `BROKER_STATE_KEY` (HMAC), `BROKER_SEAL_KEY` (AEAD, e.g. AES-256-GCM or XChaCha20-Poly1305). Never logged, never returned.
- Logs only: route, outcome, HTTP status, a hash of the site origin. Never codes, tokens, state contents or secrets.
- Sets `Cache-Control: no-store` and `Referrer-Policy: no-referrer` on every response.

### 3.2 Why a handoff code, and how it stays one-time without storage
Tokens must never appear in a browser URL (history, proxy and referer logs). After the PCO callback the broker redirects the browser back to WordPress with a **handoff code**, and WordPress redeems it **server-to-server**.

The handoff code is a **sealed blob**: the tokens plus metadata, encrypted with `BROKER_SEAL_KEY`. The broker does not need to store it.
- It is bound to the site's return URL and to a `handoff_verifier` that only the WordPress site knows (section 3.4). A copied code is useless without that verifier.
- It expires 120 seconds after issue.
- It is single-use in practice: WordPress records the blob's `jti` in a transient for 10 minutes and refuses a repeat. The blob also dies on expiry.
- Residual risk: someone who steals both the code and the verifier within 120 s could race WordPress. The verifier never leaves the server, so this needs server access.

### 3.3 Endpoints

| Endpoint | Caller | Purpose |
|---|---|---|| `GET /oauth/pco/start` | Browser (redirect from wp-admin) | Checks the signed start request, creates PKCE verifier + PCO `state`, redirects to PCO `/oauth/authorize`. |
| `GET /oauth/pco/callback` | Browser (redirect from PCO) | Checks `state`, exchanges the PCO `code` (+ PKCE verifier, client secret) at `/oauth/token`, reads `/current/v2/me?include=organization`, seals the handoff, redirects to the site's return URL. |
| `POST /oauth/pco/exchange` | WordPress server | Opens the handoff blob if the verifier and return URL match; returns tokens + org info as JSON. |
| `POST /oauth/pco/refresh` | WordPress server | Adds client credentials and forwards `grant_type=refresh_token` to PCO; returns the new token pair or PCO's error. |
| `POST /oauth/pco/revoke` | WordPress server | Forwards to `/oauth/revoke` (refresh token, with `token_type_hint=refresh_token`). Used by Disconnect. |

### 3.4 Flow, step by step

1. **Admin clicks Connect** (POST to `admin-post.php`, `manage_options`, nonce). WordPress:
   - creates `handoff_verifier` (32 random bytes) and a random `wp_nonce`, and stores both in a transient `pco_sync_oauth_pending_{user_id}` (10 min);
   - builds `return_url` = `admin_url('admin-post.php?action=pco_sync_oauth_return')`;
   - builds a start request: `v=1`, `return_url`, `site` = `home_url()`, `handoff_challenge` = `sha256(handoff_verifier)`, `wp_nonce`, `scopes`, `iat`;
   - redirects the browser to `GET {broker}/oauth/pco/start?req=<base64url(json)>`.

   **The start request is not HMAC-signed by WordPress.** A signature would need a shared secret, and the plugin must not hold a broker secret. So the broker treats `req` as untrusted input and validates every field. What binds the flow together is the `handoff_challenge`: the tokens can only be redeemed by whoever holds the matching `handoff_verifier`, which never leaves the WordPress server. The broker seals the PCO `state` itself in step 2.
2. **Broker `/start`** validates: `return_url` is HTTPS, its path is exactly `/wp-admin/admin-post.php`, its `action` is `pco_sync_oauth_return`, and its origin equals the origin of `site` (allowing for WordPress in a subdirectory). It rejects anything else. It then creates:
   - `code_verifier` (PKCE) and `code_challenge = S256(code_verifier)`;
   - `pco_state` = base64url(encrypt(`return_url`, `handoff_challenge`, `wp_nonce`, `code_verifier`, `iat`, `jti`)) with `BROKER_SEAL_KEY`. Encrypted, not just signed, because it carries the PKCE verifier through the browser.

   Redirect to `https://api.planningcenteronline.com/oauth/authorize?client_id=…&redirect_uri=<broker callback>&response_type=code&scope=groups%20calendar&state=<pco_state>&code_challenge=…&code_challenge_method=S256`.
3. **Church admin signs in and approves** on Planning Center. PCO redirects to the broker callback with `code` and `state` (or `error=access_denied`).
4. **Broker `/callback`**:
   - decrypts and checks `state` (AEAD tag, age ≤ 10 min);
   - POSTs `/oauth/token` with `grant_type=authorization_code`, `code`, `client_id`, `client_secret`, `redirect_uri`, `code_verifier`;
   - calls `/current/v2/me?include=organization` with the new access token;
   - seals `handoff` = encrypt({ `access_token`, `refresh_token`, `expires_in`, `created_at`, `scope`, `return_url`, `handoff_challenge`, `wp_nonce`, `org` {name, subdomain}, `person` {first_name, last_name}, `iat`, `jti` });
   - redirects (302) to `return_url&handoff=<blob>&nonce=<wp_nonce>`. On denial or error it redirects with `oauth_error=<code>` and no tokens.
5. **WordPress return** (`admin_post_pco_sync_oauth_return`): checks `manage_options`, loads the pending transient for this user, checks `wp_nonce` with `hash_equals`, and checks the `jti` has not been used. Then it POSTs server-to-server to `{broker}/oauth/pco/exchange` with `handoff`, `handoff_verifier`, `return_url`.
6. **Broker `/exchange`** opens the blob, checks expiry, checks `return_url` matches, checks `sha256(handoff_verifier)` equals the stored challenge, and returns the tokens and org info in the JSON body. WordPress stores them (section 4.3), deletes the pending transient, records the `jti`, and redirects to the Connection screen with a per-user notice. Nothing sensitive goes into the URL.

`state` is therefore: encrypted by the broker, bound to the return URL, carries the PKCE verifier and the WordPress nonce, and lives 10 minutes.

### 3.5 Abuse and phishing
- **Open redirect / token theft:** the return URL must be the site's own admin-post URL, but the broker cannot prove the person starting the flow owns that site. An attacker could start a flow with their own site as `return_url`, trick a church admin into approving, and receive that admin's handoff. The `handoff_verifier` does not stop this, because the attacker created it.
  - Mitigation in v1: `/start` shows no page of its own, but the **PCO consent screen names the ArtSpeak app**, and the WordPress side only redeems a handoff for a pending flow started by the same logged-in admin.
  - Stronger option (recommended if the plugin is distributed publicly): a **site registration handshake**. On first Connect, WordPress asks the broker for a challenge, the broker calls back `GET {site}/wp-json/pco-sync/v1/oauth/challenge` to confirm the site holds it, and the broker issues a per-site ID kept by WordPress. Start requests then carry that site ID. Costs one public REST route and a broker-side signing key; still stateless.
  - Decision for Jonathan (section 8).
- **Rate limiting:** rely on the host's platform limits (Vercel firewall / Cloudflare) per IP on `/start` and `/exchange`.
- **Broker downtime:** existing connections keep syncing until their access token expires (≤ 2 h), then fail safely (no cleanup on failed reads, as today) and show "Could not reach the ArtSpeak connection service" on Connection. PAT sites are unaffected.

### 3.6 Broker hosting notes
- Repo separate from the plugin (e.g. private `jmeyer1220/artspeak-pco-oauth-broker`), created only with Jonathan's go.
- Secrets set in the Vercel project environment, never in the repo.
- Custom domain such as `connect.artspeakcreative.com` is nicer on PCO's consent and logs, but a `*.vercel.app` URL works.
- A staging broker (separate PCO OAuth app or a second redirect URI) keeps test tokens away from production. PCO allows more than one redirect URI per app (**UNCONFIRMED**; otherwise use a second app in the same ArtSpeak org for testing).

---

## 4. WordPress plugin changes (pco-sync 2.0)

### 4.1 Files

**Add**

| File | Class | Job |
|---|---|---|
| `src/Auth/Provider.php` | `Auth\Provider` (interface) | `authorization_header(): ?string`, `mode(): string`, `is_connected(): bool`, `status(): array` (health, no secrets). |
| `src/Auth/PatProvider.php` | `Auth\PatProvider` | Today's Basic auth from `Settings::app_id()` / `app_secret()`. |
| `src/Auth/OAuthProvider.php` | `Auth\OAuthProvider` | `Authorization: Bearer <access token>`; refreshes ahead of expiry; handles 401 by one refresh + retry. |
| `src/Auth/TokenStore.php` | `Auth\TokenStore` | Reads/writes option `pco_sync_oauth` (encrypted), site binding, health flags. |
| `src/Auth/Crypto.php` | `Auth\Crypto` | AEAD with a key derived from `wp_salt('auth')`; libsodium if present, else OpenSSL `aes-256-gcm`. |
| `src/Auth/RefreshLock.php` | `Auth\RefreshLock` | Mutex around refresh (section 4.4). |
| `src/Auth/BrokerClient.php` | `Auth\BrokerClient` | Server-to-server calls to `/exchange`, `/refresh`, `/revoke`; broker URL from constant `PCO_SYNC_OAUTH_BROKER` or a filter, default compiled in. |
| `src/Auth/ConnectController.php` | `Auth\ConnectController` | `admin_post_pco_sync_oauth_connect`, `…_return`, `…_disconnect`, `…_use_pat`, `…_claim_site`. |

**Modify**

| File | Change |
|---|---|
| `src/Api/Client.php` | Takes an `Auth\Provider` instead of reading Basic auth directly. `auth_header()` delegates to the provider. On HTTP 401 in OAuth mode, ask the provider to refresh once and retry once. Paging, rate-limit and version-pin code unchanged. Existing constructor keeps working: if no provider is passed, it builds `PatProvider` (keeps current tests valid). |
| `src/Settings.php` | New key `auth_mode` (`pat` default when missing). `has_credentials()` returns true in OAuth mode when `TokenStore` holds a refresh token and the connection is not `revoked`. Add `auth_mode()`. `from_constants()` unchanged. |
| `src/Plugin.php` | Builds the provider from `auth_mode` and passes it to `Client`. `sync_now()` and the Overview "not connected" check use the new `has_credentials()`. |
| `src/Admin/App.php` | New ops in `OPS`: `oauth_disconnect`, `use_pat`, `claim_site`, `pause_here` is not needed. `test_connection()` wording depends on mode ("Planning Center refused the connection. Reconnect." vs today's PAT text). Connect/return/disconnect go through `ConnectController`. |
| `src/Admin/Screens.php` | Connection screen states (section 4.6); Overview connection notice text per mode. |
| `src/Admin/Forms.php` | `connection()` keeps PAT and webhook fields; saving PAT fields while in OAuth mode does not switch modes. |
| `src/Sync/Runner.php`, `src/Sync/Importer.php` | Only the message when not connected, if it names "credentials". Their `has_credentials()` gate keeps working through Settings. |
| `src/Cli/Command.php` | `wp pco status` shows auth mode and connection health (no tokens). Optional `wp pco connection`. |
| `pco-sync.php` | Version bump (e.g. 2.0.0-beta.2). No new hooks in the facade unless needed. |
| `tests/` | Unit tests for providers, token store, lock, binding; scratch tests with a mock broker (extend `tests/scratch/mock-pco.php` or add `mock-broker.php`). |
| `NOTES.md`, `README` if present | Record the design and option layout. |
**Untouched:** `src/Migration.php` (no `auth_mode` written, so upgrades stay PAT), `src/Webhook/Controller.php` (webhook signing is independent of API auth), `src/Sync/Schedule.php`, `Sync/State.php`, mappers, filters, upserter, cleanup, tags, presets, `vendor/artspeak-admin-ui/` (kit stays unmodified; the collapsible PAT block uses native `<details>`, which Screens already uses).

### 4.2 Mode selection
```
auth_mode():
  if PCO_SYNC_APP_ID or PCO_SYNC_SECRET defined -> 'pat'
  return raw['auth_mode'] === 'oauth' ? 'oauth' : 'pat'
```
Connecting through OAuth sets `auth_mode = 'oauth'`. "Use a Personal Access Token instead" sets `auth_mode = 'pat'` and leaves the OAuth tokens stored but unused until Disconnect removes them.

### 4.3 Token storage

New option **`pco_sync_oauth`**, `autoload = no`, separate from `planning_center_settings` so the 1.x sanitizer and settings saves never touch tokens.

| Key | Content |
|---|---|
| `v` | 1 |
| `enc` | Encrypted JSON: `access_token`, `refresh_token`, `expires_at`, `scope` |
| `org_name`, `org_subdomain` | From `/current/v2/me?include=organization` (not secret) |
| `connected_by` | First + last name of the PCO user who approved (not secret; helps "who connected this") |
| `connected_at`, `refreshed_at` | ISO times |
| `bound_home` | `home_url()` at connect time, normalized (lowercase host, no trailing slash) |
| `bound_fingerprint` | Random 32-byte value written at connect time, also stored in its own option `pco_sync_oauth_fp` (section 5.1) |
| `status` | `ok`, `needs_reconnect`, `revoked`, `paused_clone`, `broker_unreachable` |
| `last_error` | Short code + time, never a token or response body |
| `prev_refresh_enc` | Previous refresh token, kept encrypted for a short grace window only to diagnose a lost write (optional; never used automatically) |

Encryption: the tokens are encrypted at rest with a key derived from the site's WordPress salts. This protects database dumps and backups that do not include `wp-config.php`. If the salts change, the tokens cannot be read and the screen asks to reconnect. Tokens are never written to logs, run reports, Action Scheduler arguments, notices or HTML.

### 4.4 Refresh: timing and the lock

PCO rotates the refresh token on every refresh. If two processes refresh with the same refresh token at the same time, one wins and the other may invalidate the connection. Concurrent callers are real: webhook-queued delta runs, the hourly quick sync, the daily full sync, the 1.x per-item jobs, CLI, Test connection and Preview can overlap. The run lock `pco_sync_lock` does not cover the legacy engine or admin actions, so refresh gets **its own lock**.

- **When:** before a request if `expires_at - now < 300 s`; also once after a 401.
- **Lock:** option `pco_sync_token_lock`, same pattern as `State::acquire_lock()` (`add_option` is atomic on the unique option name), TTL 60 s for a crashed process.
- **Sequence:**
  1. Read tokens. If fresh, use them.
  2. Try to acquire the lock.
  3. If acquired: **re-read** the option (another process may have refreshed while we waited), refresh only if still needed, call the broker, **write the new pair immediately** (before any API call uses it), release the lock.
  4. If not acquired: wait briefly (e.g. up to 10 s, polling the option) for the other process to finish, then re-read. If still stale, fail this request with a retryable error; the next run tries again.
- **Lost response:** if the broker call times out after PCO rotated the token, the new token is lost and the old one no longer works. Next refresh fails with `invalid_grant`; the store sets `needs_reconnect`. Keep the broker and HTTP timeouts short but generous (e.g. 20 s) and never retry a refresh automatically with the same refresh token after a timeout; first re-read the store in case the write did land.
- `invalid_grant` (expired after 90 days, revoked, user deactivated) sets `needs_reconnect`. Temporary failures (5xx, network) set `broker_unreachable` and leave tokens alone.
- The legacy engine queues one job per item, so many jobs may check the token; only the first one near expiry refreshes.

### 4.5 Keeping the refresh token alive
The refresh token lasts 90 days from the issue of its access token. Any sync refreshes it at least every 2 hours of activity, so a site with webhooks or the schedule on stays connected. A site with sync off and no manual runs for 90 days will need to reconnect; the Connection screen says so. Optional: a weekly Action Scheduler "keep-alive" refresh when connected but idle. Recommendation: include it, it is cheap and avoids surprise reconnects.

### 4.6 Connection screen

Kit pieces only (`Section`, `FieldGroup`, `Button`, `.asp-pill`, `.asp-finding`, `.asp-rule`) plus native `<details>` and `<dialog>`. No plugin CSS or JS. Load `modern-web-guidance` before building it.

TOC: `connection` → Account, Webhook, Advanced.

**Disconnected (OAuth offered)**
- Section **Planning Center account**: "Connect with Planning Center" (primary button, POST form). One line: "Sign in with your church's Planning Center account and approve access to Groups and Calendar."
- `<details>` **Advanced: use a Personal Access Token**: the current Application ID / Secret fields and Save.
- If PAT credentials are already saved: show "Connected with a Personal Access Token" (below) with the OAuth button offered as "Switch to Connect with Planning Center".

**Connected (OAuth)**
- Rows: Organization (name, subdomain), Connected by (PCO person's name), Connected on, Scopes granted (`groups`, `calendar`), Access renews automatically (last refresh time), Health pill: `ok`, `needs reconnect`, `paused (copied site)`, `connection service unreachable`.
- Actions: **Test connection**, **Reconnect** (starts the flow again; replaces tokens only after success), **Disconnect** (danger dialog: revokes through the broker, deletes `pco_sync_oauth`, leaves imported posts alone).
- `<details>` **Advanced: use a Personal Access Token** stays available.

**Connected (PAT)**: today's screen, plus the OAuth button above it.

**Needs reconnect**: finding "Planning Center access has expired or was removed. Reconnect to resume syncing." with **Reconnect**. Scheduled runs log status `error` with that message and change nothing.

**Paused (copied site)**: section 5.1.

Webhook section stays as it is (URL + authenticity secret), with the note in section 5.3.

Notices stay per user in a transient, never in the URL, as the 2.0 screens already do.

### 4.7 Standalone requirement
- The plugin works with no other ArtSpeak plugin installed (as today).
- It depends on the broker being reachable for connect, refresh and revoke. PAT mode has no such dependency, which is one reason to keep it.
- No broker secret in the plugin or its zip.

---
## 5. Critical edge cases

### 5.1 Staging sites and clones
**The risk.** Copying live to staging (WP Engine "copy environment", backup restore, migration plugin) copies `pco_sync_oauth`, including the refresh token. Staging and live now hold the same rotating refresh token. The first refresh on staging gets a new refresh token and can retire the one live holds, so live stops syncing. Staging also writes to the same PCO account's webhooks view if it manages subscriptions.

**Guardrail: bind the connection to the site and pause on mismatch.**
1. At connect, store `bound_home` and a random `bound_fingerprint`; write the same fingerprint to a second option `pco_sync_oauth_fp`.
2. Before any refresh, OAuth mode checks:
   - `home_url()` (normalized) equals `bound_home`, **and**
   - `wp_get_environment_type()` is `production` (or the admin has explicitly allowed this copy), **and**
   - the fingerprint matches.
3. On mismatch the plugin sets `status = paused_clone`, **does not call the broker**, does not refresh, and does not use the stored access token for scheduled runs. Sync runs log "Skipped: this Planning Center connection belongs to <bound_home>." Connection shows: "This site is a copy of <bound_home>. Planning Center sync is paused here so it cannot disconnect the live site." with two choices:
   - **Connect this site separately**: starts a new OAuth flow for this copy, which issues its own token pair (whether a second grant for the same user and app leaves the first grant valid is **UNCONFIRMED**; test in the ArtSpeak org). Until confirmed, suggest PAT for staging.
   - **This is the live site (it moved)**: shown only to admins, behind a dialog. Rebinds `bound_home` to the current `home_url()` without refreshing first. Use after a domain change.
4. Search-replace caveat: many clone tools replace the live URL with the staging URL across the database, which would also rewrite `bound_home`. That is why the environment type check is included, and why the fingerprint exists: a clone keeps both fingerprints equal, so it does not detect copies by itself, but it detects a token option restored from a different install's backup when the fp option was not restored with it. The reliable extra signal is `wp_get_environment_type()`; on WP Engine, confirm what it returns on staging (**UNCONFIRMED**). Optional constant `PCO_SYNC_OAUTH_PAUSE` in a staging `wp-config.php` forces the pause.
5. PAT mode is not affected: a PAT does not rotate, so a cloned PAT keeps working on both copies. Cloned staging on PAT can still import, which is harmless for reads.

Also: staging should not receive live webhooks. If webhook subscriptions point at the live URL, staging gets none; if someone points them at staging, live misses them. Note this in rollout docs.

### 5.2 Expiry, revocation, staff changes
- **90 days without a refresh:** refresh fails, `needs_reconnect`, admin notice on the plugin screens, keep-alive avoids it (4.5).
- **Church admin revokes the app** in their PCO account, or the token is deleted: same path.
- **Connecting staff member leaves or is deactivated:** the token acts as that user; PCO says permissions change with the user's access, and a deactivated account should stop working (**exact behaviour UNCONFIRMED**). Result: 401/403 or `invalid_grant`; the screen names who connected ("Connected by …") so the church knows who to replace, and **Reconnect** lets another admin connect with their own account.
- **Permission too low:** reads return 403. Test connection reports "Planning Center refused access to Groups (HTTP 403)" without bodies, as today.
- **Scope missing** (church unticked something, if PCO allows): 403 on that app; the health row shows which app failed.
- **Disconnect:** revoke the refresh token through the broker (which also invalidates its access token), then delete local tokens. If the broker is unreachable, still delete locally and tell the admin they can also remove the app in Planning Center.

### 5.3 Webhooks
- Webhook deliveries are authenticated by the subscription's `authenticity_secret` (HMAC of the body), not by the API credential. So OAuth vs PAT does not change how `Webhook\Controller` verifies deliveries.
- Subscriptions **can** be managed through the API: `GET/POST /webhooks/v2/webhook_subscriptions`, `PATCH/DELETE …/{id}`, `POST …/{id}/rotate_secret`, and `GET /webhooks/v2/available_events`. The list returns only subscriptions the caller created. Webhook subscriptions belong to the user account that created them, and only return data that user can see.
- Scope: the Authentication guide says "Accessing Webhooks endpoints do not require an OAuth scope", while the Webhooks OpenAPI lists a `webhooks` OAuth scope. **CONFIRMED 2026-12-19** on live `lifeatlsc.com`: `/oauth/authorize` rejects `scope=groups calendar webhooks` (HTTP 401, "The requested scope is invalid, unknown, or malformed"). The plugin requests `groups calendar` only (2.0.0-beta.4); Webhooks v2 works with that token.
- PCO sends failure notification emails only for subscriptions the user created themself, not for ones an OAuth application created on the user's behalf. That matters if the plugin ever creates subscriptions automatically.
- **Proposal for 2.0 OAuth:** keep webhook setup manual, as today (church adds the URL in Planning Center Webhooks and pastes the authenticity secret). Automatic subscription management is a later, separate feature, and it needs care when switching from PAT to OAuth: subscriptions made by the PAT's user are not visible to a different OAuth user, so old subscriptions would keep delivering but could not be managed by the new connection.
- Existing harvest.church webhooks keep working after an upgrade, because verification does not depend on the API auth mode.

### 5.4 Other
- **Return URL blocked by HTTP auth:** staging sites behind WP Engine password protection or similar still work, because the browser returning from PCO carries the admin's existing wp-admin session; if the host blocks the redirect, the admin signs in and the handoff may expire (120 s). Show "The connection took too long. Click Connect again."
- **Multisite:** out of scope (2.0 lists multi-site as not built).
- **Clock skew:** use PCO's `created_at` + `expires_in` for `expires_at`, with the 300 s margin.
- **Plugin downgrade to 1.x:** 1.x only knows PAT; an OAuth-only site would show missing credentials. Note in release docs.

---

## 6. Test plan (no live church data)
- Unit: mode selection (missing key = PAT, constants force PAT), token encryption round trip and salt change, refresh lock contention, binding checks (host change, environment type, constant pause), handoff `jti` replay.
- Scratch WordPress with a mock PCO and a mock broker: full connect flow, denial, expired handoff, refresh rotation stored before use, two overlapping refreshes (only one broker call), `invalid_grant` → needs reconnect, broker down → safe failure and no cleanup, disconnect.
- Screens: Connection in each state, screenshots with `tests/screens/shoot.sh`.
- Real check, read-only, in the ArtSpeak PCO test org on a staging WordPress site, only with Jonathan's go: connect, Test connection, one Preview changes run, refresh after 2 h or forced, disconnect/revoke, and the second-grant question from 5.1.

---

## 7. Implementation phases and effort

| Phase | Work | Points |
|---|---|---|
| O0 | PCO OAuth app in the ArtSpeak org; confirm open points in section 2 and 5 (approval, calendar scope, second grant, environment type, webhooks scope). Read-only. | 0.50 |
| O1 | Broker: start, callback, exchange, refresh, revoke; sealing, PKCE, validation, no-store headers, tests; deploy to a preview URL (deploy needs Jonathan's go) | 2.50 |
| O2 | Plugin auth layer: Provider interface, PAT + OAuth providers, TokenStore, Crypto, RefreshLock, BrokerClient; Client wiring; Settings mode | 3.00 |
| O3 | Connect flow: ConnectController, start request, return handling, exchange, disconnect/revoke, switch to PAT | 1.50 |
| O4 | Connection screen states, Overview notices, CLI status | 1.50 |
| O5 | Clone/staging guardrail and rebind dialog; keep-alive refresh | 1.00 |
| O6 | Tests (unit, scratch with mock broker), screenshots, NOTES, rollout notes for harvest.church and Living Springs | 2.00 |
| | **Total** | **12.00** |

Optional later: site registration handshake (3.5) about 1.50; automatic webhook subscriptions about 2.00.

---

## 8. Decisions for Jonathan
1. **Broker host and domain:** Vercel (available) or Cloudflare Worker; `*.vercel.app` or an ArtSpeak subdomain such as `connect.artspeakcreative.com`.
2. **Keep PAT as Advanced/fallback:** recommended yes, for existing installs, staging copies and broker outages.
3. **Staging guardrail:** pause OAuth refresh on any copy whose URL or environment is not the one that connected; staging uses its own connection or PAT. Confirm.
4. **Public distribution:** add the site registration handshake to stop a third party starting a flow that returns tokens to their own site? Needed before sharing the plugin widely; optional while only ArtSpeak installs it.
5. **Scopes:** `groups calendar` always, or `groups` only while events are off (depends on the consent check in section 2).
6. **Broker repo:** create a private repo under jmeyer1220 when building starts (needs your go).
