# Sentinel Link Guard for WordPress 7.2

![License](https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg)
![PHP](https://img.shields.io/badge/PHP-8.5%2B-777BB4.svg)
![WordPress](https://img.shields.io/badge/WordPress-7.2%2B-21759B.svg)
![GitHub Release](https://img.shields.io/github/v/release/PeopleInside/WP-Sentinel-Link-Guard?label=Release&sort=semver)

**Sentinel Link Guard** is a production-ready, security-hardened WordPress 7.2 plugin by **peopleinside** designed to detect broken links accurately—eliminating the false positives and timeouts common in legacy local link checkers.

---

**Sentinel Link Guard** is a production-ready, security-hardened WordPress 7.2 plugin by **peopleinside** designed to detect broken links accurately—eliminating the false positives and timeouts common in legacy local link checkers.

---

## Key Features

- **Full-Site Chunked Scanning (Zero Timeouts)**: Paginates through all published posts, pages, custom post types, excerpts, and custom menu links, verifying URLs in safe 18-second chunks with automatic WP-Cron continuation and real-time REST progress polling.
- **Anti-False-Positive HTTP/2 Engine**: Uses fast `HEAD` requests with full `GET` fallback on any `>= 400` response (including `404`/`502` without `Range` header rejections), OpenSSL 3.5 unexpected-EOF handling, IPv4 timeout retries, `http:// -> https://` upgrade checks, and CDN/WAF/anti-bot detection.
- **Customizable Multi-Hour / Multi-Day Re-Confirmation**: Transient outages remain in `pending_recheck` with live elapsed wait tracking. Choose presets (`24h`, `48h`, `72h`, `7d`, `14d`, `30d`) or a custom duration (up to 90 days / 2160h) in Settings before HTML email reports are dispatched via `wp_mail()`.
- **Pending Link Recheck (Next Scan, Dedicated Cron, or Manual)**: Defaults to rechecking pending links on the next scheduled full scan, with an optional lightweight dedicated cron (`6h`, `12h`, `24h`, `48h` — zero requests when none are pending), live timing warnings, and one-click manual recheck.
- **Built-In Guide Tab**: Explains active settings, the difference between `Unverified`, `Pending recheck`, and `Confirmed broken`, the full re-confirmation lifecycle, and all link statuses in Italian and English.
- **Default WordPress Dashboard Widget**: Enabled out-of-the-box, displaying live scan progress, last completed scan, next scheduled WP-Cron run, and quick actions.
- **Guided Permanent & Temporary Exceptions Manager**: Create permanent or auto-expiring temporary rules for exact URLs, domains/subdomains, safe wildcard patterns, or HTTP status codes—either from the guided **Exceptions** tab or via **Add to exceptions** on any link row.
- **Automatic Bilingual Support (EN / IT)**: Automatically renders in **Italian** when WordPress is set to `it_*` and **English** for all other locales.
- **OS-Adaptive Light / Dark UI**: Respects `prefers-color-scheme` automatically or allows manual Light/Dark override.
- **Clean, Self-Cleaning Audit Log**: Records scan start, completion, interruptions, alerts, errors, and actions (no per-chunk progress spam), redacts sensitive query tokens, and prunes old entries automatically by TTL and row limit.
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
