# Changelog

All notable changes to **Sentinel Link Guard** will be documented in this file.

## [1.1.7] - 2026-12-18
### Added
- **Preset & Custom Re-Confirmation Window**: Upgraded `confirmation_window_hours` in Settings with quick presets (`24h`, `48h`, `72h`, `7 days`, `14 days`, `30 days`) plus a `Custom...` duration control (`hours` / `days`, up to `90 days / 2160 hours`), live preview, and `confirmation_window_is_custom` tracking.
- **Contextual Pending / Confirmed / Unverified Info Boxes**: Added dynamic explanation banners inside `Pending recheck` (explaining active window and explicitly flagging custom periods, automatic scan frequency + next scheduled run, and pass vs fail outcomes), `Confirmed broken`, and `Unverified`, plus elapsed wait timers under each pending link row.
- **Dedicated Guide Tab (`tab=guide`)**: Added a bilingual (`IT/EN`) in-plugin Guide explaining live active configuration, the difference between `Unverified`, `Pending recheck`, and `Confirmed broken`, the full re-confirmation lifecycle, all link statuses, browser timeout verification, and email cooldown.
- **Guided Permanent & Temporary Exceptions UI**: Added a step-by-step creation guide box, dynamic placeholders/hints per rule type (`domain`, `exact_url`, `pattern`, `status_code`), explicit `Permanent` vs `Temporary` duration controls (presets + custom hours/days/months), reason column, status badges (`Permanent`, `Temporary`, `Expired`), and empty-state guidance inside the **Exceptions** tab.
- **Optional Dedicated Pending Recheck Schedule (`pending_recheck_schedule`)**: Kept **At the next scheduled full scan** (`next_scan`) as the default, and added an optional lightweight WP-Cron interval (`every_6_hours`, `every_12_hours`, `daily`, `every_2_days`) that rechecks *only* `pending_recheck` links (making 0 HTTP requests when none are pending) so shorter windows (e.g. `48h`) are honored even with weekly full scans.
- **Clear Timing Warnings & Highlighted Settings Anchors**: Added unified IT/EN timing warnings across Overview, Pending Recheck, Settings (live JS preview), and Guide whenever the re-confirmation window is shorter than the scan/recheck interval. Clicking **Edit settings** from Overview/Pending/Guide scrolls smoothly to `#slg-reconfirm-setting` or `#slg-reconfirm-schedule-setting`, highlights the exact row, and focuses the control.
- **Previously Reported Reminder Section in Emails**: When a new confirmed broken link triggers an email report, any already-reported `confirmed_broken` links within the cooldown window are now listed below in a muted gray **Previously reported** reminder box (with original report dates) without resetting their cooldown or triggering standalone repeat emails.
- **Guide FAQ Section (`#slg-guide-faq`)**: Added bilingual FAQ cards covering email deduplication/reminders, weekly-scan vs 48h re-confirmation timing, automatic IT/EN localization, permanent/temporary exceptions, and clean logs.
- **Unsaved Settings Warning**: Detects unsaved edits on the Settings tab (`IT/EN`), displaying a sticky warning bar with a direct **Save settings** button, an in-page confirmation modal when clicking tabs/links before saving, and a native `beforeunload` warning when closing or refreshing the page.

### Changed
- **Renamed "Timed ignore" to "Add to exceptions"**: Updated all inline row actions, banners, logs, and documentation (`Ignora a tempo` → `Aggiungi alle eccezioni`), with clear `Permanent` and `Temporary` options.
- **Immediate Exception Sync**: Adding an `exact_url` exception immediately marks matching links as `ignored`; disabling or deleting an exception restores unmatched ignored links back to `unverified` for re-checking.
- **Clean Scan Logs**: Removed noisy per-chunk `Scansione in corso` / `Scan in progress` percentage log entries so Scan Logs only record scan start, completion, manual stops, alerts, errors, and actions (and purges legacy intermediate rows on upgrade).
- **Human-Readable Durations in Emails**: Updated `SLG_Mailer::build_html_report()` to display readable durations (e.g. `7 days (168 hours)` instead of `168 hours`).
- **Complete IT / EN Localization Polish**: Localized link status labels in Overview and Detected Links tables (`SLG_I18n::format_link_status()`) and localized exception example placeholders (`example.com`, `/page`, `/archive/*` in English vs `esempio.com`, `/pagina`, `/archivio/*` in Italian).

## [1.1.6] - 2026-12-18
### Added
- **Live Post/Menu Sync & Orphan Pruning**: Hooks `save_post`, `before_delete_post`, `wp_trash_post`, `transition_post_status`, and `wp_update_nav_menu_item` to remove deleted/replaced URLs immediately, plus full orphan cleanup during indexing and pre-sync before `recheck_pending()` / `verify_unverified()`.
- **Browser Reachability Verification for Server Timeout False Positives**: Added `probe_direct_browser_curl()`, `SLG_Scanner::get_browser_verify_candidates()`, and `POST /sentinel-link-guard/v1/browser-verify` so working sites returning `cURL error 28: Connection timed out after 10002 milliseconds` due to shared-hosting IP blocking are verified directly from the admin browser and preserved as `waf_protected` (`Browser (IP block)`), while dead DNS (`cURL error 6`) and HTTP `4xx/5xx` still fail reliably.
- **Adaptive Neutral Light/Dark HTML Emails & Settings Test Email**: Upgraded `SLG_Mailer::build_html_report()` with `prefers-color-scheme: dark` neutral styling and added `SLG_Mailer::send_test_email()` (`POST /sentinel-link-guard/v1/test-email`) + **Send test email** button in Settings to send a safe simulation email with working example links.
- **Customizable Per-Link Timed Ignore**: Added `expires_at` to `wp_slg_exceptions`, `SLG_Exceptions::add_temporary_url_ignore()`, `SLG_Exceptions::reactivate_expired_rules()`, `POST /sentinel-link-guard/v1/ignore-link`, and per-row **Ignore...** presets (`24h`, `7d`, `30d`, `90d`, `6 months`, `Forever`, or custom duration).

### Changed
- **Minimum 6-Month Email Cooldown**: Raised `email_cooldown_hours` minimum and default to `4320` hours (180 days) and backed it with persistent `slg_email_history` SHA-256 tracking so the same broken link is never emailed twice within 6 months.
- **PHP 8.5 Requirement**: Updated `Requires PHP` to `8.5` across plugin header and `SLG_Updater` metadata.

## [1.1.5] - 2026-12-17
### Added
- **Source Context Across All Link Views**: Added `SLG_Database::get_link_source_context()` and the `Location / Fix` column in Overview and Detected Links (all statuses: `healthy`, `waf_protected`, `pending_recheck`, `confirmed_broken`, `unverified`, `ignored`) displaying post type, title, anchor text, public permalink (`View public`), and direct editor URL (`Edit in editor`). Detected Links search now also matches post titles.
- **Public Source Links in Email Reports**: Updated `SLG_Mailer::build_html_report()` so every reported link clearly lists `Broken link: <url>`, `Source: <title>` linked to the public article URL, the explicit public URL, and a direct editor link.
- **Dedicated Unverified Links Verification**: Added `SLG_Scanner::verify_unverified()` and `POST /sentinel-link-guard/v1/verify-unverified` with a contextual **Verify unverified links now** button inside the `unverified` filter tab, live progress bar, and Stop button.

### Fixed
- **Contextual Action Bar in Detected Links**: Removed the misplaced *Recheck pending links* button when viewing `unverified`, `healthy`, `waf_protected`, or `ignored` tabs, and prevented full-scan polling from hijacking `unverified` queue runs.

## [1.1.4] - 2026-12-17
### Fixed
- **SiteGround / Edge TLS-Spoofing False Errors**: Replaced primary `Chrome/131` + `Sec-Fetch-*` probe headers with authentic WordPress User-Agent (`WordPress/<version>; <home_url>`), eliminating OpenSSL 3.5 unexpected-EOF (`cURL error 56`) and `HTTP 502` rejections on strict CDN/WAF edges, followed by clean Browser UA and `facebookexternalhit/1.1` fallbacks when needed.
- **Slow TTFB / IPv6 `6002ms` Timeouts**: When `HEAD` times out, `SLG_Scanner::probe_url_anti_false_positive()` now jumps straight to `GET (IPv4)` using a `15s` per-URL cap instead of re-stalling on the default IP stack and skipping IPv4 recovery.
- **Vercel Security Checkpoint Detection**: Expanded `is_waf_or_antibot_response()` to detect Vercel bot challenges (`x-vercel-mitigated`, `x-vercel-challenge-token`, `x-vercel-id`, `server: vercel`).
- **Database Self-Healing**: Automatically resets links previously flagged by unexpected EOF, `6002 milliseconds` timeouts, or `HTTP 429`/`502` edge challenges to `unverified` on upgrade.

### Added
- **Clickable Metric Cards & Category Filtering**: Clicking any stat card on Overview or the WordPress Dashboard Widget opens **Detected Links** filtered to that status (`all`, `healthy`, `waf_protected`, `pending_recheck`, `confirmed_broken`, `unverified`, `ignored`) with search, full-site `LIMIT 5000` listing, and a clear explanation of `waf_protected` lifecycle.
- **Sequential `#` Row Numbering & Log Level Filters**: Added `1, 2, 3...` row numbering across Detected Links, Scan Logs (up to 500 rows with `ALL/INFO/WARN/ALERT/ERROR` filter tabs), and Overview tables.

## [1.1.3] - 2026-12-17
### Fixed
- **Critical HTTP Transport Regression**: Removed `CURLOPT_HEADERFUNCTION` from `http_api_curl` so WordPress core's `WpOrg\Requests\Transport\Curl` header buffer is never overwritten (`Missing header/body separator` on healthy URLs).
- **HTTP/2 Protocol Errors**: Switched primary probes cleanly to HTTP/1.1 (`'httpversion' => '1.1'`) without forced `CURL_HTTP_VERSION_2TLS` or truncated `HEAD` bodies, eliminating `cURL error 92: PROTOCOL_ERROR`.
- **99% Chunk Stall**: Capped per-URL retry budget at `10s` inside `SLG_Scanner::probe_url_anti_false_positive()` and flushed `scan_processed_links` every 3 URLs so live progress never freezes near completion.
- **Database Self-Healing**: On upgrade to `1.1.3`, `SLG_Database::install()` automatically resets rows corrupted by `Missing header/body separator` or `cURL error 92` back to `unverified` and clears stalled `running` states.

### Added
- **Manual Stop Control**: New `POST /sentinel-link-guard/v1/stop` endpoint, `SLG_Scanner::stop_scan()`, cross-worker `slg_stop_flag` check, and **Stop scan** buttons across Overview, Detected Links, Header, and Dashboard Widget.
- **Live Pending Recheck Progress & Completion Notice**: `SLG_Scanner::recheck_pending()` now streams real-time `X / Y (%)` progress, supports interruption, and displays a dismissible completion summary breakdown (`healthy`, `WAF protected`, `still pending/broken`) both in UI and logs.

## [1.1.2] - 2026-12-17
### Changed
- Raised minimum required and tested WordPress version to **7.2** across plugin headers, updater metadata, and documentation.
- Upgraded `SLG_Scanner` HTTP pipeline: enabled HTTP/2 over TLS, OpenSSL 3.5 unexpected-EOF status capture + HTTP/1.1 retry, full `HEAD -> GET` fallback across all `4xx/5xx` responses (including `404` and `502`) without `Range` header errors, IPv4 timeout recovery, and SSRF-validated manual redirect tracing.
- Expanded WAF/anti-bot signature detection (`x-fb-debug`, `x-fb-r`, `proxygen`, Amazon/Cloudflare/Akamai headers) and ensured `waf_protected` resets failure counters.
- Added chunked `after_id` cursor pagination to `SLG_Scanner::recheck_pending()` so manual rechecks never time out on large pending queues.

## [1.1.1] - 2026-12-17
### Added
- Real-time `GET /sentinel-link-guard/v1/status` REST polling and automatic stalled-cron continuation so progress bars and KPI counters update live across page refreshes.
- Manual **Recheck pending links** button and `POST /sentinel-link-guard/v1/recheck-pending` endpoint for immediate verification of `pending_recheck` and `confirmed_broken` URLs.
- Truthful `unverified` status for newly indexed links (migrating previously unchecked rows automatically on upgrade).
- Exact HTTP error diagnostics displayed under the status column in Overview and Detected Links tables.
- GitHub Security Policy (`SECURITY.md`) enabling responsible vulnerability disclosure.

### Changed
- Improved HTTP verification in `SLG_Scanner`: standard Chrome User-Agent without bot markers, 4-second `HEAD` timeout, `503` fallback trigger, `GET Range: bytes=0-16383`, and automatic `http:// -> https://` upgrade probing.
- Prioritized `unverified` and `healthy` links ahead of slow timeouts inside scan chunks so single failing hosts never block overall scan progress.
- Removed the custom GitHub update banner/button from Overview so updates are managed natively via WordPress Plugins & Updates screens.

## [1.1.0] - 2026-12-17
### Added
- Native GitHub Releases auto-updater (`SLG_Updater`) targeting `PeopleInside/WP-Sentinel-Link-Guard`.
- Automated GitHub Actions release workflow (`.github/workflows/release.yml`) producing `sentinel-link-guard.zip`.
- Dedicated **Overview** landing screen (`admin.php?page=sentinel-link-guard`) with KPI metrics, live scan progress, and recent logs.
- Live chunked scan progress indicators across Dashboard Widget, Overview, Settings, and Scan Logs.

### Fixed
- Removed 100-post indexing cap and single-batch scan cutoff so 100% of published posts, pages, custom post types, excerpts, and custom menu links are indexed and scanned across time-budgeted 18s chunks without PHP timeouts.
- Updated `last_scan_at` timestamp to record only when an entire scan cycle reaches 100% completion.

## [1.0.1] - 2026-12-17
### Added
- Automatic Italian / English language detection via `SLG_I18n`.
- Direct **Settings / Impostazioni** action link in the WordPress Plugins list.

### Fixed
- Replaced PHP 8.2-only `true|WP_Error` union type with `bool|WP_Error` for PHP 8.0/8.1 compatibility.
- Fixed regex quote escaping in `SLG_Scanner` HTML anchor extraction.

## [1.0.0] - 2026-12-17
### Added
- Initial production release with `HEAD -> GET Range` anti-false-positive verification, persistence window, exceptions manager, default dashboard widget, OS light/dark UI, and self-cleaning audit logs.
