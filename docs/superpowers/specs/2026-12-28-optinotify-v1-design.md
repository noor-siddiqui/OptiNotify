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
6. **GitHub Auto-Updates:** Ship `yahnis-elsts/plugin-update-checker` v5 pointed at `https://github.com/noor-siddiqui/OptiNotify` (`main`), matching sibling plugins (`optiMessage`, `opti-analytics`).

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
- **Privacy & Uninstall:** GDPR Personal Data Exporter & Eraser for `user_id`-linked subscribers; `uninstall.php` deletes tables/options/transients **only** if "Delete all data on uninstall" is explicitly enabled (defaults to `false`).

---

## 4. Approaches Considered

### Approach A: WordPress-Native PHP Admin + Minimal `esbuild` Bundle (Selected)
- **Backend (`includes/`):** Strict OOP PHP 8.0+ (`OptiNotify\`), matching `optiMessage` conventions. Uses WooCommerce's Action Scheduler when active, with `woocommerce/action-scheduler` bundled as a Composer fallback when WooCommerce is inactive. PUC v5 wired to GitHub.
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
2. **Encryption:**
   - Primary: `sodium_crypto_secretbox()` with random 24-byte nonce (`v1:sodium:<base64(nonce . ciphertext)>`).
   - Fallback: `openssl_encrypt(..., 'aes-256-gcm', ...)` with 12-byte IV & 16-byte tag (`v1:openssl:<base64(iv . tag . ciphertext)>`).
   - Key derivation: `hash_hkdf( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, 32, 'optinotify-enc-v1' )`.
3. **HMAC & Hashing:**
   - Separate HKDF key (`info = 'optinotify-hmac-v1'`) for `hash_hmac( 'sha256', "{$campaign_id}.{$subscriber_id}", $key )`, verified with `hash_equals()`.
   - Device tokens stored as `token_hash = hash( 'sha256', $token )` (`UNIQUE KEY`) + `token_encrypted = Crypto::encrypt( $token )`.
4. **Firebase Public Web Config (Decision — Our Call):**
   - Settings store public Firebase Web App config (`apiKey`, `projectId`, `messagingSenderId`, `appId`) and Web Push `vapidKey` in `optinotify_settings` so the browser can mint FCM tokens via the bundled Firebase Messaging SDK.

### 5.3 Database Schema (`dbDelta`-Compatible)
Exact three tables from PRD Section 6 (`{$wpdb->prefix}optinotify_subscribers`, `{$wpdb->prefix}optinotify_campaigns`, `{$wpdb->prefix}optinotify_events`):
- `topics` and `target_topics` store JSON arrays of topic slugs (e.g. `["new_products","offers"]`); empty `[]` on a campaign means all active subscribers.
- Schema version tracked in `optinotify_db_version` for safe future upgrades.

### 5.4 FCM HTTP v1 Transport (`OptiNotify\FCM_V1`)
- Parses `client_email`, `private_key`, `project_id`, `token_uri` from resolved Service Account JSON.
- Builds RS256-signed JWT (`openssl_sign` with `OPENSSL_ALGO_SHA256`), exchanges at `https://oauth2.googleapis.com/token` for `https://www.googleapis.com/auth/firebase.messaging` bearer token, caches in transient `optinotify_fcm_oauth_token` for 3000 seconds.
- Sends exact PRD Section 8 JSON payload to `POST https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`.
- Classifies responses:
  - `200`: `sent`
  - `404` (`UNREGISTERED`) or `400` (`INVALID_ARGUMENT`): `stale` (triggers subscriber auto-pruning)
  - `429` or `5xx`: `retryable` (triggers exponential backoff retry)
  - Other `4xx`: `failed` (logged to `optinotify_events` with `error_code`)

### 5.5 Asynchronous Queueing & Batching (`OptiNotify\Queue`)
- Uses Action Scheduler (`as_enqueue_async_action` / `as_schedule_single_action`), bundled via `woocommerce/action-scheduler` when WooCommerce is inactive, with WP-Cron fallback if Action Scheduler is unavailable.
- **Dispatch Flow:**
  1. Campaign transitions to `queued` (or scheduled action fires at `scheduled_at`).
  2. Dispatcher queries active subscribers matching `target_topics` in cursor-paginated batches (`id > $last_id`, limit `batch_size` configurable 50–100, default 50), scheduling a batch action per chunk and updating `total_queued`.
  3. Each batch action verifies campaign status is still `sending`/`queued` (respecting Pause/Cancel), decrypts tokens, sends via `FCM_V1`, increments `total_sent`/`total_failed`, logs `sent`/`failed` events, and marks `UNREGISTERED`/`INVALID_ARGUMENT` subscribers `status = 'stale'`.
  4. Retryable (`429`/`5xx`) tokens are re-enqueued with exponential backoff (60s, 300s, 900s; max 3 attempts).
  5. When the final batch finishes, campaign status transitions to `completed`.
- **Data Retention:** Daily scheduled action purges `optinotify_events` rows older than the configured retention window (default 90 days; 0 disables auto-purge).

### 5.6 REST API (`optinotify/v1`) & Cache-Safe Attribution (`OptiNotify\REST_API`)
Exact five routes from PRD Section 7:
- `POST /subscribe` (public + WP nonce + Origin host check + IP rate limit 20/min): upserts subscriber by `token_hash`, encrypts token, sets `status = 'active'`, `consent_at`, `last_seen_at`, `user_id` if logged in.
- `POST /unsubscribe` (public + nonce/token + IP rate limit 30/min): sets `status = 'unsubscribed'` (retains analytics).
- `PATCH /preferences` (public + nonce/token + IP rate limit 30/min): updates `topics` JSON array.
- `POST /event` (public + HMAC `sig` check + IP rate limit 60/min): validates `sig` against `campaign_id.subscriber_id`, records `clicked` event in `optinotify_events`, increments `total_clicked`, and returns `Set-Cookie: optinotify_attr={campaign_id}.{subscriber_id}.{sig}; HttpOnly; Secure; SameSite=Lax; Max-Age={window_days * 86400}` so LiteSpeed/Cloudflare page caching never interferes with attribution.
- `POST /test` (`manage_options` + WP nonce): sends one immediate test push via `FCM_V1` to the provided token.

### 5.7 Service Worker, Manifest & Frontend Opt-In UX (`SW_Router`, `Frontend`, `client.js`, `sw.js`)
- **SW Routing:** Rewrite rule maps `/optinotify-sw.js` to serve `assets/sw/optinotify-sw.js` with `Content-Type: application/javascript; charset=utf-8`, `Service-Worker-Allowed: /`, and `Cache-Control: no-store, no-cache, must-revalidate`.
- **iOS PWA Manifest (Decision — Our Call):** Optional rewrite rule serves `/optinotify-manifest.json` (`display: standalone`, site name, icon from site icon/settings) and injects `<link rel="manifest">` when enabled in settings (toggleable off if the site already has a manifest).
- **Opt-In Modes (all admin-selectable & combinable):**
  1. Cold Browser Prompt (with admin warning badge about conversion/throttling).
  2. Custom Slide-In / Modal (configurable delay seconds, scroll %, pageview count, dismissal cooldown days, brand icon, copy, topic checkboxes).
  3. Header Bell Widget (`[optinotify_bell]` shortcode + optional nav menu hook showing status, topic toggles, recent notifications).
  4. iOS/Safari PWA Guide (admin-toggleable overlay shown to iOS Safari users outside `window.navigator.standalone`).
- **Cache Compatibility:** Client script tag includes `data-no-optimize="1"` and `data-cfasync="false"`.

### 5.8 Automated Triggers (`OptiNotify\Triggers`)
- Global enable/disable per trigger in settings + per-product/post metabox override (`default` / `force_on` / `force_off`).
- **WooCommerce Triggers** (registered only when WooCommerce is active):
  - New Product Published (`transition_post_status` `!= publish` -> `publish` on `product`).
  - Sale Price Started / On-Sale (detect transition from not on sale to on sale with valid sale price on product save).
  - Back-in-Stock (`woocommerce_product_set_stock_status` transitioning from `outofstock` to `instock`).
  - Price Drop (effective price decreased compared to previous saved price).
- **WordPress Trigger:** New Post Published (`transition_post_status` `!= publish` -> `publish` on `post`).
- **Idempotency:** Each trigger creates a `campaign_type = 'automated'` campaign with `trigger_event` and enqueues asynchronously via `Queue`; short-window post meta lock prevents duplicate dispatches on multi-hook WC saves.

### 5.9 Analytics & WooCommerce Attribution (`OptiNotify\Analytics`)
- **Attribution:** Hooks `woocommerce_thankyou` and `woocommerce_order_status_processing` (HPOS-safe). Reads `$_COOKIE['optinotify_attr']`, verifies HMAC signature, checks `_optinotify_attributed` order meta for idempotency, records `attributed` event in `optinotify_events` with `order_id` and `revenue`, increments `total_revenue` on the campaign, and stores `_optinotify_attributed = $campaign_id` on the order.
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
