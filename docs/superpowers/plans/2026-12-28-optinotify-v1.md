# OptiNotify v1.0 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build OptiNotify v1.0, a free, GPL-2.0 WordPress + WooCommerce web push notification plugin powered by FCM HTTP v1 with local JS bundling, chained background Action Scheduler dispatch at 10k+ scale, 7-day HPOS-safe attribution, and GitHub Actions release updates.

**Architecture:** Strict OOP PHP 8.0+ (`OptiNotify\` namespace) with WordPress-native admin pages, Action Scheduler chained cursor batching paired with `curl_multi_*` HTTP concurrency, an isolated `/optinotify-sw.js` rewrite router with dynamic per-site config injection, and an `esbuild` pipeline compiling modular Firebase App + Messaging into self-contained `assets/js/optinotify-client.js` and `assets/sw/optinotify-sw.js`.

**Tech Stack:** PHP 8.0+ (Lerd PHP 8.5 container), WordPress 6.2+, WooCommerce (HPOS), Action Scheduler, Firebase Modular Web SDK + `esbuild` (Node 26), PHPUnit, WPCS 3.3+, Plugin Update Checker v5, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-12-28-optinotify-v1-design.md`

## Global Constraints

- License: GPL-2.0-or-later; Author: Noor Nabiul Alam Siddiqui; Repo: `https://github.com/noor-siddiqui/OptiNotify`.
- PHP 8.0+ (validated on Lerd PHP 8.5), WordPress 6.2+, WooCommerce HPOS-compatible (`$order->get_meta()` / `$order->update_meta_data()`), WPCS 3.3+ with 0 errors.
- Namespace: `OptiNotify\`; prefix: `optinotify_` (hooks, options, DB tables, shortcodes); text domain: `optinotify`.
- Transport: FCM HTTP v1 (`POST https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`), OAuth 2.0 RS256 JWT bearer token cached 3000s in transient `optinotify_fcm_oauth_token`.
- Security: `manage_options` on all admin endpoints; never store raw Service Account JSON or raw device tokens in plaintext/autoloaded options/Git; no runtime `gstatic.com` CDN scripts.
- Distribution: `.github/workflows/release.yml` builds `optinotify.zip` on `v*` tags (`composer install --no-dev` + `npm ci && npm run build`); PUC v5 uses `enableReleaseAssets()`; `main` excludes `vendor/` and compiled JS/SW artifacts.
- Tooling note: Run PHP/Composer/PHPUnit/PHPCS via the Lerd MCP `exec` tool (with `cwd: "wp-content/plugins/optinotify"`) or Lerd container; run Node/npm via Lerd's Node 26 environment.

## Review Focus

1. **Salt rotation / corrupt ciphertext (`OptiNotify\Crypto`):** When WP salts rotate or ciphertext is tampered/corrupted, `Crypto::decrypt()` must return `WP_Error` (never throw an uncaught `SodiumException`) and `Crypto::get_service_account()` must surface an error cleanly without fatalling page loads. *(Pinned in Task 2)*
2. **Stale cached-page nonce & Cloudflare IP spoofing (`OptiNotify\REST_API`):** `GET /session` must return a fresh nonce with `Cache-Control: no-store` while enforcing Origin host match; and `CF-Connecting-IP` must be ignored by rate limiting unless "Behind Cloudflare" is explicitly enabled. *(Pinned in Task 6)*
3. **Pause → Resume & mid-send signups (`OptiNotify\Queue`):** Pausing a campaign mid-send, adding new subscribers, and resuming must continue strictly at `id > last_subscriber_id AND id <= max_subscriber_id`, never double-sending or drifting past the snapshot. *(Pinned in Task 5)*
4. **Variable product restock burst & Sale + Price Drop double-send (`OptiNotify\Triggers`):** Restocking multiple variations or activating a sale price must emit at most ONE parent-product campaign; Sale Price Started suppresses Price Drop on the same save. *(Pinned in Task 8)*
5. **Async payment gateway webhook without browser cookie (`OptiNotify\Analytics`):** When checkout captures `optinotify_attr` into `_optinotify_attr_pending` and payment completes later via a cookieless webhook, attribution must credit the campaign once on paid status and reject tampered HMAC signatures. *(Pinned in Task 9)*

---

### Task 1: Plugin Bootstrap, Tooling, Test Harness & Activation Schema

**Files:**
- Create: `optinotify.php`
- Create: `composer.json`
- Create: `phpcs.xml.dist`
- Create: `package.json`
- Create: `phpunit.xml.dist`
- Create: `.gitignore`
- Create: `includes/class-plugin.php`
- Create: `includes/class-activator.php`
- Create: `uninstall.php`
- Test: `tests/bootstrap.php`
- Test: `tests/test-activator.php`

**Interfaces:**
- Consumes: WordPress core (`register_activation_hook`, `dbDelta`, `get_option`, `update_option`).
- Produces:
  - Constants: `OPTINOTIFY_VERSION` (`'1.0.0'`), `OPTINOTIFY_FILE`, `OPTINOTIFY_DIR`, `OPTINOTIFY_URL`, `OPTINOTIFY_DB_VERSION` (`'1.0.0'`).
  - `OptiNotify\Plugin::instance(): self`
  - `OptiNotify\Activator::activate(): void`
  - `OptiNotify\Activator::get_schema_sql( string $prefix, string $charset_collate ): array`

- [ ] **Step 1: Write the failing test**

Create `tests/bootstrap.php` (lightweight WP function/constant stubs for unit testing without requiring a full WP test suite install, plus autoloader) and `tests/test-activator.php`:
```php
public function test_schema_sql_defines_three_tables_with_required_indexes(): void {
    $sql = \OptiNotify\Activator::get_schema_sql( 'wp_', 'DEFAULT CHARSET=utf8mb4' );
    $this->assertCount( 3, $sql );
    $this->assertStringContainsString( 'CREATE TABLE wp_optinotify_subscribers', $sql[0] );
    $this->assertStringContainsString( 'UNIQUE KEY token_hash (token_hash)', $sql[0] );
    $this->assertStringContainsString( 'CREATE TABLE wp_optinotify_campaigns', $sql[1] );
    $this->assertStringContainsString( 'KEY status_scheduled (status, scheduled_at)', $sql[1] );
    $this->assertStringContainsString( 'CREATE TABLE wp_optinotify_events', $sql[2] );
    $this->assertStringContainsString( 'KEY campaign_event (campaign_id, event_type)', $sql[2] );
}

public function test_uninstall_retains_data_by_default(): void {
    // Assert default optinotify_delete_on_uninstall is false and uninstall exits without dropping tables.
}
```

- [ ] **Step 2: Run test to verify it fails**

Run via Lerd `exec`: `composer install` then `vendor/bin/phpunit tests/test-activator.php`
Expected: FAIL (`Class "OptiNotify\Activator" not found`)

- [ ] **Step 3: Implement bootstrap, configs, `Plugin`, `Activator`, and `uninstall.php`**

- `composer.json`: require `woocommerce/action-scheduler` (`^3.8`) and `yahnis-elsts/plugin-update-checker` (`^5.4`); require-dev `phpunit/phpunit` (`^10.5`), `wp-coding-standards/wpcs` (`^3.3`), `dealerdirect/phpcodesniffer-composer-installer` (`^1.2`), `squizlabs/php_codesniffer` (`^3.13`); scripts `phpcs`, `phpcbf`, `check`, `test`.
- `package.json`: devDependencies `esbuild` (`^0.24`), dependencies `firebase` (`^11.0`); script `build` compiling `assets/src/client.js` → `assets/js/optinotify-client.js` and `assets/src/sw.js` → `assets/sw/optinotify-sw.js` (bundle, minify, format iife/esm as appropriate, no external CDN imports).
- `.gitignore`: ignore `vendor/`, `node_modules/`, `assets/js/optinotify-client.js`, `assets/sw/optinotify-sw.js`, `phpcs_report.txt`.
- `phpcs.xml.dist`: WordPress-Core, WordPress-Docs, WordPress-Extra; text_domain `optinotify`; PHP 8.0+; exclude `vendor/`, `node_modules/`, `assets/`, `tests/`.
- `optinotify.php`: Plugin header (`GPL-2.0-or-later`), constants, custom `spl_autoload_register` mapping `OptiNotify\` (`includes/class-*.php`, `admin/class-*.php`, `public/class-*.php`), load Action Scheduler only if `! class_exists( 'ActionScheduler' )`, init PUC v5 with `getVcsApi()->enableReleaseAssets()` for `https://github.com/noor-siddiqui/OptiNotify`, activation hook → `Activator::activate()`, `plugins_loaded` → `Plugin::instance()->init()`.
- `includes/class-activator.php`: Exact `dbDelta`-compatible DDL from Spec Section 5.3, set `optinotify_db_version`, default `optinotify_settings` (non-overwriting), flush rewrite rules.
- `uninstall.php`: Guard `WP_UNINSTALL_PLUGIN`; only drop the 3 tables, delete `optinotify_*` options/transients, and unschedule Action Scheduler hooks when `get_option( 'optinotify_delete_on_uninstall', false )` is truthy.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-activator.php` and `composer check`
Expected: PASS (0 PHPUnit failures, 0 PHPCS errors)

- [ ] **Step 5: Commit**

```bash
git add -A && git commit -m "feat: scaffold OptiNotify bootstrap, schema activator, and test harness"
```

---

### Task 2: Cryptography, Hybrid Credentials & Token Hashing (`OptiNotify\Crypto`)

**Files:**
- Create: `includes/class-crypto.php`
- Test: `tests/test-crypto.php`

**Interfaces:**
- Consumes: WP constants (`AUTH_KEY`, `SECURE_AUTH_KEY`, optional `OPTINOTIFY_ENCRYPTION_KEY`, `OPTINOTIFY_FCM_JSON_PATH`, `OPTINOTIFY_FCM_JSON_BASE64`), `get_option` / `update_option`.
- Produces:
  - `OptiNotify\Crypto::encrypt( string $plaintext ): string|\WP_Error`
  - `OptiNotify\Crypto::decrypt( string $ciphertext ): string|\WP_Error`
  - `OptiNotify\Crypto::hash_token( string $token ): string`
  - `OptiNotify\Crypto::sign_event( int $campaign_id, int $subscriber_id ): string`
  - `OptiNotify\Crypto::verify_event( int $campaign_id, int $subscriber_id, string $sig ): bool`
  - `OptiNotify\Crypto::get_service_account(): array|\WP_Error`
  - `OptiNotify\Crypto::save_service_account( string $raw_json ): true|\WP_Error`
  - `OptiNotify\Crypto::get_credential_source(): string` (`'constant_path'|'constant_base64'|'database'|'none'`)

- [ ] **Step 1: Write the failing tests (including Review Focus #1)**

In `tests/test-crypto.php`:
- `test_encrypt_decrypt_roundtrip_sodium_and_openssl_fallback`: verifies `v1:sodium:` prefix and roundtrip equality, plus OpenSSL `v1:openssl:` decrypt path.
- `test_decrypt_returns_wp_error_on_corrupt_ciphertext_or_salt_rotation` *(Review Focus #1)*: corrupts ciphertext and mutates key; asserts `is_wp_error( $result )` and no uncaught exception.
- `test_token_hash_is_64_char_sha256`: asserts `strlen === 64` and matches `hash( 'sha256', $token )`.
- `test_hmac_sign_and_verify_rejects_tampered_values`: asserts valid sig passes and altered `campaign_id`, `subscriber_id`, or `sig` returns `false`.
- `test_service_account_resolution_precedence`: verifies `OPTINOTIFY_FCM_JSON_PATH` > `OPTINOTIFY_FCM_JSON_BASE64` > encrypted DB option (`autoload = false`).

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-crypto.php`
Expected: FAIL (`Class "OptiNotify\Crypto" not found`)

- [ ] **Step 3: Implement `OptiNotify\Crypto` in `includes/class-crypto.php`**

- Derive separate 32-byte HKDF keys (`info = 'optinotify-enc-v1'` and `'optinotify-hmac-v1'`) from `OPTINOTIFY_ENCRYPTION_KEY` if defined else `AUTH_KEY . SECURE_AUTH_KEY`.
- `encrypt()` uses `sodium_crypto_secretbox` when available (`v1:sodium:` + base64 of `nonce . cipher`), else `openssl_encrypt` `aes-256-gcm` (`v1:openssl:` + base64 of `iv . tag . cipher`).
- `decrypt()` inspects prefix, catches `\Throwable`, returns `new \WP_Error( 'optinotify_decrypt_failed', ... )` on any failure.
- `save_service_account()` validates JSON contains `project_id`, `client_email`, `private_key`, encrypts, and stores in `optinotify_fcm_credentials` with `$autoload = false`.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-crypto.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-crypto.php tests/test-crypto.php && git commit -m "feat: add Crypto hybrid credential storage, encryption, and HMAC helpers"
```

---

### Task 3: FCM HTTP v1 OAuth 2.0 & Concurrent Batch Transport (`OptiNotify\FCM_V1`)

**Files:**
- Create: `includes/class-fcm-v1.php`
- Test: `tests/test-fcm-v1.php`

**Interfaces:**
- Consumes: `OptiNotify\Crypto::get_service_account()`.
- Produces:
  - `OptiNotify\FCM_V1::get_access_token( bool $force_refresh = false ): string|\WP_Error`
  - `OptiNotify\FCM_V1::clear_token_cache(): void`
  - `OptiNotify\FCM_V1::build_payload( string $token, array $message_data ): array`
  - `OptiNotify\FCM_V1::classify_response( int $http_code, string $body ): array` (`['status' => 'sent'|'stale'|'retryable'|'failed', 'error_code' => string]`)
  - `OptiNotify\FCM_V1::send_single( string $token, array $message_data ): array`
  - `OptiNotify\FCM_V1::send_batch( array $items, int $concurrency = 20 ): array` (each item: `['subscriber_id' => int, 'token' => string, 'message_data' => array]`; returns keyed results by `subscriber_id`)

- [ ] **Step 1: Write the failing tests**

In `tests/test-fcm-v1.php`:
- `test_build_payload_matches_spec_section_5_4_contract`: verifies `message.token`, `message.notification.{title,body,image}`, `message.data.{campaign_id,subscriber_id,target_url,event_sig}`, `message.webpush.{headers.Urgency,notification,fcm_options.link}`, and test-push flag `data.is_test = '1'` omitting `campaign_id`/`event_sig`.
- `test_classify_response_maps_http_and_fcm_error_codes`: tests `200` → `sent`, `404` (`UNREGISTERED`) → `stale`, `400` (`INVALID_ARGUMENT`) → `stale`, `429` → `retryable`, `503` → `retryable`, `403` → `failed`.
- `test_oauth_jwt_exchange_and_3000s_transient_cache`: generates an ephemeral RSA key via `openssl_pkey_new()`, mocks HTTP response, verifies RS256 JWT header/claims (`scope = https://www.googleapis.com/auth/firebase.messaging`) and 3000s transient caching.
- `test_send_batch_returns_classified_results_for_all_subscribers`: mocks transport callback, verifies all items returned keyed by `subscriber_id`.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-fcm-v1.php`
Expected: FAIL (`Class "OptiNotify\FCM_V1" not found`)

- [ ] **Step 3: Implement `OptiNotify\FCM_V1` in `includes/class-fcm-v1.php`**

- Implement RS256 JWT signing with `openssl_sign( $input, $sig, $private_key, OPENSSL_ALGO_SHA256 )` and base64url encoding.
- Cache token in `set_transient( 'optinotify_fcm_oauth_token', $token, 3000 )`.
- `send_batch()` mints/fetches the bearer token once, then executes up to `$concurrency` (default 20) parallel HTTP POSTs via `curl_multi_*` against `https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`, falling back to `wp_remote_post()` when `curl_multi_init` is unavailable. Support an injectable HTTP runner for deterministic unit tests.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-fcm-v1.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-fcm-v1.php tests/test-fcm-v1.php && git commit -m "feat: add FCM_V1 OAuth2 JWT auth and curl_multi batch sender"
```

---

### Task 4: Service Worker & Optional iOS PWA Manifest Router (`OptiNotify\SW_Router`)

**Files:**
- Create: `includes/class-sw-router.php`
- Test: `tests/test-sw-router.php`

**Interfaces:**
- Consumes: `get_option( 'optinotify_settings' )`, `assets/sw/optinotify-sw.js`.
- Produces:
  - `OptiNotify\SW_Router::init(): void`
  - `OptiNotify\SW_Router::register_rewrites(): void`
  - `OptiNotify\SW_Router::get_sw_url(): string`
  - `OptiNotify\SW_Router::get_sw_scope(): string`
  - `OptiNotify\SW_Router::build_sw_response_body( string $compiled_sw_js, array $settings ): string`
  - `OptiNotify\SW_Router::build_manifest_payload( array $settings ): array`

- [ ] **Step 1: Write the failing tests**

In `tests/test-sw-router.php`:
- `test_build_sw_response_body_prepends_firebase_config_json`: verifies `self.OPTINOTIFY_CONFIG = { ... };` is prepended with `apiKey`, `projectId`, `messagingSenderId`, `appId`, `eventUrl` and excludes any private credentials.
- `test_build_manifest_payload_sets_standalone_display`: asserts `display === 'standalone'`, `start_url`, `name`, `short_name`, and `icons` array.
- `test_sw_url_supports_subdirectory_and_plain_permalinks`: verifies `/optinotify-sw.js` with pretty permalinks and `?optinotify_sw=1` fallback when permalink structure is empty.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-sw-router.php`
Expected: FAIL (`Class "OptiNotify\SW_Router" not found`)

- [ ] **Step 3: Implement `OptiNotify\SW_Router` in `includes/class-sw-router.php`**

- Register rewrite rules `^optinotify-sw\.js$` → `index.php?optinotify_sw=1` and `^optinotify-manifest\.json$` → `index.php?optinotify_manifest=1`, plus query vars.
- On `template_redirect`, serve `/optinotify-sw.js` with headers `Content-Type: application/javascript; charset=utf-8`, `Service-Worker-Allowed: <scope>`, `Cache-Control: no-store, no-cache, must-revalidate` and exit.
- When `enable_manifest` setting is true, serve `/optinotify-manifest.json` with `Content-Type: application/manifest+json; charset=utf-8` and `Cache-Control: public, max-age=3600`.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-sw-router.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-sw-router.php tests/test-sw-router.php && git commit -m "feat: add SW_Router for isolated service worker and iOS PWA manifest"
```

---

### Task 5: Chained Background Queue, Retries, Stale Pruning & Retention (`OptiNotify\Queue`)

**Files:**
- Create: `includes/class-queue.php`
- Test: `tests/test-queue.php`

**Interfaces:**
- Consumes: `OptiNotify\Crypto::decrypt()`, `OptiNotify\Crypto::sign_event()`, `OptiNotify\FCM_V1::send_batch()`, Action Scheduler (`as_enqueue_async_action`, `as_schedule_single_action`, `as_unschedule_all_actions`).
- Produces:
  - `OptiNotify\Queue::init(): void`
  - `OptiNotify\Queue::enqueue_campaign( int $campaign_id, ?string $scheduled_at = null ): bool`
  - `OptiNotify\Queue::pause_campaign( int $campaign_id ): bool`
  - `OptiNotify\Queue::resume_campaign( int $campaign_id ): bool`
  - `OptiNotify\Queue::cancel_campaign( int $campaign_id ): bool`
  - `OptiNotify\Queue::process_batch( int $campaign_id ): void`
  - `OptiNotify\Queue::process_retry( int $campaign_id, int $subscriber_id, int $attempt ): void`
  - `OptiNotify\Queue::purge_old_events(): int`
  - `OptiNotify\Queue::subscriber_matches_topics( array $subscriber_topics, array $target_topics ): bool`

- [ ] **Step 1: Write the failing tests (including Review Focus #3)**

In `tests/test-queue.php`:
- `test_pause_resume_preserves_cursor_and_snapshot_bounds` *(Review Focus #3)*: simulates campaign with subscribers 1..4, processes batch of 2 (`last_subscriber_id = 2`, `max_subscriber_id = 4`), pauses campaign, inserts subscriber 5, resumes, asserts only subscribers 3 and 4 are sent (never 1, 2, or 5) and campaign transitions to `completed`.
- `test_stale_tokens_are_pruned_and_retryable_tokens_schedule_backoff`: mocks `FCM_V1::send_batch()` returning `stale` for sub 1 and `retryable` for sub 2; asserts sub 1 marked `status = 'stale'` and sub 2 re-enqueued with delay `60` (then `300`, `900`, stopped after attempt 3) passing only `subscriber_id` (no raw token).
- `test_topic_matching_uses_or_logic_and_empty_targets_all`: verifies `[]` matches any subscriber and `['offers', 'new_products']` matches a subscriber with `['offers']`.
- `test_purge_old_events_respects_retention_days_and_zero_disables`: verifies rows older than N days deleted and `0` deletes nothing.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-queue.php`
Expected: FAIL (`Class "OptiNotify\Queue" not found`)

- [ ] **Step 3: Implement `OptiNotify\Queue` in `includes/class-queue.php`**

- Hooks: `optinotify_process_batch`, `optinotify_process_retry`, `optinotify_purge_events` (daily recurring).
- `enqueue_campaign()` sets campaign status `queued` (or `scheduled` if future `scheduled_at`) and enqueues **one** Action Scheduler job (WP-Cron fallback if `function_exists('as_enqueue_async_action')` is false).
- `process_batch()` initializes `{ last_subscriber_id: 0, max_subscriber_id: MAX(id) }` in `optinotify_campaign_cursors` (`autoload = false`) on first run, fetches up to `batch_size` (50–100) active subscribers with `id > last_id AND id <= max_id`, filters by OR topics, decrypts tokens, calls `FCM_V1::send_batch()`, logs events, updates counters, advances cursor, and chains the next `optinotify_process_batch` job until done.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-queue.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-queue.php tests/test-queue.php && git commit -m "feat: add Queue chained background dispatch, backoff retries, and retention purge"
```

---

### Task 6: Public & Admin REST API (`optinotify/v1`) (`OptiNotify\REST_API`)

**Files:**
- Create: `includes/class-rest-api.php`
- Test: `tests/test-rest-api.php`

**Interfaces:**
- Consumes: `OptiNotify\Crypto`, `OptiNotify\FCM_V1::send_single()`.
- Produces:
  - `OptiNotify\REST_API::init(): void`
  - `OptiNotify\REST_API::register_routes(): void`
  - `OptiNotify\REST_API::resolve_client_ip( array $server, bool $behind_cloudflare ): string`
  - `OptiNotify\REST_API::check_rate_limit( string $bucket, string $ip, int $limit_per_min ): bool`
  - `OptiNotify\REST_API::is_valid_origin( array $server, string $home_url ): bool`
  - Handlers for `POST /subscribe`, `POST /unsubscribe`, `PATCH /preferences`, `POST /event`, `POST /test`, `GET /recent`, `GET /session`.

- [ ] **Step 1: Write the failing tests (including Review Focus #2)**

In `tests/test-rest-api.php`:
- `test_resolve_client_ip_ignores_cf_header_unless_enabled` *(Review Focus #2)*: passes spoofed `HTTP_CF_Connecting_IP` with `$behind_cloudflare = false` → returns `REMOTE_ADDR`; with `$behind_cloudflare = true` → returns `CF-Connecting-IP`.
- `test_session_endpoint_returns_nonce_with_no_store_and_checks_origin` *(Review Focus #2)*: asserts `Cache-Control: no-store` header on valid Origin and `403` on foreign Origin.
- `test_event_endpoint_verifies_hmac_and_sets_httponly_attribution_cookie`: valid `sig` records `clicked` event, increments `total_clicked`, and emits `optinotify_attr` cookie; invalid `sig` returns `403`.
- `test_rate_limit_blocks_requests_over_threshold`: verifies requests 1..N pass and N+1 returns `false` (HTTP 429).
- `test_test_endpoint_requires_manage_options`: verifies non-admin returns `403`.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-rest-api.php`
Expected: FAIL (`Class "OptiNotify\REST_API" not found`)

- [ ] **Step 3: Implement `OptiNotify\REST_API` in `includes/class-rest-api.php`**

- Register all 7 routes under namespace `optinotify/v1` with strict `args` sanitization/validation.
- Rate limiter uses `wp_cache_get`/`wp_cache_set` (group `optinotify_rl`, TTL 60s) with transient fallback.
- `POST /event` sets `optinotify_attr={campaign_id}.{subscriber_id}.{sig}` via `setcookie()` with `expires = time() + ($window_days * DAY_IN_SECONDS)`, `secure = is_ssl()`, `httponly = true`, `samesite = 'Lax'`.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-rest-api.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-rest-api.php tests/test-rest-api.php && git commit -m "feat: add optinotify/v1 REST API with rate limiting, HMAC events, and session refresh"
```

---

### Task 7: Frontend Opt-In UX, Bell Widget, iOS PWA Guide & `esbuild` Bundles

**Files:**
- Create: `public/class-frontend.php`
- Create: `assets/src/client.js`
- Create: `assets/src/sw.js`
- Create: `assets/css/optinotify-public.css`
- Test: `tests/test-frontend.php`

**Interfaces:**
- Consumes: `OptiNotify\SW_Router::get_sw_url()`, `OptiNotify\SW_Router::get_sw_scope()`, `optinotify/v1` REST routes.
- Produces:
  - `OptiNotify\Frontend::init(): void`
  - `OptiNotify\Frontend::render_bell_shortcode( array $atts = array() ): string`
  - `OptiNotify\Frontend::filter_script_loader_tag( string $tag, string $handle ): string`
  - Compiled bundles: `assets/js/optinotify-client.js`, `assets/sw/optinotify-sw.js`

- [ ] **Step 1: Write the failing tests**

In `tests/test-frontend.php`:
- `test_script_loader_tag_adds_litespeed_and_cloudflare_excludes`: asserts `data-no-optimize="1"` and `data-cfasync="false"` are added to `optinotify-client` script tag and not to unrelated handles.
- `test_bell_shortcode_renders_widget_container_and_topics`: asserts `[optinotify_bell]` outputs `.optinotify-bell` markup with configured topic checkboxes.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-frontend.php`
Expected: FAIL (`Class "OptiNotify\Frontend" not found`)

- [ ] **Step 3: Implement `Frontend`, `client.js`, `sw.js`, CSS, and build JS bundles**

- `public/class-frontend.php`: enqueues `optinotify-client.js` + `optinotify-public.css`, localizes `window.optiNotifyConfig` (public Firebase config, VAPID key, SW URL/scope, REST URLs, nonce, opt-in mode settings, topics, iOS guide toggle), prints `<link rel="manifest">` when enabled, registers `[optinotify_bell]` and optional `wp_nav_menu_items` bell item, renders slide-in/modal & iOS PWA guide container in `wp_footer`.
- `assets/src/client.js`: imports `initializeApp` (`firebase/app`) and `getMessaging`, `getToken` (`firebase/messaging`); registers `/optinotify-sw.js`; implements all 4 opt-in modes (Cold Prompt, Slide-In/Modal with delay/scroll/pageviews/cooldown in `localStorage`, Bell popover with `GET /recent` + topic toggle `PATCH /preferences` + `POST /unsubscribe`, iOS Safari non-standalone PWA guide); retries `POST /subscribe` once via `GET /session` on 403 stale nonce.
- `assets/src/sw.js`: reads `self.OPTINOTIFY_CONFIG`, handles background `push` / `onBackgroundMessage` (displays title/body/image/icon/badge/`requireInteraction`), and on `notificationclick` closes notification, skips `/event` if `data.is_test === '1'`, else awaits `fetch(eventUrl, { method: 'POST', credentials: 'include', ... })` with a 1500ms `AbortController` timeout before `clients.openWindow(targetUrl)`.
- Run `npm install && npm run build` via Node 26.

- [ ] **Step 4: Run tests, JS build verification, and WPCS**

Run: `vendor/bin/phpunit tests/test-frontend.php`, `composer check`, and verify `assets/js/optinotify-client.js` & `assets/sw/optinotify-sw.js` exist and contain zero `gstatic.com` URLs.
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add public/class-frontend.php assets/src/ assets/css/optinotify-public.css tests/test-frontend.php && git commit -m "feat: add frontend opt-in UX, bell widget, iOS PWA guide, and esbuild Firebase bundles"
```

---

### Task 8: Automated WooCommerce & WordPress Triggers + Metabox

**Files:**
- Create: `includes/class-triggers.php`
- Create: `admin/class-metabox.php`
- Test: `tests/test-triggers.php`

**Interfaces:**
- Consumes: `OptiNotify\Queue::enqueue_campaign()`.
- Produces:
  - `OptiNotify\Triggers::init(): void`
  - `OptiNotify\Triggers::should_fire( string $trigger_key, string $override ): bool`
  - `OptiNotify\Triggers::render_template( string $template, array $vars ): string`
  - `OptiNotify\Triggers::resolve_parent_product_id( int $product_id ): int`
  - `OptiNotify\Triggers::handle_price_and_sale_change( int $product_id, float $old_price, float $new_price, bool $was_on_sale, bool $is_on_sale ): ?string`
  - `OptiNotify\Admin\Metabox::init(): void`

- [ ] **Step 1: Write the failing tests (including Review Focus #4)**

In `tests/test-triggers.php`:
- `test_sale_started_suppresses_price_drop_on_same_save` *(Review Focus #4)*: transitions from regular price 100 (not on sale) to sale price 75 (on sale) → returns `'sale_started'` only, never `'price_drop'`.
- `test_price_drop_respects_minimum_percent_threshold`: 3% drop with 5% threshold → returns `null`; 10% drop → returns `'price_drop'`.
- `test_variation_restock_deduplicates_to_parent_product_with_lock` *(Review Focus #4)*: simulates 3 variations of parent product #50 transitioning `outofstock` → `instock` → only 1 campaign enqueued for parent #50.
- `test_metabox_override_force_on_and_force_off`: verifies `force_on` overrides disabled global setting and `force_off` suppresses enabled global setting.
- `test_render_template_replaces_placeholders`: verifies `{title}`, `{price}`, `{sale_price}`, `{discount_pct}`, `{site_name}`.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-triggers.php`
Expected: FAIL (`Class "OptiNotify\Triggers" not found`)

- [ ] **Step 3: Implement `Triggers` and `Admin\Metabox`**

- Register `transition_post_status` (New Post + New Product), `woocommerce_product_set_stock_status` (Back-in-Stock), `woocommerce_before_product_object_save` / `woocommerce_update_product` (Sale Started & Price Drop), and `woocommerce_scheduled_sales` (scheduled sale start).
- Deduplicate variations to parent product ID via `wp_get_post_parent_id` / `$product->get_parent_id()` and guard with a short-window transient/meta lock (`optinotify_trig_lock_{event}_{id}`, 120s).
- `admin/class-metabox.php`: adds "OptiNotify Push Notification" metabox to `post` and `product` edit screens saving `_optinotify_send_override` (`default`|`force_on`|`force_off`) with nonce & capability checks.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-triggers.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-triggers.php admin/class-metabox.php tests/test-triggers.php && git commit -m "feat: add WooCommerce/WordPress automated triggers and per-post override metabox"
```

---

### Task 9: Analytics, 7-Day HPOS-Safe Attribution & CSV Export (`OptiNotify\Analytics`)

**Files:**
- Create: `includes/class-analytics.php`
- Test: `tests/test-analytics.php`

**Interfaces:**
- Consumes: `OptiNotify\Crypto::verify_event()`.
- Produces:
  - `OptiNotify\Analytics::init(): void`
  - `OptiNotify\Analytics::parse_and_verify_cookie( string $cookie_value ): ?array` (`['campaign_id' => int, 'subscriber_id' => int]`)
  - `OptiNotify\Analytics::capture_checkout_attribution( \WC_Order $order, ?string $cookie_value = null ): bool`
  - `OptiNotify\Analytics::finalize_order_attribution( \WC_Order $order ): bool`
  - `OptiNotify\Analytics::get_kpis( int $days = 30 ): array`
  - `OptiNotify\Analytics::get_timeseries( int $days = 30 ): array`
  - `OptiNotify\Analytics::get_error_logs( int $limit = 100 ): array`
  - `OptiNotify\Analytics::format_csv_rows( array $campaigns ): string`

- [ ] **Step 1: Write the failing tests (including Review Focus #5)**

In `tests/test-analytics.php`:
- `test_async_webhook_attribution_uses_checkout_pending_meta_once` *(Review Focus #5)*: captures valid HMAC cookie onto mock HPOS order via `capture_checkout_attribution()`, clears `$_COOKIE`, calls `finalize_order_attribution()` twice → asserts attributed event & campaign `total_revenue` incremented **once** with `$order->get_total()`, and `_optinotify_attributed` set on order meta.
- `test_tampered_attribution_cookie_is_rejected` *(Review Focus #5)*: passes altered signature → `parse_and_verify_cookie()` returns `null` and no meta written.
- `test_format_csv_rows_neutralizes_formula_injection_and_escapes_fields`: verifies CSV header + safe quoting.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-analytics.php`
Expected: FAIL (`Class "OptiNotify\Analytics" not found`)

- [ ] **Step 3: Implement `OptiNotify\Analytics` in `includes/class-analytics.php`**

- Hooks: `woocommerce_checkout_create_order` and `woocommerce_store_api_checkout_order_processed` → `capture_checkout_attribution()`; `woocommerce_order_status_processing`, `woocommerce_order_status_completed`, and `woocommerce_thankyou` → `finalize_order_attribution()`.
- HPOS-only order meta access (`$order->get_meta()`, `$order->update_meta_data()`, `$order->save_meta_data()`).
- Gross revenue only in v1 (no refund reversals; cookie remains intact across the 7-day window).
- Streaming CSV export handler on `admin_post_optinotify_export_csv` gated by `current_user_can('manage_options')` + `check_admin_referer()`.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-analytics.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-analytics.php tests/test-analytics.php && git commit -m "feat: add Analytics, HPOS-safe 7-day attribution, and CSV export"
```

---

### Task 10: Admin UI — Settings, Campaign Composer, Live Previews & Campaigns Table

**Files:**
- Create: `admin/class-admin.php`
- Create: `admin/class-settings.php`
- Create: `admin/class-composer.php`
- Create: `admin/class-campaigns-table.php`
- Create: `assets/js/optinotify-admin.js`
- Create: `assets/css/optinotify-admin.css`
- Test: `tests/test-admin-composer.php`

**Interfaces:**
- Consumes: `OptiNotify\Crypto`, `OptiNotify\FCM_V1`, `OptiNotify\Queue`.
- Produces:
  - `OptiNotify\Admin\Admin::init(): void`
  - `OptiNotify\Admin\Settings::sanitize_settings( array $input ): array`
  - `OptiNotify\Admin\Settings::parse_firebase_config_snippet( string $snippet ): array`
  - `OptiNotify\Admin\Composer::build_target_url_with_utm( string $url, string $utm_campaign ): string`
  - `OptiNotify\Admin\Composer::save_campaign( array $data, int $user_id ): int|\WP_Error`

- [ ] **Step 1: Write the failing tests**

In `tests/test-admin-composer.php`:
- `test_parse_firebase_config_snippet_extracts_four_public_fields`: parses both JSON and JS object literal `const firebaseConfig = { apiKey: "...", projectId: "...", messagingSenderId: "...", appId: "..." };`.
- `test_build_target_url_with_utm_appends_optinotify_params`: verifies `utm_source=optinotify&utm_medium=webpush&utm_campaign=...` preserves existing query args.
- `test_sanitize_settings_clamps_batch_size_and_attribution_window`: clamps `batch_size` to `50..100` and `attribution_days` to `1..90`.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-admin-composer.php`
Expected: FAIL (`Class "OptiNotify\Admin\Settings" not found`)

- [ ] **Step 3: Implement Admin menu, Settings, Composer, Campaigns Table, and Admin JS/CSS**

- `admin/class-admin.php`: registers top-level "OptiNotify" menu (`manage_options`) with submenus: Campaigns, New Campaign, Analytics, Diagnostics, Settings; enqueues `wp_enqueue_media()`, `optinotify-admin.js`, `optinotify-admin.css` only on OptiNotify screens.
- `admin/class-settings.php`: tabs for Firebase (Service Account JSON upload/paste or read-only constant badge, 4-field Web Config + `firebaseConfig` snippet auto-parse + `projectId` mismatch warning, VAPID key), Opt-In UX (4 modes + Cold Prompt warning badge + iOS manifest toggle), Topics, Triggers (+ editable templates + price-drop min %), Queue & Attribution (batch size 50–100, attribution days default 7, event retention days default 90, Behind Cloudflare toggle, Delete on Uninstall opt-in). Clears `FCM_V1::clear_token_cache()` on credential save.
- `admin/class-composer.php` + `assets/js/optinotify-admin.js`: Title, Body, Hero Image (WP Media Library), Target URL, UTM campaign builder, target topics, schedule datetime, live Desktop/Android/iOS preview cards, actions: Save Draft, Send Test (calls `POST /optinotify/v1/test`), Schedule, Send Now, Pause/Resume/Cancel.
- `admin/class-campaigns-table.php`: `WP_List_Table` showing campaigns, status badges, queued/sent/failed/clicked/revenue, row actions (Edit, Pause, Resume, Cancel).

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-admin-composer.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add admin/ assets/js/optinotify-admin.js assets/css/optinotify-admin.css tests/test-admin-composer.php && git commit -m "feat: add Admin Settings, Campaign Composer with live previews, and Campaigns table"
```

---

### Task 11: Admin UI — Analytics Dashboard, Diagnostics Page & GDPR Privacy

**Files:**
- Create: `includes/class-diagnostics.php`
- Create: `includes/class-privacy.php`
- Create: `admin/class-analytics-page.php`
- Create: `admin/class-diagnostics-page.php`
- Test: `tests/test-diagnostics-privacy.php`

**Interfaces:**
- Consumes: `OptiNotify\Analytics`, `OptiNotify\Crypto`, `OptiNotify\FCM_V1`, `OptiNotify\SW_Router`.
- Produces:
  - `OptiNotify\Diagnostics::run_checks(): array`
  - `OptiNotify\Diagnostics::get_cache_rules(): array` (`['litespeed' => string, 'cloudflare' => string]`)
  - `OptiNotify\Privacy::init(): void`
  - `OptiNotify\Privacy::export_user_data( string $email, int $page = 1 ): array`
  - `OptiNotify\Privacy::erase_user_data( string $email, int $page = 1 ): array`

- [ ] **Step 1: Write the failing tests**

In `tests/test-diagnostics-privacy.php`:
- `test_diagnostics_cache_rules_include_sw_and_manifest_paths`: verifies LiteSpeed JS exclude snippet and Cloudflare Pro Cache Rule bypass include `/optinotify-sw.js` and `/optinotify-manifest.json`.
- `test_privacy_exporter_and_eraser_handle_linked_user_records`: mocks a user with subscriber rows; asserts exporter returns consent/topics/platform (never raw encrypted token) and eraser anonymizes/removes linked records.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/test-diagnostics-privacy.php`
Expected: FAIL (`Class "OptiNotify\Diagnostics" not found`)

- [ ] **Step 3: Implement `Diagnostics`, `Privacy`, `Analytics_Page`, and `Diagnostics_Page`**

- `includes/class-diagnostics.php`: checks HTTPS, root SW conflict probe (`/sw.js`, `/firebase-messaging-sw.js`, `/OneSignalSDKWorker.js`), live Firebase OAuth token minting, Action Scheduler availability & failed-action count, REST API reachability, Cloudflare `HTTP_CF_RAY` detection hint, plus copyable LiteSpeed Cache & Cloudflare Pro rules.
- `includes/class-privacy.php`: registers `wp_privacy_personal_data_exporters` and `wp_privacy_personal_data_erasers`.
- `admin/class-analytics-page.php`: renders KPI cards, lightweight inline SVG time-series chart, per-campaign performance table, error/invalid-token log, and CSV export link.
- `admin/class-diagnostics-page.php`: renders check statuses (`pass`/`warn`/`fail`) and one-click copy boxes for LiteSpeed Cache and Cloudflare Pro rules.

- [ ] **Step 4: Run tests and WPCS to verify pass**

Run: `vendor/bin/phpunit tests/test-diagnostics-privacy.php` and `composer check`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add includes/class-diagnostics.php includes/class-privacy.php admin/class-analytics-page.php admin/class-diagnostics-page.php tests/test-diagnostics-privacy.php && git commit -m "feat: add Analytics dashboard, Diagnostics health checks, and GDPR Privacy hooks"
```

---

### Task 12: GitHub Actions Release Workflow, Full Suite & Live Lerd Smoke Check

**Files:**
- Create: `.github/workflows/release.yml`
- Modify: `includes/class-plugin.php` (wire all modules in `init()`)

**Interfaces:**
- Consumes: All modules from Tasks 1–11.
- Produces: Complete wired plugin + automated GitHub Release zip pipeline.

- [ ] **Step 1: Wire all modules in `includes/class-plugin.php` and create `.github/workflows/release.yml`**

- `includes/class-plugin.php`: initializes `SW_Router`, `Queue`, `REST_API`, `Triggers`, `Analytics`, `Privacy`, `Frontend`, and (in `is_admin()`) `Admin`, `Metabox`.
- `.github/workflows/release.yml`: triggers on `push: tags: ['v*']`; sets up PHP 8.2 + Composer and Node 22; runs `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`; builds `optinotify.zip` excluding `.git`, `tests`, `docs`, `node_modules`, `assets/src`, `phpcs.xml.dist`, `phpunit.xml.dist`; uploads `optinotify.zip` to the GitHub Release via `softprops/action-gh-release@v2`.

- [ ] **Step 2: Run full PHPUnit suite, WPCS check, and JS build**

Run via Lerd:
1. `vendor/bin/phpunit` → Expected: 100% PASS
2. `composer check` → Expected: 0 errors
3. `npm run build` → Expected: `assets/js/optinotify-client.js` and `assets/sw/optinotify-sw.js` built cleanly with zero `gstatic.com` references

- [ ] **Step 3: Live Lerd WordPress smoke test on `nok.localhost`**

Run via Lerd MCP (`exec` / `request`):
1. Activate `optinotify` via WP-CLI (`wp plugin activate optinotify`) and flush rewrites.
2. Verify all 3 DB tables (`wp_optinotify_subscribers`, `wp_optinotify_campaigns`, `wp_optinotify_events`) exist.
3. Request `GET http://nok.localhost/optinotify-sw.js` → verify HTTP 200, `Service-Worker-Allowed: /`, `Cache-Control: no-store`, and `self.OPTINOTIFY_CONFIG`.
4. Request `GET http://nok.localhost/wp-json/optinotify/v1/recent` → verify HTTP 200 JSON array.
5. Verify no PHP warnings/fatals in WordPress logs.

- [ ] **Step 4: Commit**

```bash
git add -A && git commit -m "feat: wire all OptiNotify modules and add GitHub Actions release workflow"
```
