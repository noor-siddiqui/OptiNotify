<p align="center">
  <img src="assets/img/OptiNotify.png" alt="OptiNotify Logo" width="520">
</p>

<p align="center">
  <strong>Free, Self-Hosted Web Push Notifications for WordPress &amp; WooCommerce — Powered Directly by Firebase Cloud Messaging (FCM) HTTP v1.</strong>
</p>

<p align="center">
  <a href="https://www.gnu.org/licenses/gpl-2.0.html"><img src="https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg" alt="License: GPL-2.0-or-later"></a>
  <a href="https://wordpress.org/"><img src="https://img.shields.io/badge/WordPress-%3E%3D_6.2-21759b.svg" alt="WordPress"></a>
  <a href="https://woocommerce.com/"><img src="https://img.shields.io/badge/WooCommerce-%3E%3D_7.0_(HPOS)-96588a.svg" alt="WooCommerce"></a>
  <a href="https://php.net/"><img src="https://img.shields.io/badge/PHP-%3E%3D_8.0-777bb4.svg" alt="PHP"></a>
  <a href="https://github.com/noor-siddiqui/OptiNotify/actions/workflows/release.yml"><img src="https://github.com/noor-siddiqui/OptiNotify/actions/workflows/release.yml/badge.svg" alt="Release"></a>
</p>

## 🚀 Overview

**OptiNotify** is a free, open-source web push notification plugin for WordPress and WooCommerce that connects directly to **Firebase Cloud Messaging (FCM) HTTP v1** using OAuth 2.0 service account authentication. No third-party SaaS middlemen, no monthly subscriber caps, and no external `gstatic.com` CDN scripts at runtime.

Built with strict PHP 8.0+ OOP standards and WooCommerce High-Performance Order Storage (HPOS) compatibility, OptiNotify scales cleanly to **tens of thousands of subscribers** using chained background Action Scheduler batches and bounded concurrent delivery.

## ✨ Key Features

- **🔥 Direct FCM HTTP v1 (Zero SaaS Fees)**: Authenticates directly with Google OAuth 2.0 JWTs and sends via FCM HTTP v1 using a locally bundled Firebase modular Web SDK (`esbuild`) — zero runtime `gstatic.com` CDN calls and no subscriber limits.
- **⚡ High-Scale Background Delivery**: Dispatches campaigns completely in the background via chained single-batch Action Scheduler cursor jobs with bounded `curl_multi` concurrency (20 concurrent connections per batch, automatic `wp_remote_post()` fallback). No need to keep your browser tab open.
- **🔔 Conversion-Friendly Opt-In & iOS PWA Support**:
  - Soft-prompt slide-in modal with configurable delay, scroll depth, pageview threshold, and dismiss cooldown.
  - Safari & Firefox user-gesture-compliant permission flow.
  - Optional floating or nav-integrated bell widget with recent notification history and per-subscriber topic preferences.
  - Built-in iOS "Add to Home Screen" guide and optional Web App Manifest (`/optinotify-manifest.json`).
- **🛒 Automated WooCommerce & WordPress Triggers**: Automatically send push alerts on **New Product**, **Sale Started**, **Back in Stock**, **Price Drop** (with configurable minimum `%` threshold and variation support), and **New Post** — plus a per-post/product editor metabox for one-click overrides.
- **🎯 Campaign Composer & Scheduling**: Create targeted campaigns with hero images, custom icons/badges, UTM campaign tags, topic targeting, live Desktop/Android/iOS previews, future UTC scheduling, pause/resume/cancel controls, and instant test notifications.
- **📊 Revenue Attribution & Analytics**: Track deliveries, failures, clicks, CTR, and gross WooCommerce revenue within a configurable 1–90 day attribution window. Fully HPOS-compatible with both **Classic** and **Block Checkout** support (including cookieless async payment gateways).
- **🔒 Security, Privacy & Caching Ready**:
  - Credentials encrypted at rest (`libsodium` secretbox with OpenSSL `AES-256-GCM` fallback) or locked to `wp-config.php` constants.
  - Device tokens hashed with SHA-256 and encrypted; click events verified with HMAC-SHA256.
  - Fixed-window REST rate limiting and built-in WordPress Privacy Exporter & Eraser integration.
  - Page-cache-friendly nonce refresh and compatibility guidance for **LiteSpeed Cache** and **Cloudflare**.
- **🩺 Built-In Diagnostics & GitHub Auto-Updates**: Inspect HTTPS, Service Worker (`/optinotify-sw.js`), encryption, Action Scheduler, and FCM OAuth health right inside WP Admin. Future GitHub Releases arrive natively in WordPress Updates via [Plugin Update Checker v5](https://github.com/YahnisElsts/plugin-update-checker).

## 📋 Requirements

| Requirement | Minimum |
| :--- | :--- |
| **WordPress** | `6.2+` |
| **PHP** | `8.0+` (`curl` and `openssl` or `sodium` extensions) |
| **WooCommerce** | `7.0+` *(optional; HPOS-compatible)* |
| **HTTPS** | Required by browsers for Web Push & Service Workers |
| **Firebase Project** | Free Spark tier (FCM HTTP v1 enabled) |

## 🛠️ Installation

### Standard Installation (Recommended)

1. Download the latest **`optinotify.zip`** from the [Releases](https://github.com/noor-siddiqui/OptiNotify/releases) page.
2. In your WordPress admin dashboard, go to **Plugins → Add New → Upload Plugin**.
3. Upload `optinotify.zip`, click **Install Now**, and then **Activate**.

> *(Note: Do not download the raw GitHub source archive — it does not include compiled `vendor/` dependencies or bundled JS/Service Worker assets. Always use the release `optinotify.zip`. Future updates appear automatically inside **Dashboard → Updates**.)*

### For Developers

```bash
git clone https://github.com/noor-siddiqui/OptiNotify.git optinotify
cd optinotify
composer install --no-dev --optimize-autoloader
npm ci && npm run build
```

Then activate **OptiNotify** in WordPress (or via WP-CLI: `wp plugin activate optinotify && wp rewrite flush`).

## ⚙️ Configuration

1. Navigate to **OptiNotify → Settings → Firebase**.
2. Open the built-in interactive **4-Step Firebase Setup Guide** if you are connecting Firebase for the first time.
3. Provide the three required values:
   - **Service Account JSON** (uploaded or pasted — encrypted at rest, or set via `wp-config.php` below).
   - **Firebase Web App Config** (`apiKey`, `projectId`, `messagingSenderId`, `appId` — paste the full JS snippet to auto-populate).
   - **VAPID Public Key** (Web Push certificate key pair from Firebase Cloud Messaging settings).
4. Configure your topics, opt-in prompt behavior, and WooCommerce/WordPress triggers under the remaining Settings tabs.
5. Visit **OptiNotify → Diagnostics** to verify HTTPS, `/optinotify-sw.js` headers, database tables, Action Scheduler, and live FCM OAuth connectivity.

<details>
<summary><strong>Optional: Hardening credentials in <code>wp-config.php</code></strong></summary>

Instead of storing the Service Account JSON in the database, define either constant in `wp-config.php` (precedence order: `OPTINOTIFY_FCM_JSON_PATH` > `OPTINOTIFY_FCM_JSON_BASE64` > encrypted DB option):

```php
// Option 1: Absolute path to the JSON file stored outside your web root.
define( 'OPTINOTIFY_FCM_JSON_PATH', '/path/outside/public_html/firebase-service-account.json' );

// Option 2: Base64-encoded Service Account JSON string.
define( 'OPTINOTIFY_FCM_JSON_BASE64', 'ewogICJ0eXBlIjogInNlcnZpY2VfYWNjb3VudCIsIC4uLgp9' );

// Optional: Dedicated encryption key override (defaults to AUTH_KEY + SECURE_AUTH_KEY).
define( 'OPTINOTIFY_ENCRYPTION_KEY', 'your-random-secret-key' );
```

</details>

## 💻 Development & Testing

This plugin follows strict typing and WordPress Coding Standards (WPCS 3.3+).

```bash
# Install dev dependencies & build local JS/Service Worker bundles
composer install
npm install && npm run build

# Run PHPUnit test suite
composer test

# Run WordPress Coding Standards (PHPCS) check / auto-fix
composer check
composer phpcbf
```

## 🤝 Contributing

Contributions are what make the open-source community thrive. Any contributions you make are **greatly appreciated**.

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Make your changes and verify `composer check` and `composer test` pass
4. Commit your changes (`git commit -m 'feat: add amazing feature'`)
5. Push to the branch (`git push origin feature/amazing-feature`)
6. Open a Pull Request

## 🔒 Security & Vulnerabilities

If you discover a security vulnerability in OptiNotify, please **do not** disclose it publicly in a GitHub issue. Email the author directly or open a private security advisory on GitHub so it can be investigated and patched promptly.

## 📄 License

This project is licensed under the **GNU General Public License v2.0 or later (GPL-2.0-or-later)** — see [gnu.org/licenses/gpl-2.0.html](https://www.gnu.org/licenses/gpl-2.0.html) for details.

## 👨‍💻 Developer

**Author:** Noor Nabiul Alam Siddiqui  
**Email:** [siddiqui.sazal@gmail.com](mailto:siddiqui.sazal@gmail.com)  
**GitHub:** [@noor-siddiqui](https://github.com/noor-siddiqui)
