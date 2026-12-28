# OptiNotify v1.0 — Design Document

**Date:** 2026-12-28  
**Status:** Draft (Pending Approval)  
**Target Path:** `/home/noor-siddiqui/Lerd/nok/wp-content/plugins/optinotify/`  
**Repository:** `https://github.com/noor-siddiqui/OptiNotify` (`main` branch)  
**License:** GPL-2.0-or-later  

---

## 1. Intent & Why

OptiNotify is a free, open-source WordPress and WooCommerce web push notification plugin powered directly by **Firebase Cloud Messaging (FCM) HTTP v1** with OAuth 2.0. It eliminates third-party push SaaS lock-in and solves the service-worker conflicts, aggressive page/JS caching breakage (LiteSpeed Cache, Cloudflare Pro), and synchronous send timeouts common in existing WordPress FCM plugins.

Primary validation environment is `nokshio.com` (local Lerd WordPress 7 + WooCommerce + LiteSpeed Cache site on PHP 8.5, Node 26, MySQL, Memcached), while remaining cleanly distributable for any WordPress + WooCommerce site.

---

## 2. Goals, Non-Goals & Anti-Goals

### Goals
1. **Promotional Campaigns:** Admin composer with Title, Body, Hero Image (Media Library), Target URL, UTM builder (`utm_source=optinotify`, `utm_medium=webpush`), topic targeting, Desktop/Android/iOS live preview cards, scheduling, draft/pause/cancel, and instant test send to the admin's browser.
2. **Automated Triggers:** Globally toggleable WooCommerce (New Product Published, Sale Price Started / On-Sale, Back-in-Stock, Price Drop) and WordPress (New Post Published) triggers, each overridable per product/post via a metabox.
3. **Analytics & Attribution:** KPI cards, time-series performance chart, per-campaign table, error/invalid-token log, CSV export, and 7-day default (configurable) last-click WooCommerce order/revenue attribution using an HMAC-signed `HttpOnly` cookie.
4. **Cross-Platform Web Push:** Full support for Desktop & Android (Chrome, Edge, Firefox, Brave) and iOS/iPadOS Safari 16.4+ PWA (with an admin-toggleable "Add to Home Screen" guide and optional fallback `manifest.json`).
5. **Zero Site Breakage & Self-Diagnostics:** Isolated `/optinotify-sw.js` with `Service-Worker-Allowed: /` and `Cache-Control: no-store`, fully asynchronous Action Scheduler dispatch, health checks (root SW conflicts, HTTPS, live OAuth check, Action Scheduler, REST reachability), and copyable LiteSpeed Cache & Cloudflare Pro bypass rules.
6. **GitHub Auto-Updates:** Ship `yahnis-elsts/plugin-update-checker` v5 configured with `enableReleaseAssets()` pointed at `https://github.com/noor-siddiqui/OptiNotify`. GitHub Actions (`.github/workflows/release.yml`) builds a self-contained `optinotify.zip` on `v*` tags (running `composer install --no-dev` and `npm ci && npm run build`) and attaches it to the GitHub Release, keeping `main` clean of `vendor/` and compiled JS/SW artifacts.

### Non-Goals (v1.0)
- Third-party push relay SaaS or non-FCM transports (OneSignal, legacy Safari APNs).
- Complex behavioral segmentation/funnels beyond subscriber topics.
- WordPress Multisite network-wide aggregation (standard per-site activation only).
- SMS, email, or WhatsApp channels.

### Anti-Goals
- Never call FCM synchronously during post/product saves or admin button clicks (except explicit single-token "Send Test").
- Never store raw Firebase Service Account JSON or raw device tokens in plaintext DB fields, `wp_postmeta`, autoloaded options, Git, or `/uploads/`.
- Never silently overwrite an existing root Service Worker.
- Never depend on external CDN scripts (`gstatic.com`) at runtime.

---

## 3. Global Constraints

- **PHP & WordPress:** PHP 8.0+ (validated on PHP 8.5), WordPress 6.2+, WooCommerce HPOS-compatible (`$order->get_meta()` / `$order->update_meta_data()`), WordPress Coding Standards (WPCS 3.3+, zero errors).
- **Naming:** Strict OOP under `OptiNotify\` namespace; `optinotify_` prefix for hooks, options, DB tables, and shortcodes; text domain `optinotify`.
- **Transport:** FCM HTTP v1 (`POST https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`), OAuth 2.0 JWT RS256 bearer token (`scope: https://www.googleapis.com/auth/firebase.messaging`), cached in a WP transient for 50 minutes (`3000` seconds).
- **Frontend JS:** Locally bundled via `esbuild` into `assets/js/optinotify-client.js` and `assets/sw/optinotify-sw.js`.
- **Distribution:** GitHub Actions (`.github/workflows/release.yml`) compiles JS/SW bundles and installs production Composer dependencies (`composer install --no-dev`), attaching `optinotify.zip` to GitHub Releases (`v*` tags). `main` stays clean of `vendor/` and built artifacts.
- **Privacy & Uninstall:** GDPR Personal Data Exporter & Eraser for `user_id`-linked subscribers; `uninstall.php` deletes tables/options/transients **only** if "Delete all data on uninstall" is explicitly enabled (defaults to `false`).

---

## 4. Approaches Considered

### Approach A: WordPress-Native PHP Admin + Minimal `esbuild` Bundle (Selected)
- **Backend (`includes/`):** Strict OOP PHP 8.0+ (`OptiNotify\`), matching `optiMessage` conventions. Uses WooCommerce's Action Scheduler when active, with `woocommerce/action-scheduler` bundled as a Composer fallback when WooCommerce is inactive. PUC v5 wired to GitHub Release assets (`enableReleaseAssets()`) built by GitHub Actions.
- **Frontend & SW (`assets/`):** Minimal `esbuild` pipeline compiles `assets/src/client.js` (modular `firebase/app` + `firebase/messaging` + opt-in UX) and `assets/src/sw.js` (background push + click tracking) into self-contained files in `assets/js/optinotify-client.js` and `assets/sw/optinotify-sw.js`.
- **Admin UI (`admin/`):** Native WordPress admin pages (`WP_List_Table` for campaigns/logs, WP Settings API, Media Library picker, vanilla JS for Desktop/Android/iOS live preview cards, bundled lightweight chart for analytics).
- **Trade-offs:** Smallest dependency surface, fastest to build and keep 100% WPCS-clean, aligns directly with `optiMessage`. Standard WP page navigation between admin tabs instead of SPA transitions.

### Approach B: `@wordpress/scripts` React Admin SPA + REST-Driven Admin (Rejected)
- **Backend:** Same PHP core plus full admin REST CRUD endpoints for settings, campaigns, and analytics.
- **Frontend & Admin:** Full React + `@wordpress/components` webpack SPA in wp-admin alongside the Firebase client/SW bundles.
- **Trade-offs:** Slicker SPA transitions, but significantly larger build/dependency footprint and extra admin REST surface to build, secure, and maintain without material benefit for v1.0.

**Why Approach A:** Delivers every PRD feature cleanly (including live previews and charts) with minimal maintenance burden and zero wp-admin bundler churn.

---

## 5. Architecture & Component Design

### 5.1 Directory & Class Structure
```text
optinotify/
├── .github/
│   └── workflows/
│       └── release.yml             # GitHub Actions: composer --no-dev, npm ci && build, attach optinotify.zip to v* releases
├── optinotify.php                  # Plugin headers, constants, autoloader, Action Scheduler + PUC bootstrap
├── uninstall.php                   # Opt-in cleanup of tables, options, transients, scheduled actions
├── composer.json                   # WPCS/PHPCS dev tooling, action-scheduler fallback, PSR-4 autoload
├── phpcs.xml.dist                  # WPCS ruleset (text domain: optinotify, PHP 8.0+)
├── package.json                    # esbuild + firebase modular SDK build script (`npm run build`)
├── includes/
│   ├── class-plugin.php            # Singleton orchestrator & hook registration
│   ├── class-activator.php         # dbDelta tables, default options, rewrite flush
│   ├── class-crypto.php            # Hybrid credential loader, libsodium/AES-256-GCM, HKDF, HMAC, SHA-256
│   ├── class-fcm-v1.php            # RS256 JWT minting, OAuth2 token cache, HTTP v1 sender
│   ├── class-queue.php             # Action Scheduler batching (50-100), retries, stale pruning, retention purge
│   ├── class-rest-api.php          # optinotify/v1 REST endpoints + rate limiting + cookie setter
│   ├── class-sw-router.php         # Rewrite rules serving /optinotify-sw.js & optional /optinotify-manifest.json
│   ├── class-triggers.php          # WooCommerce & WordPress automated triggers + idempotency guards
│   ├── class-analytics.php         # KPIs, time-series, attribution (7-day default), CSV export
│   ├── class-diagnostics.php       # SW, HTTPS, OAuth, Action Scheduler, REST health + cache/CDN snippets
│   └── class-privacy.php           # WP Personal Data Exporter & Eraser hooks
├── admin/
│   ├── class-admin.php             # Menu registration, asset enqueuing, capability guards (`manage_options`)
│   ├── class-settings.php          # Firebase JSON + Web Config + VAPID, Opt-in UX, Triggers, Attribution, Uninstall
│   ├── class-composer.php          # Campaign CRUD, scheduling, draft/pause/cancel, Send Test, live preview
│   ├── class-campaigns-table.php   # WP_List_Table for campaigns & delivery status
│   ├── class-analytics-page.php    # KPI cards, time-series chart, campaign table, error log, CSV export action
│   ├── class-diagnostics-page.php  # Health checks UI + copyable LiteSpeed/Cloudflare rules
│   └── class-metabox.php           # Per-product / per-post trigger override metabox
├── public/
│   └── class-frontend.php          # Client script enqueue, optional manifest link, slide-in/modal, iOS PWA guide, [optinotify_bell], nav menu hook
└── assets/
    ├── src/
    │   ├── client.js               # Firebase App + Messaging + opt-in UX controller source
    │   └── sw.js                   # Service worker push + notificationclick source
    ├── js/
    │   ├── optinotify-client.js    # Compiled client bundle
    │   └── optinotify-admin.js     # Admin composer live preview, media picker, test send, analytics chart
    ├── sw/
    │   └── optinotify-sw.js        # Compiled Service Worker bundle
    └── css/
        ├── optinotify-admin.css
        └── optinotify-public.css
```

### 5.2 Security, Cryptography & Credentials (`OptiNotify\Crypto`)
1. **Hybrid Service Account JSON Resolution:**
   - First: `OPTINOTIFY_FCM_JSON_PATH` constant (file outside `public_html`, validated readable & valid JSON).
   - Second: `OPTINOTIFY_FCM_JSON_BASE64` constant (base64-decoded JSON).
   - Fallback: Non-autoloaded option `optinotify_fcm_credentials` (`autoload = false`), encrypted at rest.
   - When either constant is defined, Settings displays the credential input as read-only and notes the active override source. Settings also warn on mismatch between Web Config `projectId` and Service Account `project_id` (Decision — Our Call).
2. **Encryption:**
   - Primary: `sodium_crypto_secretbox()` with random 24-byte nonce (`v1:sodium:<base64(nonce . ciphertext)>`).
   - Fallback: `openssl_encrypt(..., 'aes-256-gcm', ...)` with 12-byte IV & 16-byte tag (`v1:openssl:<base64(iv . tag . ciphertext)>`).
   - Key derivation: `hash_hkdf( 'sha256', $secret, 32, 'optinotify-enc-v1' )`, where `$secret` uses `OPTINOTIFY_ENCRYPTION_KEY` if defined, else `AUTH_KEY . SECURE_AUTH_KEY` (Decision — Our Call). Decrypt failures (e.g., after WP salt rotation) never throw uncaught fatals; they return `WP_Error` and trigger an admin warning notice.
3. **HMAC & Hashing:**
   - Separate HKDF key (`info = 'optinotify-hmac-v1'`) for `hash_hmac( 'sha256', "{$campaign_id}.{$subscriber_id}", $key )`, verified with `hash_equals()`.
   - Device tokens stored as `token_hash = hash( 'sha256', $token )` (`UNIQUE KEY`) + `token_encrypted = Crypto::encrypt( $token )`.
4. **Admin Firebase Configuration Inputs (Settings → Firebase):**
   An admin provides exactly three items from the Firebase Console:
   1. **Service Account JSON** *(Project Settings → Service accounts → Generate new private key)* — uploaded/pasted and stored encrypted in `optinotify_fcm_credentials` (`autoload = false`), or overridden read-only via `OPTINOTIFY_FCM_JSON_PATH` / `OPTINOTIFY_FCM_JSON_BASE64` in `wp-config.php`.
   2. **Firebase Web App Config** *(Project Settings → General → Your apps → Web app)* — `apiKey`, `projectId`, `messagingSenderId`, and `appId`, stored in `optinotify_settings`. Includes a convenience paste/auto-parse field for the raw `firebaseConfig` snippet, and cross-checks `projectId` against the Service Account `project_id`.
   3. **Web Push VAPID Public Key** *(Project Settings → Cloud Messaging → Web Push certificates → Key pair)* — stored in `optinotify_settings` for browser FCM token registration.

### 5.3 Database Schema (`dbDelta`-Compatible)
```sql
-- 1. Subscribers
CREATE TABLE {$wpdb->prefix}optinotify_subscribers (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  token_hash char(64) NOT NULL,
  token_encrypted text NOT NULL,
  platform varchar(32) NOT NULL DEFAULT 'desktop',
  browser varchar(32) NOT NULL DEFAULT 'unknown',
  topics text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  consent_at datetime NOT NULL,
  last_seen_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY status_platform (status, platform),
  KEY user_id (user_id)
) {$charset_collate};

-- 2. Campaigns
CREATE TABLE {$wpdb->prefix}optinotify_campaigns (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(191) NOT NULL,
  body text NOT NULL,
  image_url varchar(512) DEFAULT '',
  target_url varchar(512) NOT NULL,
  utm_campaign varchar(128) DEFAULT '',
  campaign_type varchar(24) NOT NULL DEFAULT 'custom',
  trigger_event varchar(64) DEFAULT '',
  target_topics text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  scheduled_at datetime DEFAULT NULL,
  total_queued int(11) unsigned NOT NULL DEFAULT 0,
  total_sent int(11) unsigned NOT NULL DEFAULT 0,
  total_failed int(11) unsigned NOT NULL DEFAULT 0,
  total_clicked int(11) unsigned NOT NULL DEFAULT 0,
  total_revenue decimal(14,2) NOT NULL DEFAULT 0.00,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_scheduled (status, scheduled_at),
  KEY campaign_type (campaign_type)
) {$charset_collate};

-- 3. Analytics & Delivery Events
CREATE TABLE {$wpdb->prefix}optinotify_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  subscriber_id bigint(20) unsigned NOT NULL,
  event_type varchar(20) NOT NULL,
  error_code varchar(64) DEFAULT '',
  order_id bigint(20) unsigned DEFAULT NULL,
  revenue decimal(14,2) NOT NULL DEFAULT 0.00,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY campaign_event (campaign_id, event_type),
  KEY subscriber_id (subscriber_id),
  KEY order_id (order_id),
  KEY created_at (created_at)
) {$charset_collate};
```
- `topics` and `target_topics` store JSON arrays of topic slugs (default taxonomy: `new_products`, `offers`, `announcements`; custom slugs allowed in Settings — Decision — Our Call). Empty `[]` on a campaign targets all active subscribers; multiple slugs match via **OR** (any selected topic) for MySQL/MariaDB portability (Decision — Our Call).
- Schema version tracked in `optinotify_db_version` for safe future upgrades.

### 5.4 FCM HTTP v1 Transport (`OptiNotify\FCM_V1`)
- Parses `client_email`, `private_key`, `project_id`, `token_uri` from resolved Service Account JSON.
- Builds RS256-signed JWT (`openssl_sign` with `OPENSSL_ALGO_SHA256`), exchanges at `https://oauth2.googleapis.com/token` for `https://www.googleapis.com/auth/firebase.messaging` bearer token, caches in transient `optinotify_fcm_oauth_token` for 3000 seconds. Cache is cleared whenever credentials change.
- **Endpoint:** `POST https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`
- **Headers:** `Authorization: Bearer {oauth2_access_token}`, `Content-Type: application/json; UTF-8`
- **Payload Contract:**
```json
{
  "message": {
    "token": "{FCM_DEVICE_TOKEN}",
    "notification": {
      "title": "Flash Sale: 25% Off New Arrivals",
      "body": "Limited-time offers. Tap to shop now.",
      "image": "https://example.com/wp-content/uploads/offer-banner.jpg"
    },
    "data": {
      "campaign_id": "42",
      "subscriber_id": "1089",
      "target_url": "https://example.com/sale/?utm_source=optinotify&utm_medium=webpush&utm_campaign=flash-sale",
      "event_sig": "{HMAC_SHA256_SIGNATURE}"
    },
    "webpush": {
      "headers": {
        "Urgency": "high"
      },
      "notification": {
        "icon": "https://example.com/wp-content/uploads/optinotify-192.png",
        "badge": "https://example.com/wp-content/uploads/optinotify-badge-96.png",
        "requireInteraction": false
      },
      "fcm_options": {
        "link": "https://example.com/sale/?utm_source=optinotify&utm_medium=webpush&utm_campaign=flash-sale"
      }
    }
  }
}
```
- **Test Pushes (Decision — Our Call):** Omit `campaign_id`, `subscriber_id`, and `event_sig` (or pass `data.is_test = "1"`) so `sw.js` skips `POST /event` click tracking on test notifications.
- **Concurrent Batch Delivery (`FCM_V1::send_batch()`):** Targets **tens of thousands+ subscribers** without hitting PHP execution limits. Sends each batch (50–100 tokens) concurrently via `curl_multi_*` (capped at 20 concurrent connections per batch), reusing the cached OAuth 2.0 bearer token. Falls back automatically to sequential `wp_remote_post()` if `curl_multi_init` is unavailable.
- Classifies each response:
  - `200`: `sent`
  - `404` (`UNREGISTERED`) or `400` (`INVALID_ARGUMENT`): `stale` (triggers subscriber auto-pruning)
  - `429` or `5xx`: `retryable` (triggers exponential backoff retry)
  - Other `4xx`: `failed` (logged to `optinotify_events` with `error_code`)

### 5.5 Asynchronous Queueing & Batching (`OptiNotify\Queue`)
- **Scale Target:** Tens of thousands+ subscribers, **100% background** — admins never need to keep the browser tab open.
- Uses Action Scheduler (`as_enqueue_async_action` / `as_schedule_single_action`), bundled via `woocommerce/action-scheduler` when WooCommerce is inactive, with WP-Cron fallback if Action Scheduler is unavailable.
- **Chained Background Dispatch Flow:**
  1. Clicking "Send Now" or a trigger firing only inserts the campaign row (`status = 'queued'`) and enqueues **one** initial Action Scheduler cursor action (or schedules it for `scheduled_at`).
  2. On the first run, the worker snapshots `max_subscriber_id` and persists `{ last_subscriber_id, max_subscriber_id }` in `optinotify_campaign_cursors` (`autoload = false`) so Pause → Resume never re-sends to already-dispatched subscribers and mid-send signups do not skew progress (Decision — Our Call).
  3. Each Action Scheduler run verifies campaign status is still `sending`/`queued` (respecting Pause/Cancel), fetches **one** cursor batch (`id > $last_id AND id <= $max_id`, limit `batch_size` configurable 50–100, default 50) matching `target_topics`, decrypts tokens, dispatches concurrently via `FCM_V1::send_batch()`, updates `total_queued`/`total_sent`/`total_failed`, logs `sent`/`failed` events, marks `UNREGISTERED`/`INVALID_ARGUMENT` subscribers `status = 'stale'`, advances `last_subscriber_id`, and **enqueues the next cursor batch** (preventing memory/timeout spikes even at 100k+ subscribers).
  4. Retryable (`429`/`5xx`) items are re-enqueued by `subscriber_id` (never raw token in queue args) with exponential backoff (60s, 300s, 900s; max 3 attempts).
  5. When no rows remain (`id > $last_id AND id <= $max_id` is empty), campaign status transitions to `completed` and its cursor entry is cleared.
- **Data Retention:** Daily scheduled action purges `optinotify_events` rows older than the configured retention window (default 90 days; 0 disables auto-purge).

### 5.6 REST API (`optinotify/v1`) & Cache-Safe Attribution (`OptiNotify\REST_API`)

| Method & Route | Auth / Security | Request Payload | Purpose |
| :--- | :--- | :--- | :--- |
| `POST /wp-json/optinotify/v1/subscribe` | Public + WP nonce + Origin host check + rate limit (20/min) | `{ token, platform, browser, topics[] }` | Upsert subscriber by `token_hash`, encrypt token, set `status='active'`, log `consent_at`, `last_seen_at`, `user_id` if logged in |
| `POST /wp-json/optinotify/v1/unsubscribe` | Public + token hash ownership + rate limit (30/min) | `{ token }` | Mark subscriber `unsubscribed` (retain analytics history) |
| `PATCH /wp-json/optinotify/v1/preferences` | Public + token hash ownership + rate limit (30/min) | `{ token, topics[] }` | Update topic opt-ins (`new_products`, `offers`, custom) |
| `POST /wp-json/optinotify/v1/event` | Public + HMAC signature + rate limit (60/min) | `{ campaign_id, subscriber_id, sig, event_type }` | Validate `sig`, record `clicked` event, increment `total_clicked`, and return `Set-Cookie: optinotify_attr={campaign_id}.{subscriber_id}.{sig}; HttpOnly; Secure; SameSite=Lax; Max-Age={window_days * 86400}` |
| `POST /wp-json/optinotify/v1/test` | `manage_options` + WP nonce | `{ token, title, body, url }` | Send immediate single test push via `FCM_V1` |
| `GET /wp-json/optinotify/v1/recent` | Public + rate limit (60/min), `Cache-Control: public, max-age=60` | — | Return recent sent/completed campaigns (`title`, `body`, `image_url`, `target_url`, `created_at`) for the `[optinotify_bell]` widget (Decision — Our Call) |
| `GET /wp-json/optinotify/v1/session` | Public + Origin host check + `Cache-Control: no-store` | — | Issue a fresh WP nonce when page-cached HTML carries an expired nonce; `client.js` retries `POST /subscribe` once on 403 (Decision — Our Call) |

- **Rate Limiting (Decision — Our Call):** Counters use `wp_cache_*` (object cache such as Memcached/Redis) with WP transient fallback to avoid `wp_options` write churn. Client IP defaults to `REMOTE_ADDR`; `CF-Connecting-IP` is trusted only when the "Behind Cloudflare" setting is enabled (Diagnostics highlights `HTTP_CF_RAY` when detected).

### 5.7 Service Worker, Manifest & Frontend Opt-In UX (`SW_Router`, `Frontend`, `client.js`, `sw.js`)
- **SW Routing:** Rewrite rule maps `/optinotify-sw.js` (and fallback query var `?optinotify_sw=1` for plain permalinks, respecting `home_url()` for subdirectory installs) to serve `assets/sw/optinotify-sw.js` with `Content-Type: application/javascript; charset=utf-8`, `Service-Worker-Allowed: <site_path>/`, and `Cache-Control: no-store, no-cache, must-revalidate`. PHP prepends `self.OPTINOTIFY_CONFIG = <json>;` dynamically so the compiled bundle stays per-site agnostic (Decision — Our Call).
- **Click Tracking Race Prevention (Decision — Our Call):** On `notificationclick`, `sw.js` skips `/event` for test pushes; otherwise it `await`s `POST /event` with `credentials: 'include'` and a 1500ms `AbortController` timeout before opening/focusing `target_url`.
- **iOS PWA Manifest (Decision — Our Call):** Optional rewrite rule serves `/optinotify-manifest.json` (`display: standalone`, site name, icon from site icon/settings) and injects `<link rel="manifest">` when enabled in settings (toggleable off if the site already has a manifest).
- **Opt-In Modes (all admin-selectable & combinable):**
  1. Cold Browser Prompt (with admin warning badge about conversion/throttling).
  2. Custom Slide-In / Modal (configurable delay seconds, scroll %, pageview count, dismissal cooldown days, brand icon, copy, topic checkboxes).
  3. Header Bell Widget (`[optinotify_bell]` shortcode + optional nav menu hook showing status, topic toggles, recent notifications fetched from `GET /recent`).
  4. iOS/Safari PWA Guide (admin-toggleable overlay shown to iOS Safari users outside `window.navigator.standalone`).
- **Cache Compatibility:** Client script tag includes `data-no-optimize="1"` and `data-cfasync="false"`.

### 5.8 Automated Triggers (`OptiNotify\Triggers`)
- Global enable/disable per trigger in settings + per-product/post metabox override (`default` / `force_on` / `force_off`). `force_on` enables the trigger for that save/event even if globally disabled; `force_off` suppresses it even if globally enabled (Decision — Our Call).
- Default editable title/body templates in Settings with placeholders (`{title}`, `{price}`, `{sale_price}`, `{discount_pct}`, `{site_name}`) (Decision — Our Call).
- **WooCommerce Triggers** (registered only when WooCommerce is active; variable products deduplicate to the **parent product** to prevent variation-burst pushes — Decision — Our Call):
  - New Product Published (`transition_post_status` `!= publish` -> `publish` on `product`).
  - Sale Price Started / On-Sale (transition from not on sale to on sale with valid sale price on save, plus `woocommerce_scheduled_sales` handling for scheduled start dates — Decision — Our Call). Suppresses Price Drop on the same save to prevent double-sending.
  - Back-in-Stock (`woocommerce_product_set_stock_status` transitioning from `outofstock` to `instock`).
  - Price Drop (effective price decreased vs previously saved price; configurable minimum % threshold, default 5% — Decision — Our Call).
- **WordPress Trigger:** New Post Published (`transition_post_status` `!= publish` -> `publish` on `post`).
- **Idempotency:** Each trigger creates a `campaign_type = 'automated'` campaign with `trigger_event` and enqueues asynchronously via `Queue`; short-window post meta lock prevents duplicate dispatches on multi-hook WC saves.

### 5.9 Analytics & WooCommerce Attribution (`OptiNotify\Analytics`)
- **Attribution (HPOS-safe; Decision — Our Call for checkout capture):**
  - During checkout creation (`woocommerce_checkout_create_order` for Classic and `woocommerce_store_api_checkout_order_processed` for Block Checkout), capture `$_COOKIE['optinotify_attr']`, verify its HMAC signature, and persist it on the order as `_optinotify_attr_pending` meta so async webhook-based payment gateways still attribute cleanly without a browser cookie.
  - Finalize attribution once on paid statuses (`woocommerce_order_status_processing`, `woocommerce_order_status_completed`, with `woocommerce_thankyou` fallback for gateways that render thank-you after paid transition). Check `_optinotify_attributed` for idempotency, record `attributed` event in `optinotify_events` with `order_id` and `revenue = $order->get_total()`, increment `total_revenue` on the campaign, and store `_optinotify_attributed = $campaign_id`.
  - **v1 Scope:** Tracks **gross attributed revenue** (`$order->get_total()`, no refund/cancellation reversals) and leaves the attribution cookie intact so any paid order within the 7-day window credits the campaign.
- **Dashboard:** KPI cards (Active Subscribers, Stale/Unsubscribed, Total Sent, Delivery Success Rate, Total Clicks, CTR %, Attributed Orders, Total Revenue), time-series chart, per-campaign table, error/invalid-token log, and streaming CSV export (`manage_options` + nonce).

### 5.10 Diagnostics & Privacy (`Diagnostics`, `Privacy`)
- **Diagnostics:** Root SW conflict probe (checks common root SW paths/rewrite conflicts), HTTPS check, live Firebase OAuth token test, Action Scheduler queue health, REST API reachability, plus one-click copyable LiteSpeed Cache JS exclude rules and Cloudflare Pro Cache Rule bypass rules for `/optinotify-sw.js` and `/optinotify-manifest.json`.
- **Privacy:** WordPress Privacy Personal Data Exporter & Eraser for subscribers linked to a WordPress `user_id` (matched by email).

---

## 6. Verification Strategy

- **PHPUnit tests** (run inside Lerd PHP 8.5 container) covering `Crypto`, `FCM_V1` (mocked HTTP), `Queue` (batching, backoff, stale pruning, pause/cancel), `REST_API` (validation, HMAC, cookie, rate limit), `Triggers` (metabox override, WC hooks, idempotency), and `Analytics` (attribution, HPOS meta, CSV export).
- **WPCS / PHPCS:** `composer check` passes with 0 errors.
- **JS Build:** `npm run build` compiles `assets/js/optinotify-client.js` and `assets/sw/optinotify-sw.js` cleanly with zero external runtime CDN imports.
- **Live Local Smoke Check:** Activate plugin on local Lerd WordPress site (`nok`), verify DB tables created, `/optinotify-sw.js` headers (`Service-Worker-Allowed: /`, `Cache-Control: no-store`), admin pages render cleanly, and REST routes register.

---

## 7. Left to the Builder

- Exact CSS visual polish and responsive layout for the slide-in modal, bell popover, iOS PWA guide, and wp-admin pages.
- Chart rendering implementation for the analytics time-series (bundled lightweight Chart.js or zero-dependency inline SVG).
- Exact `phpcs.xml.dist` rule tuning beyond WordPress-Core / WordPress-Docs / WordPress-Extra.
