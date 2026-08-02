# Skill: Feature Plan & Roadmap

Gap analysis + prioritized build plan for Live Copy. Never mention competitor names in code, comments, or UI strings.

## Current State (v1.1.2)

Shipped:
- Frontend hover **Copy** button → clipboard (Clipboard API + `execCommand` fallback, honest success reporting)
- Frontend hover **Download** button → `.json` file (item 15, pulled forward)
- React admin panel under Settings → Live Copy (item 1)
- Permission controls: everyone / logged-in / editors (item 2)
- Mobile disable — **client-side only** (item 5); see the warning under item 5 below
- Hardened AJAX (item 6): nonce verify + cache-safe refresh, input allowlisting, post-status validation, `post_password_required()`, `current_user_can('read_post')` for private, and a per-IP rate limit (`live_copy_rate_limit` / `live_copy_rate_window`)
- Custom history table + Reports tab: copies/downloads, top pages, top sections, daily chart (bucketed in site time)
- Page slug + page ID stored per action
- CSV export **and import** — import is additive, deduped and idempotent, so analytics survive a local→live database push
- Batched history pruning (`live_copy_prune_batch` + `live_copy_prune_history_continue` follow-up cron)
- Per-section enable toggle wired (item 3 — Elementor Advanced-tab `ellc_enable` switcher → `ellc-enabled` class)
- Nested-container detection + dynamic-content MutationObserver, scoped to nodes that can hold copy targets (item 7)
- `live_copy_should_load` filter for developer page exclusions

Cache-safety invariant (learned in 1.1.2): **nothing may vary the front-end HTML per
visitor** — no `wp_is_mobile()`, no `$_COOKIE` reads in `enqueue_scripts()`. Per-visitor
decisions belong in JS, which runs after the page cache.

Still missing:
- Page/post duplicator (item 4)

## Feature Gaps vs Market (Priority Order)

### Phase 1 — Foundation Parity (build next)

These are table-stakes features that users expect. Ship these before marketing.

---

**1. Admin Settings Panel**
- Location: `Settings → Live Copy` (WP options page; React app) — DONE, shipped in 1.1.0
- Settings to expose:
  - Enable/disable magic copy buttons globally
  - Visibility: Everyone / Logged-in users only / Specific roles
  - Enable/disable page duplicator
  - Enable specific-section mode (per-element toggle in Elementor editor)
- Storage: `get_option('live_copy_settings', [])` — single serialized array
- Implementation: new `includes/class-live-copy-settings.php`

---

**2. User Permission Controls**
- Option A — Logged-in only: check `is_user_logged_in()` before calling `enqueue_assets()`
- Option B — Role-based: `current_user_can('edit_posts')` or custom capability check
- JS side: `ElLiveCopyData.enable` already exists — set it to `false` server-side when user lacks permission
- Visitor-facing: zero JS/CSS loaded for users without access (performance win)

---

**3. Per-Section Enable Toggle**
- Add custom Elementor control to section/container Advanced tab
- Hook: `elementor/element/section/section_advanced/before_section_end` + container equivalent
- Control: Toggle "Show Live Copy Button" (default: depends on global mode)
- Two modes controlled by global setting:
  - **Global mode**: buttons on all sections unless toggled OFF per-section
  - **Specific mode**: buttons only on sections toggled ON per-section
- Store as element custom data; read in JS via `data-live-copy-enabled` attribute on element

---

**4. Page / Post Duplicator**
- Add "Duplicate" row action to WP admin list tables: Posts, Pages, Elementor Templates
- Hook: `post_row_actions` / `page_row_actions`
- On click: `wp_insert_post()` clone of the original, copy all `_elementor_*` post meta
- Call `\Elementor\Plugin::$instance->files_manager->clear_cache()` after duplication so CSS regenerates
- Set duplicated post status to `draft`
- New file: `includes/class-live-copy-duplicator.php`

---

**5. Mobile Device Disable** — SHIPPED (client-side only)
- JS: detect mobile via `window.innerWidth <= 768` OR `navigator.maxTouchPoints > 0`
- Skip `El_Live_Copy.init()` entirely on mobile
- CSS: add media query `@media (max-width: 768px) { .ellc-magic-copy-wrapper { display: none !important; } }`
- ⚠️ **Do NOT add a server-side `wp_is_mobile()` check.** An earlier revision of this
  plan called for an `is_mobile` bool in `ElLiveCopyData` as the "authoritative"
  source. That was implemented and then removed in 1.1.2: it varies the HTML by
  User-Agent, so behind a full-page cache the first visitor's device decides
  whether *everyone* gets buttons. Mobile detection must stay on the client, which
  runs after the cache.

---

**6. Proper Nonce Security (controlled)** — SHIPPED, superseded by 1.1.2

The original plan (a `site_key` hashed site identifier, with real nonce checks only
in an optional `same_origin` mode) was **not** built. What shipped instead:

- The nonce **is** verified, with a public `/nonce` REST route so cached pages can
  refresh a stale token and retry once. Cross-domain still works because the
  *destination* site is not involved — the visitor copies JSON from the source site
  and pastes it manually.
- **The nonce is not access control** and no `site_key` variant would be either: for
  logged-out visitors `wp_create_nonce()` returns the same value for every visitor
  for ~12 hours, and `/nonce` hands it out publicly. Treat it as CSRF + retry
  hygiene only.
- Actual gating is: per-IP rate limit → post status → `post_password_required()` →
  `current_user_can('read_post')` for private. See `copy-flow.md`.
- Anti-scraping is the rate limiter (`live_copy_rate_limit`, default 60 per 10 min),
  not a shared secret embedded in the page — anything shipped in the HTML is
  readable by the scraper too.

---

**7. Inner Container Button Visibility**
- Current bug: buttons injected into nested containers are hidden by CSS (z-index/overflow issues)
- Fix: change CSS selector from parent hover to self hover using `:hover > .ellc-magic-copy-wrapper`
- Also handle `overflow: hidden` on parent — add `position: relative; overflow: visible` via JS on hover

---

### Phase 2 — Differentiation (after Phase 1)

Features that create real competitive separation.

---

**8. Copy History (Clipboard Manager)**
- Store last 10 copied elements in `localStorage` keyed by `ellc_history`
- Each entry: `{ id, label, timestamp, data }` where label = element type + section index
- UI: small history panel (collapsed by default, toggled by button)
- User can re-copy any previous item without revisiting the source page
- No server storage — pure client-side, privacy-friendly

---

**9. Visual Preview Before Copy**
- On button hover (300ms delay): show a small floating card with element tag, widget count, and approximate height
- Data already available from DOM — no extra AJAX
- Prevents accidental copies of wrong sections

---

**10. Named Saved Designs Library (Local)**
- After copy, prompt: "Save this design? (optional name)"
- Store in `localStorage` under `ellc_library`
- UI: accessible from a floating "Library" button (only visible to logged-in users)
- Export library to JSON file / import from JSON file
- This is the "personal component library" use case

---

**11. Batch Section Copy**
- Multi-select mode: hold Shift/Ctrl + click buttons to queue multiple sections
- Queue shows count badge; one final "Copy All" action serializes all as array
- Paste side: Elementor receives array, places sections sequentially

---

### Phase 3 — Advanced / Pro Features

Revenue-generating capabilities for a future Pro tier.

---

**12. Team Shared Library (REST API)**
- Server-side library stored as custom post type `ellc_template`
- REST endpoint: `GET/POST /wp-json/live-copy/v1/library`
- Share library URL with team members — they subscribe to your site's library
- Remote fetch with site token authentication
- Pro feature: unlimited entries; free: 5 entries max

---

**13. Import by URL**
- Instead of clipboard paste, enter source page URL
- Plugin fetches source site's REST endpoint directly (server-side cURL) to bypass CORS
- Returns element data without requiring user to visit source site
- Requires source site to have Live Copy active + allow remote fetch in settings

---

**14. WooCommerce Product Duplication**
- Extend duplicator to WooCommerce products (`product` post type)
- Copy product meta: `_price`, `_sku`, `_stock`, `_product_attributes`
- Duplicate variations for variable products
- Auto-suffix SKU with `-copy` to avoid conflicts

---

**15. Export/Import JSON File**
- "Download as JSON" button alongside copy button
- User saves `.json` file, uploads on destination site via drag-drop or file picker
- Fallback for environments where clipboard API is blocked (corporate networks, some browsers)

---

## Implementation Order

```
v1.1.0  DONE: items 1, 2, 5, 6(partial), 15 + reporting/analytics ✅
v1.1.2  DONE: item 6 completed (password/private access gate + per-IP rate limit),
        CSV import, site-time daily chart, cache-safety fixes, batched pruning ✅
v1.2.0  Phase 1: items 3, 7 (per-section toggle + inner-container fix)
v1.3.0  Phase 1: item 4 (duplicator) + history pruning cron
v1.4.0  Phase 2: items 8, 9 (history panel + preview)
v1.5.0  Phase 2: items 10, 11 (library + batch)
v2.0.0  Phase 3: items 12–14 (Pro tier)
```

Reporting/analytics was pulled forward — it answers "which designs to build next".

## File Structure (current + planned)

```
includes/  class-live-copy.php · -settings.php · -rest.php · -db.php  (exist)
           class-live-copy-duplicator.php                            (planned, item 4)
admin/src/ App.jsx · tabs/Settings.jsx · tabs/Reports.jsx · api.js   (exist)
src/js/    script.js (exist) · history.js · library.js               (planned, 8/10)
```

## Keywords to Target (SEO/readme.txt)

Market-gap terms with demand (never use competitor brand names):
elementor cross domain copy paste · copy elementor sections between sites ·
elementor page duplicator · elementor design transfer · download elementor section json ·
copy paste elementor widgets cross domain · elementor template copy another site
