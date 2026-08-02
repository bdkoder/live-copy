# Skill: Frontend UI

Icon-based Copy / Download / Info panel: look, detection, hover, tooltips.

## File Locations

| Concern | Source | Compiled Output |
|---------|--------|-----------------|
| Styles | `src/less/style.less` | `assets/css/style.css` + `assets/css/style.rtl.css` |
| JS behavior | `src/js/script.js` | `assets/js/script.js` (minified) |

**Always edit source files, never compiled output.**

## Panel Structure

A floating dark pill near the element's right edge (`right:8px`, all 4 corners rounded `14px`), icons stacked vertically. All-corner rounding + inset so it looks right anywhere — including nested containers that sit mid-page, not just full-width top sections. Buttons are **SVG icons** (no text); labels show as hover tooltips.

```html
<div class="ellc-magic-copy-wrapper">
  <a class="ellc-btn ellc-copy-btn"     href="#" role="button" data-tip="Live Copy">[copy svg]</a>
  <a class="ellc-btn ellc-download-btn" href="#" role="button" data-tip="Download JSON">[download svg]</a>
  <a class="ellc-btn ellc-info-btn"     href="{help}" data-tip="How it works">[info svg]</a>
</div>
```

All three are `<a>` tags (copy/download use `href="#"` + `role="button"`; click handlers `preventDefault`). Icons are inline SVG constants in `script.js` (`ICONS.copy/download/info/check`), stroked with `currentColor` so hover recoloring works. Copy/download render only if their setting is on; info renders always.

## Detection (fixes "missing on some sections")

`globalSelector()` now selects **nested** containers + inner sections, not just top-level:

```js
$roots = $('[data-elementor-type="wp-page"], [data-elementor-type="wp-post"]');
this._elItem = $roots.find('.e-con, .elementor-section');   // includes nested
// fallback: '.elementor-section.elementor-top-section'
```

`attach()` per element:
- skips if inside `.magic-button-disabled-yes`, no `data-id`, empty, or already attached
- **forces `position: relative`** when the element is `static` (root cause of panels anchoring to the wrong ancestor / not appearing)

## Single-Panel Hover (no ancestor stacking)

Nested targets would otherwise show multiple panels. `bindHover()` uses bubbling `mouseover` + `stopPropagation` so only the **innermost** target gets `.ellc-active`:

```js
$doc.on('mouseover', '.ellc-copy-target', function (e) {
  e.stopPropagation();
  $('.ellc-copy-target.ellc-active').removeClass('ellc-active');
  $(this).addClass('ellc-active');
});
```

CSS: `.ellc-copy-target.ellc-active > .ellc-magic-copy-wrapper { display:flex }` (+ fade-in keyframe).

## Tooltips & Feedback

- CSS `.ellc-btn[data-tip]::after/::before` renders a left-side bubble + tail; shown on `:hover` or when JS adds `.ellc-tip-show`.
- `flashTip($btn, msg, success)` — swaps `data-tip` to `Copied!`/`Downloaded!`/`Failed`, force-shows it ~1.7s. On success it also swaps the icon to a check (`ICONS.check`) and recolors green via `.ellc-tip-success`.
- Loading: `fetchData` adds `.ellc-loading` (icon pulse animation, `cursor:wait`); re-click guarded.

## Help URL

`ElLiveCopyData.help_url` is localized on every request; `init()` just reads it.

There used to be an `ellc_help_url` cookie holding `"ver|url"`, with PHP reading `$_COOKIE` to decide whether to resend the value. **Removed** — reading a cookie while building the page varies the HTML per visitor, so behind a full-page cache the first visitor's cookie state got baked in for everyone and the link went missing or stale. Dropping the cookie also removes a CDN cache-buster. Do not reintroduce per-visitor server-side branching in `enqueue_scripts()`.

## Attribute Escaping

`escAttr()` escapes `& " ' < >` for values interpolated into the panel's HTML attributes. Applied to the tooltip strings (translator-supplied) and the help URL (admin-supplied) — a stray quote in either would otherwise break out of the attribute.

## Clipboard Write

`writeClipboard(text, cb)`:
1. `navigator.clipboard.writeText()` when `window.isSecureContext` and the API exists
2. on rejection (or plain http) → legacy off-screen `<textarea>` + `document.execCommand('copy')`
3. `cb(ok)` reports what actually happened

`bindCopy` flashes `Copied!` only on `ok`, `Failed` otherwise. The previous code wrapped `execCommand` in an empty `catch` and always flashed success, so a blocked write looked like it had worked. Note both APIs want a user gesture; from an AJAX callback Firefox may refuse, which now surfaces honestly instead of silently.

## Dynamic Content (popups / AJAX)

`observe()` sets a `MutationObserver` on `document.body`, with a 250ms-debounced `refresh()` (= `globalSelector()` + `attach()`), so Elementor popups, AJAX-loaded, and lazy sections get buttons too. `attach()` is idempotent (skips already-attached), so the observer settles without looping.

**Relevance filter (`WATCH = '.e-con, .elementor-section, [data-elementor-type]'`)**: an added node only triggers a re-scan if it matches or contains that selector. Treating every added element as relevant — the original behaviour — meant sliders, lazy-loaders and animation libraries kept re-scanning every section on the page every 250ms for as long as the page stayed open. Our own `.ellc-magic-copy-wrapper` insertions are still skipped explicitly.

## Localized Data (`ElLiveCopyData`)

```js
{ enable, post_id, post_slug, ajax_url, nonce,
  show_copy, show_download, disable_mobile, help_url }
```

## Guards

- Exits if `body.elementor-editor-active` (don't render in the editor preview)
- Mobile: JS early-return (`innerWidth <= 768 || maxTouchPoints`) + CSS `@media (max-width:768px)` net. **No `wp_is_mobile()` server skip** — it varied cached HTML by User-Agent, so the first visitor's device decided whether everyone got buttons. The client-side guards run after the cache and stay correct.
- Opt-out: `.magic-button-disabled-yes` on doc, `.sky-live-copy-off` CSS kill

## RTL

Grunt `rtlcss` regenerates `style.rtl.css` — panel flips to the left edge automatically. No manual RTL work.
