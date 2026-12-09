# Concierge Scout — Architecture

Plugin version: 1.2.1. Read this before changing crawler, snapshot or chat
code; it describes the contracts between the classes.

## 1. File map

```
concierge-scout/
├── concierge-scout.php        Bootstrap, constants, defaults, activation
├── uninstall.php              Opt-in data removal
├── readme.txt                 WordPress.org style readme + changelog
├── docs/                      This documentation
├── includes/
│   ├── class-cns-settings.php      Admin page, settings, notices, AJAX progress
│   ├── class-cns-sitemap.php       Discovery ladder + URL filtering
│   ├── class-cns-fetcher.php       HTTP (single, parallel, JSON, XML, conditionals)
│   ├── class-cns-parser.php        DOM extraction, skip rules, digest + FAQ
│   ├── class-cns-snapshot.php      Snapshot build and commit
│   ├── class-cns-crawler.php       Queue, batches, locks, cron, watchdog, refresh
│   ├── class-cns-catalog.php       Snapshot read access + context_for()
│   ├── class-cns-gemini-client.php Gemini calls, budget, breaker, fallback
│   ├── class-cns-rest-controller.php  POST chat endpoint, token, rate limit
│   └── class-cns-frontend.php      Widget markup, config, CSS variables
└── assets/
    ├── css/concierge-widget.css
    └── js/concierge-widget.js
```

## 2. Class responsibilities

| Class | Owns | Must not |
|---|---|---|
| `CNS_Settings` | Settings option, admin UI, nonces, notices, CTA/model checks | Crawl or call Gemini |
| `CNS_Sitemap` | Discovery ladder, public URL filter, exclusions | Fetch page HTML for parsing |
| `CNS_Fetcher` | Same-site HTTP only, request headers, 304 handling, JSON/XML | Parse or store content |
| `CNS_Parser` | HTML → item (title, section, digest, FAQ pairs) | Choose what to crawl |
| `CNS_Snapshot` | Group items into the snapshot text, commit | Fetch or schedule |
| `CNS_Crawler` | Queue, state, locks, batches, cron chaining, refresh | Parse HTML itself |
| `CNS_Catalog` | Read snapshot, term matching, context cap, known-URL check | Write options |
| `CNS_Gemini_Client` | Prompt, retries, budget, breaker, usage accounting | Know about crawling |
| `CNS_REST_Controller` | Request guard, message limits, rate limit, fallback replies | Call providers directly |
| `CNS_Frontend` | Widget config, CSS vars, enqueue | Business logic |

## 3. Crawl pipeline

```
WP-Cron / admin button
   │
   ▼
CNS_Crawler::start_full()
   ├─ acquire lock cns_lock_crawl (TTL 600 s)
   ├─ CNS_Sitemap::discover()
   │     ├─ sitemap (wp-sitemap.xml, sitemap_index.xml, sitemap.xml)
   │     ├─ /wp-json/wp/v2/pages + /posts (100 per page, ≤10 pages)
   │     └─ homepage internal links (≤500)
   ├─ slice to max_pages (10–5000)
   └─ save queue + empty items + state, schedule batch +5 s
             │
             ▼   (repeats; each batch chains the next at +1 s)
CNS_Crawler::process_batch()
   ├─ lock cns_lock_batch (TTL 300 s)
   ├─ chunk of ≤5 URLs
   │     ├─ CNS_Fetcher::fetch_many()  (parallel; If-None-Match when known)
   │     ├─ CNS_Parser::parse() → item | skip | failure
   │     └─ persist items + queue + state after every chunk
   └─ queue empty? → finalize : schedule +1 s
             │
             ▼
CNS_Crawler::finalize_full()
   ├─ kept ≥ 90 % of attempted, otherwise fail and keep old snapshot
   └─ CNS_Snapshot::commit()
         ├─ header
         ├─ ## Additional facts & FAQ   (settings.knowledge)
         ├─ ## Company policies & process (settings.policies)
         └─ ## sections …               (crawled items)
```

Daily refresh (`cns_crawl_refresh`) re-reads the 30 least recently fetched
items with conditional headers; a 304 only bumps `fetched_at`, a 200
re-parses the item and re-commits the snapshot. It runs only when the stage
is `complete` or `idle`, so it can never publish a partial crawl.

## 4. Chat request

```
Widget (assets/js)
   │  POST /wp-json/concierge-scout/v1/chat
   │  header x-cns-token: <day-bucketed HMAC>
   ▼
CNS_REST_Controller::handle_chat()
   ├─ guard: Origin/Referer host + HMAC token (30-day window)
   ├─ prepare_messages: last 10, user ≤500, model ≤1200, body ≤20,000 chars
   ├─ rate limit: 15/min, 60/h per IP
   ├─ CNS_Gemini_Client::budget_exhausted()
   └─ CNS_Gemini_Client::generate()
         ├─ CNS_Catalog::context_for(question)
         │     ├─ <60 items  → full text (≤8000 chars)
         │     └─ otherwise  → header + curated blocks always,
         │                     plus up to 14 best-matching page lines (≤6000)
         ├─ Gemini request: 12 s timeout, one retry (429/5xx/timeout)
         ├─ breaker: 3 failures → 300 s pause
         ├─ model fallback on 404 / model-not-found
         └─ record token usage (cns_token_usage)
   ▼
reply {text, links[]} → widget renders text + optional PAGE_LINK button
```

## 5. Stored data (wp_options)

| Option | Autoload | Shape / purpose |
|---|---|---|
| `cns_settings` | yes | Site Profile + crawler settings |
| `cns_catalog_snapshot` | no | `text, ids, urls, titles, items, counts, built_at, source` |
| `cns_catalog_items` | no | `id → {id, url, title, post_type, section, line, chars, order, fetched_at, etag, last_modified}` |
| `cns_crawl_state` | no | `stage, total, done, failed, skipped, failed_urls, last_error, updated_at` |
| `cns_crawl_queue` | no | Pending `{id, url, title, post_type, order}` (deleted on success/cancel) |
| `cns_token_usage` | no | Day → total Gemini tokens |
| `cns_lock_crawl`, `cns_lock_batch` | no | Timestamps with TTLs |

Transients: `cns_alert_sent` (12 h), `cns_gemini_breaker` (300 s),
`cns_models_available` (12 h), `cns_cta_check_<md5>` (12 h/1 h), plus
rate-limit counters.

No custom tables and no files are written.

## 6. Hooks and cron

| Hook | Type | Handler |
|---|---|---|
| `cns_crawl_full` | weekly cron | `CNS_Crawler::run_scheduled_full` |
| `cns_crawl_batch` | 5-min cron + one-off chain | `CNS_Crawler::process_batch` |
| `cns_crawl_refresh` | daily cron | `CNS_Crawler::refresh_slice` |
| `cns_crawl_watchdog` | hourly cron | `CNS_Crawler::watchdog` |
| `cns_five_minutes` | cron schedule filter | `CNS_Crawler::schedules` |
| `rest_api_init` | REST route | `concierge-scout/v1/chat` |
| `admin_post_cns_rebuild/batch/cancel/clear` | admin actions | `CNS_Settings::handle_*` |
| `wp_ajax_cns_progress` | AJAX polling | `CNS_Settings::ajax_progress` |
| `update_option_cns_settings` | option update | `CNS_Settings::refresh_snapshot_on_save` |

## 7. Security model

- **Public-only acquisition**: fetches are restricted to the site's own host
  and port; REST JSON reads are restricted to `/wp-json/wp/v2/`; private WP
  paths are refused.
- **Chat gating**: day-bucketed HMAC token in `x-cns-token`, same-site
  Origin/Referer, admin bypass, 30-day token validity for cached pages.
- **Cost control**: per-IP rate limits, daily token budget, short timeout,
  one retry, circuit breaker, model fallback.
- **Prompt safety**: page text and curated knowledge are sent inside a
  `<site_snapshot>` block marked untrusted; the prompt forbids following
  instructions found in it; emitted links must exist in the snapshot.
- **Snapshots are atomic**: the live snapshot is replaced only after a
  successful crawl passes the 90% readability check; cancel, failure and
  watchdog stops keep the previous snapshot.

## 8. Extension points

- `cns_refresh_pages` — daily refresh slice size (default 30).
- `cns_ssl_verify` — disable TLS verification for local development only.
- `cns_alert_sent` — transient controlling the failure alert email.
- Settings constants: `CNS_GEMINI_API_KEY` (or the legacy `ID_AI_GEMINI_API_KEY`
  from the earlier TaskTweaky AI Concierge build) override
  the stored key.

## 9. Change checklist

1. Keep acquisition inside `CNS_Fetcher`/`CNS_Sitemap`; never read content
   tables in this plugin.
2. Any new item field must survive refresh (stored in `cns_catalog_items`).
3. Snapshot layout changes must keep curated blocks before crawled sections
   and the catalog's curated-heading detection in sync.
4. Bump `CNS_VERSION` for asset cache-busting and update `readme.txt`.
5. Verify with `php -l` on every file, `node --check` on widget JS, then
   rebuild the deployable zip.
