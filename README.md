# Sentinel Link Guard for WordPress 7.2

[![Latest Release](https://img.shields.io/github/v/release/PeopleInside/WP-Sentinel-Link-Guard?style=flat-square&color=2563eb)](https://github.com/PeopleInside/WP-Sentinel-Link-Guard/releases)
[![WordPress Tested](https://img.shields.io/badge/WordPress-7.2-21759b?style=flat-square&logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP Version](https://img.shields.io/badge/PHP-8.0%2B-777bb4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-GPLv2%2B-16a34a?style=flat-square)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Release Workflow](https://img.shields.io/github/actions/workflow/status/PeopleInside/WP-Sentinel-Link-Guard/release.yml?style=flat-square&label=Release%20ZIP)](https://github.com/PeopleInside/WP-Sentinel-Link-Guard/actions)

**Sentinel Link Guard** is a production-ready, security-hardened WordPress 7.2 plugin by **peopleinside** designed to detect broken links accurately—eliminating the false positives and timeouts common in legacy local link checkers.

---

## Key Features

- **Full-Site Chunked Scanning (Zero Timeouts)**: Paginates through all published posts, pages, custom post types, excerpts, and custom menu links, verifying URLs in safe 18-second chunks with automatic WP-Cron continuation and real-time REST progress polling.
- **Anti-False-Positive HTTP/2 Engine**: Uses fast `HEAD` requests with full `GET` fallback on any `>= 400` response (including `404`/`502` without `Range` header rejections), OpenSSL 3.5 unexpected-EOF handling, IPv4 timeout retries, `http:// -> https://` upgrade checks, and CDN/WAF/anti-bot detection.
- **Multi-Hour / Multi-Day Re-Confirmation**: Transient outages remain in `pending_recheck`. Detailed HTML email digests via `wp_mail()` are dispatched **only** after a link fails repeatedly beyond your configured persistence window (e.g. 24h, 48h, or 72h).
- **Manual Pending Link Recheck**: Re-verify all `pending_recheck` and `confirmed_broken` URLs on demand in one click.
- **Default WordPress Dashboard Widget**: Enabled out-of-the-box, displaying live scan progress, last completed scan, next scheduled WP-Cron run, and quick actions.
- **Intuitive Exceptions Manager**: Ignore exact URLs, domains/subdomains, safe wildcard patterns, or specific HTTP status codes.
- **Automatic Bilingual Support (EN / IT)**: Automatically renders in **Italian** when WordPress is set to `it_*` and **English** for all other locales.
- **OS-Adaptive Light / Dark UI**: Respects `prefers-color-scheme` automatically or allows manual Light/Dark override.
- **Self-Cleaning Audit Log**: Redacts sensitive URL query parameters/credentials before persisting and prunes old entries automatically by TTL and row limit.
- **Native WordPress GitHub Updates**: Integrates cleanly into **WordPress Admin → Plugins** and **Dashboard → Updates** via `PeopleInside/WP-Sentinel-Link-Guard` GitHub Releases (no custom update UI clutter).

---

## Security Architecture

- **SSRF Protection**: All outbound probes use `wp_safe_remote_request()` with `reject_unsafe_urls => true` and private/reserved IPv4/IPv6 DNS validation.
- **SQL Injection Prevention**: Dedicated custom tables (`slg_links`, `slg_exceptions`, `slg_logs`) accessed strictly via `$wpdb->prepare()`.
- **CSRF & Capability Enforcement**: Every admin action and REST route (`sentinel-link-guard/v1`) requires `manage_options` and valid WordPress nonces.
- **Concurrency Mutex**: Transient lock prevents overlapping manual and WP-Cron scans.
- **Clean Uninstall**: `uninstall.php` removes all custom tables, options, transients, and scheduled hooks upon deletion.
- **Security Policy**: Vulnerability reporting guidelines are published in [SECURITY.md](SECURITY.md).

---

## Installation

1. Download `sentinel-link-guard.zip` from the [Releases](https://github.com/PeopleInside/WP-Sentinel-Link-Guard/releases) page.
2. Open **WordPress Admin → Plugins → Add New → Upload Plugin** and install the ZIP archive.
3. Activate **Sentinel Link Guard** and click **Settings** in the Plugins list (or open **Link Guard** from the admin sidebar).

Future updates published as GitHub Releases appear natively inside **WordPress Admin → Plugins** and **Dashboard → Updates**.

---

## Disclaimer

This software is provided **"as is"**, without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose, and non-infringement. Always test new plugins in a staging environment and maintain full backups of your WordPress database and files before deploying to production. The author (**peopleinside**) and contributors are not liable for any damages, missed notifications, or third-party rate limits resulting from automated HTTP link verification.
