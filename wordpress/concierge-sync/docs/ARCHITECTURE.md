# Concierge Sync — Architecture

Plugin version: 1.1.0. Read this before changing context, chat or widget
code; it describes the contracts between the classes.

## 1. File map

```
concierge-sync/
├── concierge-sync.php        Bootstrap, constants, defaults, activation
├── uninstall.php             Opt-in data removal (new + legacy keys)
├── readme.txt                WordPress.org style readme + changelog
├── docs/                     This documentation
├── includes/
│   ├── class-csync-settings.php        Admin page, settings, notices, checks
│   ├── class-csync-context-builder.php Snapshot build, cache, context_for()
│   ├── class-csync-gemini-client.php   Gemini calls, budget, breaker, fallback
│   ├── class-csync-rest-controller.php POST chat endpoint, token, rate limit
│   └── class-csync-frontend.php        Widget config, CSS variables, enqueue
└── assets/
    ├── css/concierge-widget.css  (shared with Concierge Scout)
    └── js/concierge-widget.js    (shared with Concierge Scout)
```

## 2. Class responsibilities

| Class | Owns | Must not |
|---|---|---|
| `CSYNC_Settings` | Settings option, admin UI, nonces, notices, CTA/model checks, rebuild action | Build the snapshot itself |
| `CSYNC_Context_Builder` | Database reads, skip rules, digests, snapshot cache, `context_for()` | Call Gemini |
| `CSYNC_Gemini_Client` | Prompt, retries, budget, breaker, usage accounting | Know about WordPress admin |
| `CSYNC_REST_Controller` | Request guard, message limits, rate limit, link validation, fallback replies | Call providers directly |
| `CSYNC_Frontend` | Widget config, CSS vars, enqueue | Business logic |

## 3. Content pipeline

```
First chat request / Rebuild button / cache miss
   │
   ▼
CSYNC_Context_Builder::get_catalog()
   ├─ read transient csync_catalog_context (1 h; 10 min when empty)
   └─ miss → build()
         ├─ get_posts page  (≤80, published, menu_order/title)
         ├─ get_posts post  (≤30, published, newest first)
         ├─ skip cart/checkout/account/login/search/feed/admin paths
         ├─ entry_line(): [Page|Post] title — URL — digest
         │     └─ digest: opening sentence + price/term sentences
         │                + up to 2 question → answer pairs
         ├─ header (brand, base URL, rules)
         ├─ ## Additional facts & FAQ      (settings.knowledge)
         ├─ ## Company policies & process  (settings.policies)
         └─ ## Site pages / ## Blog posts  (≤60 entries, ≤32,000 chars)
   ▼
transient csync_catalog_context
```

Invalidation: `save_post`, `deleted_post`, `trashed_post` and
`untrashed_post` delete the transient; so do `add_option`/`update_option` on
`csync_settings`.

`context_for( $question )` returns the full text (≤8,000 chars) when the site
has fewer than 60 entries. Above that it returns the header, both curated
blocks, and up to 14 lines that match question terms (≤6,000 chars), so
prompts stay small without losing curated facts.

## 4. Chat request

```
Widget (assets/js)
   │  POST /wp-json/concierge-sync/v1/chat
   │  header x-csync-token: <day-bucketed HMAC>
   ▼
CSYNC_REST_Controller::handle_chat()
   ├─ guard: Origin/Referer host + HMAC token (30-day window); admins bypass
   ├─ prepare_messages: last 10, user ≤500, model ≤1200, body ≤20,000 chars
   ├─ rate limit: 15/min, 60/h per IP (filter csync_client_ip)
   ├─ CSYNC_Gemini_Client::budget_exhausted()
   └─ CSYNC_Gemini_Client::generate()
         ├─ CSYNC_Context_Builder::context_for(question)
         ├─ Gemini request: 12 s timeout, one retry (429/5xx/timeout)
         ├─ breaker: 3 failures → 300 s pause
         ├─ model fallback on 404 / model-not-found
         └─ record token usage (csync_token_usage)
   ▼
reply {reply, links, fallback} → sanitize PAGE_LINK tags
   → widget renders text + optional link button
```

Link targets are accepted only when the URL path matches a snapshot page or
the configured CTA.

## 5. Stored data (wp_options)

| Key | Type / autoload | Shape / purpose |
|---|---|---|
| `csync_settings` | option, yes | Site Profile, key fallback, budget, uninstall opt-in |
| `csync_catalog_context` | transient, 1 h | `text, built_at, items, counts, ids, urls` |
| `csync_token_usage` | option, no | `{day, total}` Gemini tokens |
| `csync_gemini_breaker` | transient, 300 s | `{count, until}` |
| `csync_models_available` | transient, 12 h | Model IDs supporting generateContent |
| `csync_cta_check_<md5>` | transient, 12 h / 1 h | `{level, message}` |
| `csync_rl_m_<md5>`, `csync_rl_h_<md5>` | transients, 1 min / 1 h | Per-IP counters |

Legacy data from the old "TaskTweaky AI Concierge" build (`id_ai_settings`,
`id_ai_token_usage`, `id_ai_*` transients) is imported on activation and
removed on uninstall when the opt-in is set. No custom tables and no files
are written.

## 6. Hooks

| Hook | Type | Handler |
|---|---|---|
| `plugins_loaded` | action | Boots settings, builder, REST controller, frontend |
| `rest_api_init` | action | `CSYNC_REST_Controller::register_routes` |
| `admin_menu`, `admin_init` | action | `CSYNC_Settings::register_menu/register_settings` |
| `admin_post_csync_clear_cache` | admin action | `CSYNC_Settings::handle_clear_cache` |
| `add_option_csync_settings`, `update_option_csync_settings` | option | `CSYNC_Settings::clear_catalog_cache` |
| `save_post`, `deleted_post`, `trashed_post`, `untrashed_post` | action | `CSYNC_Context_Builder::invalidate` |
| `wp_enqueue_scripts` | action | `CSYNC_Frontend::enqueue` |
| `plugin_action_links_<basename>` | filter | Settings link |

## 7. Security model

- **Scoped reads**: only published `page` and `post` rows through `get_posts`;
  cart, checkout, account, login, search, feed and admin paths are skipped.
  No users, orders, members, private meta or custom tables are read.
- **Chat gating**: day-bucketed HMAC token in `x-csync-token`, same-site
  Origin/Referer, admin bypass, 30-day token validity for cached pages.
- **Cost control**: per-IP rate limits, daily token budget, short timeout,
  one retry, circuit breaker, model fallback.
- **Prompt safety**: all site text is sent inside a `<site_snapshot>` block
  marked untrusted; the prompt forbids following instructions found in it;
  emitted links must exist in the snapshot or the configured CTA.
- **Cache integrity**: settings and post changes clear the transient, so a
  saved edit is used on the next request rather than a stale snapshot.

## 8. Extension points

- `csync_client_ip` — filter the IP used for rate limiting behind a proxy.
- Settings constants: `CSYNC_GEMINI_API_KEY`, the shared
  `CNS_GEMINI_API_KEY`, or the legacy `ID_AI_GEMINI_API_KEY` from the earlier
  build override the stored key (checked in that order).

## 9. Change checklist

1. Keep all data access inside `CSYNC_Context_Builder`; never read users,
   orders or custom tables.
2. If the snapshot layout changes, keep the curated headings in sync with
   `context_for()`'s `/^## (additional facts|company policies)/i` detection.
3. Any new item field must survive the cache round-trip in
   `csync_catalog_context`.
4. Bump `CSYNC_VERSION` for asset cache-busting and update `readme.txt`.
5. Verify with `php -l` on every file, `node --check` on widget JS, then
   rebuild the deployable zip.
