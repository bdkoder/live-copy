# Skill: Admin Settings & Reporting

React-based admin panel under **Settings → Live Copy** + analytics backed by a custom DB table.

## Stack

- React 18 + Vite + Tailwind (in `admin/`)
- Single bundle output: `admin/build/app.js` + `admin/build/style.css`
- Mounts into `<div id="live-copy-admin-root">` rendered by `Live_Copy_Settings::render_page()`
- All data via REST (`live-copy/v1`) with `X-WP-Nonce` auth

## Build

```bash
npm run build:admin      # from plugin root: installs admin deps + vite build
# or inside admin/:
cd admin && npx vite build      # production
cd admin && npx vite           # dev server
```

Output committed to `admin/build/` so the shipped plugin needs no build step.

## PHP Classes

### `Live_Copy_Settings` (`includes/class-live-copy-settings.php`)
- `OPT_KEY = 'live_copy_settings'` — single option array
- Keys: `enable`, `visibility` (everyone|logged_in|editors), `show_copy_btn`, `show_download_btn`, `specific_section_mode`, `disable_on_mobile`, `help_url`, `ip_logging` (full|anonymized|none, default anonymized)
- `help_url` (`esc_url_raw`) feeds the frontend info icon; always localized to JS (the old cookie-conditional send broke under page caching — see `frontend-ui.md`)
- `is_enabled_for_current_user()` — visibility gate used by frontend enqueue
- `register_admin_page()` — `add_options_page`, hook = `settings_page_live-copy-settings`
- `enqueue_admin_assets($hook)` — loads React bundle on that hook only, localizes `liveCopyAdmin` (restUrl, nonce, settings)

### `Live_Copy_Rest` (`includes/class-live-copy-rest.php`)
Namespace `live-copy/v1` (admin routes `manage_options`; `/nonce` public):

| Route | Method | Auth | Returns |
|-------|--------|------|---------|
| `/settings` | GET | manage_options | current settings array |
| `/settings` | POST | manage_options | saves + returns settings |
| `/stats?days=N` | GET | manage_options | aggregate stats (N=0 all-time, else 1–3650) |
| `/stats/clear` | POST | manage_options | wipes history — **also requires `LIVE_COPY_ALLOW_CLEAR` constant** (else 403) |
| `/export?limit=N` | GET | manage_options | `{ rows, total }` — newest-first raw rows (default/cap 50000); client builds the CSV. `total` lets the UI flag a truncated export |
| `/import` | POST | manage_options | `{ rows: [...] }` (≤ `IMPORT_MAX_ROWS` = 2000 per request) → `{ inserted, duplicate, expired, invalid }` |
| `/nonce` | GET | **public** | `{ nonce }` — fresh `el-live-copy-nonce`, no-cache |

`canClear` (= `defined('LIVE_COPY_ALLOW_CLEAR') && LIVE_COPY_ALLOW_CLEAR`) is passed to the admin app via `liveCopyAdmin`; the Clear button is hidden (shown locked) unless set. Server enforces it too. IP logging respects the `ip_logging` setting (`wp_privacy_anonymize_ip` for anonymized; empty for none).

`/nonce` is intentionally public so cached-page copy/download can recover a valid CSRF token (`nocache_headers()` + `Cache-Control: no-store`).

### `Live_Copy_DB` (`includes/class-live-copy-db.php`)
Custom table `{prefix}live_copy_history`:

| Column | Type | Note |
|--------|------|------|
| `id` | bigint PK | |
| `page_id` | bigint | indexed |
| `page_slug` | varchar(200) | stored at action time |
| `section_id` | varchar(100) | Elementor element ID |
| `action_type` | varchar(20) | `copy` \| `download`, indexed |
| `user_id` | bigint nullable | |
| `ip_address` | varchar(45) | `REMOTE_ADDR`, per `ip_logging` setting |
| `created_at` | datetime | UTC, indexed |

- `create_table()` — `dbDelta`, run on `register_activation_hook`
- `maybe_upgrade()` — runs on `plugins_loaded` per site: version-compares the table AND ensures the prune cron is scheduled (covers multisite subsites the activation hook never touched)
- `log(...)` — `$wpdb->insert`; `get_ip()` returns `''` (none), masked (anonymized, `wp_privacy_anonymize_ip`), or raw (full) per setting
- `get_stats($days)` — returns `totals`, `top_pages`, `top_sections`, `daily`, `unique_pages`, `unique_sections`. All queries `$wpdb->prepare`'d.
- `prune($days = RETENTION_DAYS)` — deletes rows older than the window, `PRUNE_BATCH` (5000, filter `live_copy_prune_batch`) at a time. `RETENTION_DAYS = 180`. A full batch schedules `CRON_CONTINUE_HOOK` a minute out and keeps draining, so one run never locks the table on a big backlog.
- `clear_all()` — deletes every row (Reports → Clear data). Returns count.
- `get_all_rows($limit)` — newest-first rows for CSV export (capped 50000).
- `count_rows()` — total row count, so the UI can say when an export hit the cap.
- `import_rows($rows)` — merges exported rows back in. Additive + idempotent; returns `{inserted, duplicate, expired, invalid}`.

**Import merge rules** (`import_rows` / `sanitize_import_row` / `row_signature`):
- The CSV `id` is **ignored** — AUTO_INCREMENT assigns new ids, so imported rows can never collide with existing ones.
- Rows have no natural unique key, so dedupe is a value signature: `page_id|section_id|action_type|user_id|ip_address|created_at`. NULL/0 user ids and NULL/'' IPs normalise to the same key. `page_slug` is excluded so a renamed slug doesn't resurrect an already-imported event.
- Only the `created_at` range being imported is loaded for comparison, keeping the dedupe query bounded. The signature set also grows as rows are queued, so duplicate lines *inside* one file are caught.
- `created_at` must match `Y-m-d H:i:s` or the ISO `T` variant and pass `checkdate()`; `strtotime()` is deliberately not used (it would guess, and shift the timezone). Values are treated as UTC, matching `log()`'s `current_time('mysql', true)`.
- Rows older than `RETENTION_DAYS` are rejected as `expired` — the next prune run would delete them anyway.
- Inserts are multi-value, `IMPORT_INSERT_CHUNK` (250) rows per statement. `user_id` uses a literal `NULL` placeholder rather than `%d` so logged-out rows keep NULL parity with `log()`.

**Page URL/title are derived, not stored.** `get_stats()` enriches each `top_pages`/`top_sections` row via `add_page_links()` → `page_url` (`get_permalink`) + `page_title` (`get_the_title`). Deriving keeps links accurate after slug/permalink edits; deleted pages resolve to empty `page_url` (rendered non-clickable). `top_sections` query selects `page_id` so the section's page can be linked.

### Retention Cron (`live-copy.php`)
- Activation schedules daily `live_copy_prune_history` (`Live_Copy_DB::CRON_HOOK`); `maybe_upgrade()` re-ensures it per site (multisite-safe)
- `add_action(CRON_HOOK, [Live_Copy_DB::class, 'prune'])`, plus the same callback on `CRON_CONTINUE_HOOK` (`live_copy_prune_history_continue`) for batched draining. A separate hook is used so the one-off follow-up can never collide with the recurring daily event.
- Both hooks are cleared on deactivation and in `uninstall.php` — keep the hardcoded uninstall names in sync.
- Deactivation `wp_clear_scheduled_hook` (table + data kept)

### Uninstall (`uninstall.php`)
- **Data-safe by default.** Always clears the cron; deletes options + drops the table ONLY when `LIVE_COPY_ALLOW_CLEAR` is defined truthy (same opt-in as Clear data).
- Runs without plugin classes — table/option names are hardcoded; keep in sync.

## React Files (`admin/src/`)

```
index.jsx          mount into #live-copy-admin-root
App.jsx            tab nav: Settings | Reports
api.js             apiFetch wrapper (getSettings/saveSettings/getStats/clearStats/exportRows/importRows)
index.css          tailwind + .lc-card/.lc-btn/.lc-toggle helpers
tabs/Settings.jsx  toggles + visibility + IP-logging selects, REST save
tabs/Reports.jsx   stat cards + daily bar chart + top tables + filter + Export / Import CSV / Clear data
```

## Reporting UI (Reports tab)

- 4 stat cards: Total Copies, Total Downloads, Unique Pages, Unique Sections
- Daily stacked bar chart — **always last 30 days**, zero-filled by backend, bars flex to fill width (never scrolls), independent of the period filter. Buckets are **site-local days**: `created_at` is UTC, so `get_stats()` adds `wp_timezone()`'s offset inside `DATE(created_at + INTERVAL %d SECOND)` and zero-fills against the same local calendar. Grouping on raw UTC put everything before the offset onto the previous day's bar (6 hours' worth on a UTC+6 site). `CONVERT_TZ` is avoided — it needs MySQL timezone tables most shared hosts never load; a DST change inside the window can shift one boundary by an hour, which is acceptable here.
- Two tables: Top Pages (linked page), Top Sections (section_id + linked page)
- `PageLink` renders `page_title` (fallback slug/id) as a `target="_blank"` link to `page_url` with a `↗` glyph; non-clickable when url empty
- Period filter: 7 / 30 / 90 days / **All time** (All time = `days: 0`)
- **Export CSV** (always available) — fetches `/export`, builds the CSV client-side as a Blob download
- **Import CSV** (always available) — hidden `<input type="file">` behind a button; `csvToRows()` parses with a local RFC4180-ish `parseCsv` (quoted commas/newlines, BOM strip), drops the `id` column, requires `page_id`/`section_id`/`action_type`/`created_at` headers, then POSTs `/import` in `IMPORT_BATCH` (1000) chunks with a live progress line. Result summary reports inserted vs. skipped (duplicate / expired / invalid), then reloads stats.
- **Clear data** — shown only when `liveCopyAdmin.canClear`; otherwise rendered as a locked label with a tooltip pointing to the `LIVE_COPY_ALLOW_CLEAR` constant

### Why import exists
The history table lives in the site DB, so pushing a local DB over live wipes the live analytics. Export on live → push → import on live restores them. Import is additive and never deletes, so it needs no `LIVE_COPY_ALLOW_CLEAR` gate, and re-running the same file is a no-op.

### days=0 (All time) plumbing
- `getStats(0)` → REST `validate_callback` allows `>= 0`; callback uses `absint` (no `?: 30` falsy trap)
- `Live_Copy_DB::get_stats(0)` sets `$since = '1970-01-01 00:00:00'` so prepared queries stay unchanged
- Effective max history under All time is the 180-day retention window

## Security

- Every REST route gated by `current_user_can('manage_options')`
- Admin nonce = `wp_create_nonce('wp_rest')`, verified by WP core via `X-WP-Nonce`
- Settings save validates `visibility` + `ip_logging` against allowlists; all bools cast
- Stats `days` param `absint` + range-validated (0–3650; 0 = all time)
- Destructive ops double-gated by `LIVE_COPY_ALLOW_CLEAR` (server 403 + hidden UI)

## Behavior Notes

- `specific_section_mode` is **wired**: `Live_Copy` registers an `ellc_enable` switcher in the Elementor Advanced tab (section/column/container) and tags opted-in elements with class `ellc-enabled` via `elementor/frontend/before_render`. When the setting is on, JS attaches only to `.ellc-enabled` elements.
- History retention is **180 days** (`Live_Copy_DB::RETENTION_DAYS`), enforced by the daily `live_copy_prune_history` cron. To keep data longer, raise the constant; All-time reports are bounded by it.
