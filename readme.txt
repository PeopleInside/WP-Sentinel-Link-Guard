=== Sentinel Link Guard ===
Contributors: peopleinside
Donate link: https://github.com/PeopleInside/WP-Sentinel-Link-Guard
Tags: broken links, link checker, seo, security, wp-cron, github-updater
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.1.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Production-hardened broken link monitor for WordPress 7.2 with timeout-free chunked scanning, multi-hour/day re-confirmation, exceptions manager, default dashboard widget, and native GitHub auto-updates.

== Description ==

Sentinel Link Guard eliminates the false positives common in local link checkers (such as blocked HEAD requests, OpenSSL 3.5 unexpected-EOF closes, IPv6 blackhole timeouts, or Cloudflare/Akamai/Meta anti-bot challenges) by combining:

* **Timeout-Free Chunked Scanning**: Indexes 100% of published posts, pages, custom post types, excerpts, and custom navigation menu links, verifying them in 18-second time-budgeted chunks via WP-Cron continuation and real-time REST progress polling.
* **Anti-False-Positive Verification Pipeline**: Negotiates HTTP/2 over TLS, sends clean Chrome browser headers with full `HEAD -> GET` fallback (on all 4xx/5xx including 404/502 without `Range` header rejections), handles OpenSSL 3.5 unexpected EOF cleanly, retries timeouts over IPv4, and tests `http:// -> https://` upgrades.
* **Multi-Hour / Multi-Day Re-Confirmation**: First failures enter a `pending_recheck` state. Email reports are sent via `wp_mail()` only after the link fails consecutively across your configured time window (e.g., 24h, 48h, or 72h).
* **Manual Pending Recheck**: Re-verify all `pending_recheck` and `confirmed_broken` links immediately on demand from Overview, Detected Links, or the Dashboard Widget.
* **WordPress Dashboard Widget**: Enabled by default in settings, displaying real-time scan progress, last completed scan timestamp, and next scheduled WP-Cron run.
* **Intuitive Exceptions Manager**: Ignore exact URLs, domains/subdomains, safe wildcard patterns (anti-ReDoS), or specific HTTP status codes.
* **Automatic IT / EN Localization**: Displays Italian automatically when WordPress is set to `it_*` and English for all other locales.
* **Adaptive OS Light / Dark Theme**: Automatically respects `prefers-color-scheme` or lets administrators lock Light/Dark mode.
* **Self-Cleaning Audit Log**: Sanitizes credentials/tokens from URLs before storing and prunes logs automatically by retention days and row cap.
* **Native WordPress GitHub Updates**: Integrates seamlessly with WordPress's built-in Plugins & Updates screens via `PeopleInside/WP-Sentinel-Link-Guard` Releases.

== Installation ==

1. Download `sentinel-link-guard.zip` from the latest GitHub Release.
2. In WordPress Admin, navigate to **Plugins -> Add New -> Upload Plugin** and upload the ZIP archive.
3. Activate **Sentinel Link Guard** and click **Settings** directly from the Plugins list or open **Link Guard** in the sidebar.

== Frequently Asked Questions ==

= Why did other local scanners report false positives while Sentinel Link Guard does not? =
Many servers and CDNs return `403`/`405` to `HEAD` requests, block bot User-Agents, or reject plain port-80 connections. Sentinel Link Guard sends clean browser headers, falls back to `GET` with `Range: bytes=0-16383` and HTTPS checks, detects WAF headers, throttles per domain, and waits for multi-hour re-confirmation before alerting.

= Will it time out on sites with thousands of links? =
No. Each scan pass operates inside an 18-second PHP execution budget and seamlessly resumes via `slg_continue_scan_hook` (WP-Cron) or live REST polling until 100% of indexed links are verified.

== Changelog ==


= 1.1.8 =
Security & stability release: stronger SSRF protection (IPv6, AAAA, DNS pinning), updater package validation, exception-rule validation, atomic scan lock, fix for a fatal error when sending email reports, race-free progress state, safer time budget, better link extraction. See CHANGELOG.md.
= 1.1.7 =
* **Customizable Re-Confirmation Window (Presets + Custom)**: Choose `24h`, `48h`, `72h`, `7 days`, `14 days`, `30 days`, or a custom duration (`hours`/`days`, up to 90 days / 2160h) in Settings before a link is flagged as confirmed broken and emailed.
* **Dynamic Info Boxes in Pending, Confirmed & Unverified Views**: Clearly explains how re-confirmation works, active scan frequency + next run, pass/fail outcomes, and explicitly highlights custom re-confirmation periods, plus per-row elapsed waiting timers (`attesa: X / Y`).
* **Dedicated Guide Tab**: Added an integrated IT/EN **Guide** tab showing active settings, the difference between *Unverified*, *Pending recheck*, and *Confirmed broken*, the complete re-confirmation lifecycle, and all link statuses.
* **Guided Exceptions & Permanent/Temporary Controls**: Upgraded the **Exceptions** tab with a creation guide, dynamic hints/examples per rule type, explicit **Permanent** vs **Temporary** duration controls, reason column, expiration badges, immediate `exact_url` sync, and automatic restoration on disable/delete. Renamed row action **Timed ignore** to **Add to exceptions**.
* **Clean Scan Logs (No Progress Spam)**: Removed per-chunk `Scan in progress` percentage entries so Scan Logs only show start, completion, manual stops, alerts, errors, and exception actions (legacy intermediate rows are cleaned on upgrade).
* **Optional Dedicated Pending Recheck Cron**: Keeps *At the next scheduled full scan* as default, with an optional lightweight WP-Cron schedule (`every 6h`, `12h`, `24h`, `48h`) that checks only `pending_recheck` links (0 HTTP requests when none are pending) so shorter windows work even with weekly full scans.
* **Timing Clarity & Highlighted Settings Links**: Shows clear warnings when the confirmation window is shorter than the scan/recheck interval (live preview in Settings). Clicking **Edit settings** from Overview/Pending/Guide scrolls to and highlights the exact row to change.
* **Full IT / EN Localization Polish**: Translated link status labels in Overview/Detected Links tables and localized exception form example placeholders (`example.com` vs `esempio.com`).
* **Previously Reported Reminder in Emails & Guide FAQ**: New broken-link alert emails now include already-reported links below in a muted gray reminder box (with original report date, never triggering standalone repeat emails or resetting cooldowns). Added a bilingual FAQ section in the **Guide** tab explaining email deduplication, scan/recheck timing, languages, exceptions, and clean logs.
* **Unsaved Settings Warning**: Displays a sticky **Save settings** bar, an in-page confirmation dialog when switching tabs/links, and a browser leave warning if Settings are modified without saving.
* **Readable Email Durations**: HTML reports now format confirmation windows naturally (e.g., *7 days (168 hours)*).

= 1.1.6 =
* **Automatic Removed/Replaced Link Pruning**: Hooks `save_post`, `before_delete_post`, `wp_trash_post`, `transition_post_status`, and `wp_update_nav_menu_item` to re-index and prune old links immediately when posts are edited, replaced, unpublished, or deleted—plus orphan pruning in full scans and before rechecks.
* **Eliminated False `10002ms` Timeouts on Working Sites**: Upgraded HTTP/cURL probing with a direct IPv4 Chrome-browser probe (`probe_direct_browser_curl`) and automatic/manual **Browser Reachability Verification** (`POST /sentinel-link-guard/v1/browser-verify`) so sites blocking server IPs while opening normally in browsers move to `waf_protected` (`Browser (IP block)`) without false alarms, while true dead DNS (`cURL error 6`) or HTTP `4xx/5xx` errors are still caught.
* **Strict 6-Month Email Cooldown (`4320h` Minimum)**: Ensures the same broken link (URL + post) is never emailed twice within at least 6 months (`slg_email_history` persistent tracking + automatic migration of legacy cooldown settings).
* **Adaptive Dark/Light HTML Emails & Test Email Button**: Upgraded email reports with neutral styling and `prefers-color-scheme: dark` support, plus a **Send test email** button in Settings (`POST /sentinel-link-guard/v1/test-email`) delivering a safe simulation email with working example links.
* **Customizable Per-Link Timed Ignore**: Added **Ignore...** controls on every link row (`24h`, `7d`, `30d`, `90d`, `6 months`, `Forever`, or custom hours/days/months) and optional expiration duration in Exceptions (`expires_at`).
* **PHP 8.5 Requirement**: Raised `Requires PHP` header and updater metadata to `8.5`.

= 1.1.5 =
* **Exact Source Location, Public Link & Direct Editor Link**: Added `Dove si trova / Correggi` (`Location / Fix`) columns across Overview and Detected Links (for all link statuses: healthy, WAF protected, pending recheck, confirmed broken, unverified, ignored) showing the post/page/menu title, anchor text, public permalink (`View public`), and direct WordPress editor link (`Edit in editor`), plus search filtering by article title.
* **Actionable HTML Email Reports**: Email notifications now explicitly report both `Broken link: <url>` and `Source: <article title>` with the clickable public article URL, printed permalink, and direct WordPress editor link.
* **Dedicated Verify Unverified Queue**: Removed the misplaced *Recheck pending* button from the **Unverified** tab and added a dedicated **Verify X unverified links now** action (`POST /sentinel-link-guard/v1/verify-unverified`) with real-time progress bar and Stop control.

= 1.1.4 =
* **Anti-False-Positive HTTP Engine Upgrade**: Uses the authentic WordPress User-Agent as primary probe (fixing OpenSSL 3.5 unexpected-EOF and HTTP 502 rejections on SiteGround/CDN edges caused by TLS-fingerprint mismatches against spoofed Chrome+`Sec-Fetch-*` headers), with automatic clean Desktop Browser and Link-Preview UA fallbacks when an origin explicitly restricts WordPress UAs.
* **Fast IPv4 Timeout Recovery**: When `HEAD` times out, immediately switches to `GET` over IPv4 (`CURL_IPRESOLVE_V4`) with the full remaining URL budget (`15s` cap), resolving recurring `6002ms` slow-TTFB / IPv6 timeout false alarms.
* **Vercel Security Checkpoint WAF Detection**: Recognizes `x-vercel-mitigated`, `x-vercel-challenge-token`, `x-vercel-id`, and `server: vercel` challenges (`HTTP 429`/`403`) as `waf_protected`.
* **Clickable Overview & Widget Metrics + Filter Bar**: Clicking any metric card (e.g., *WAF protected*, *Pending recheck*, *Healthy*, *Confirmed broken*) now opens **Detected Links** pre-filtered to that exact status, complete with search, a full `LIMIT 5000` view, and an explanation banner on how `waf_protected` links are handled and re-verified.
* **1, 2, 3 Row Numbering**: Added sequential `#` numbering to Detected Links, Scan Logs (with level filter tabs), and Overview tables so row counts match KPI statistics 1:1.

= 1.1.3 =
* **Critical Bugfix**: Removed the `CURLOPT_HEADERFUNCTION` hook on WordPress's shared cURL handle (`http_api_curl`) that prevented WordPress core from parsing HTTP response headers in v1.1.2 (`Missing header/body separator` false errors) and removed forced HTTP/2 negotiation (`cURL error 92: PROTOCOL_ERROR`), defaulting cleanly to HTTP/1.1.
* Added automatic database self-healing on upgrade from v1.1.2 so links falsely marked with `Missing header/body separator` or `cURL error 92` and any stalled running state reset cleanly to `unverified` / `idle`.
* Added an isolated standalone OpenSSL 3.5 unexpected-EOF fallback (`probe_tls_eof_fallback`) with SSRF validation on every redirect hop, strictly separate from WordPress's HTTP API handle, plus a hard 10-second total cap per URL so unreachable hosts never stall scans at 99%.
* Added full manual **Stop scan / Stop** buttons (`POST /sentinel-link-guard/v1/stop`) across the Admin header, Overview progress bar, Detected Links tab, and Dashboard Widget to interrupt active full scans or pending rechecks immediately.
* Upgraded **Recheck pending links** with real-time progress counters (`X / Y (%)`), live database flushes, and a clear dismissible completion summary banner & log entry showing healthy, WAF-protected, and still-pending counts.

= 1.1.2 =
* Set minimum required and tested WordPress version to 7.2 across plugin headers, updater metadata, and documentation.
* Fixed OpenSSL 3.5 `cURL error 56: unexpected eof while reading` false positives by negotiating HTTP/2, capturing valid `2xx/3xx` response headers before abrupt socket closes, and retrying HTTP/1.1 without response-size truncation.
* Fixed `HEAD -> GET` fallback to retry on ALL non-2xx/3xx codes (including `404` on SPAs/shortlinks and `502`) and removed the `Range` header from primary GET probes (preventing Meta/CDN `HTTP 400` errors).
* Added automatic IPv4 retry (`CURL_IPRESOLVE_V4`) on `cURL error 28` timeouts and SSRF-validated manual redirect tracing when WordPress rejects valid redirect targets.
* Expanded WAF/anti-bot detection (`x-fb-*`, `proxygen`, Amazon/CDN headers) with failure-counter reset and added chunked cursor pagination to `Recheck pending links`.

= 1.1.1 =
* Fixed initial link status: newly indexed links start as `unverified` instead of `healthy` so Overview and Dashboard counters stay accurate during scans.
* Added real-time REST `/status` polling and automatic stalled-cron continuation so progress bars and KPI counters update live across page refreshes.
* Added manual **Recheck pending links** button and REST endpoint (`/recheck-pending`) to immediately re-verify `pending_recheck` and `confirmed_broken` URLs.
* Improved HTTP probe anti-false-positive engine with standard Chrome User-Agent, 4s HEAD timeout, and automatic `http://` to `https://` fallback check.
* Removed custom GitHub update button from Overview so plugin updates are managed exclusively through WordPress's native Plugins/Updates screens.
* Added `SECURITY.md` vulnerability reporting policy.

= 1.1.0 =
* Added chunked multi-pass scanner across all public post types, excerpts, and nav menu items to scan 100% of site links without PHP timeouts.
* Added live scan progress indicators in Dashboard Widget, Overview, Settings, and Scan Logs; `last_scan_at` now updates only when a full cycle completes.
* Redesigned default landing screen (`Overview`) with KPI metrics, active scan progress, and recent activity.
* Added native GitHub Releases auto-updater (`SLG_Updater`) targeting `PeopleInside/WP-Sentinel-Link-Guard`.
* Updated plugin author to `peopleinside` and added GitHub Actions release workflow.

= 1.0.1 =
* Fixed PHP 8.0/8.1 union type compatibility and regex quote escaping in `SLG_Scanner`.
* Added automatic Italian/English localization (`SLG_I18n`).
* Added direct Settings link in WordPress Plugins action links.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.1.7 =
Adds preset and custom re-confirmation windows (up to 90 days), dynamic info boxes on Pending/Confirmed/Unverified tabs, a full bilingual Guide tab, guided Permanent/Temporary Exceptions management, renames "Timed ignore" to "Add to exceptions", and cleans Scan Logs to record only start/end/errors/actions (no per-chunk percentages).

= 1.1.6 =
Requires PHP 8.5+. Automatically prunes removed/replaced links when posts are saved or rechecked, eliminates false 10002ms IP-block timeouts via Browser Verification, enforces a strict 6-month (4320h) minimum email cooldown per broken link, and adds customizable timed Ignore buttons per link.

= 1.1.5 =
Adds exact source location (article/page/menu), public link, and direct WordPress editor link across all link tabs and HTML email reports, and introduces a dedicated Verify Unverified Links button (removing the misplaced pending recheck button from the Unverified tab).

= 1.1.4 =
Fixes remaining SiteGround TLS EOF/502, slow-TTFB IPv6 6002ms timeout, and Vercel HTTP 429 false alarms, adds clickable Overview/Widget stats opening filtered Detected Links, WAF status explanation, and 1, 2, 3 row numbering in Links and Logs.

= 1.1.3 =
Critical fix for v1.1.2: resolves the cURL header callback conflict (`Missing header/body separator`) and HTTP/2 `cURL error 92`, automatically heals affected links on upgrade, adds Stop buttons for all scans/rechecks, and adds live progress + clear completion summaries to pending link rechecks.

= 1.1.2 =
Sets minimum tested WordPress version to 7.2 and eliminates false pending_recheck alerts caused by OpenSSL 3.5 unexpected EOF, HEAD-only 404/502 rejections, IPv6 blackholes, and Meta/CDN anti-bot HTTP 400 blocks.
