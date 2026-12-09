# Concierge Scout — Manual

Plugin version: 1.2.2
Applies to: WordPress 6.4+, PHP 7.4+ (PHP 8.1+ recommended)

Concierge Scout is a drop-in AI chat assistant that learns the site from its
public pages only. It never reads the database, post meta or private
endpoints, so the same zip works on any WordPress site: all per-site
differences live in the Site Profile in wp-admin.

It is the public-pages tier of the Concierge family. The database-connected
companion is **Concierge Sync**, which reads published content directly and is
used only when the client permits database access. Install one per site.

Related documents:

- `CLIENT-REQUIREMENTS.md` — what a new client/site must provide before install.
- `ARCHITECTURE.md` — class map, data flow and storage layout.

## 1. How it works

1. **Discover** public URLs: sitemap first (`wp-sitemap.xml`, `sitemap_index.xml`,
   `sitemap.xml`), then the public REST listing (`/wp-json/wp/v2/pages|posts`),
   then internal links on the homepage.
2. **Crawl** in small batches (default 30 pages, 5 fetched in parallel), parsed
   with the DOM into a short digest per page: title, URL and content summary.
   Digests keep the opening sentence, price/term sentences and up to two
   question → answer pairs. Raw HTML is discarded.
3. **Validate and publish** a snapshot when the crawl finishes. If no page was
   readable, or fewer than 90% of attempted pages survived, the previous
   snapshot stays live.
4. **Answer** visitor questions from that snapshot plus your curated
   knowledge and policies. Only the lines relevant to the question are sent
   to Gemini; the assistant may add one link button to a real crawled page.

## 2. Requirements

| Item | Requirement |
|---|---|
| WordPress | 6.4 or newer |
| PHP | 7.4 or newer (8.1+ recommended), DOM extension |
| Outbound HTTP | The server must be able to call its own public domain |
| Scheduling | WP-Cron working, or a real server cron (recommended) |
| AI | A Google Gemini API key with billing, or `CNS_GEMINI_API_KEY` in `wp-config.php` |
| Consent | Robots.txt / terms must allow automated public page reads |
| Page cache | Must be purged after activation and plugin updates |

Not required: WooCommerce, a sitemap, or database access.

## 3. Installation

1. Upload the `concierge-scout` zip through **Plugins → Add New → Upload**,
   or copy the folder to `/wp-content/plugins/`.
2. Activate **Concierge Scout**. Only one concierge plugin should be active.
3. Open **Concierge Scout** in the admin menu.
4. Enter the Gemini API key (leave blank on later saves to keep it), or skip
   this row entirely when the key comes from `wp-config.php` — it becomes a
   read-only note then.
5. Set the daily token budget (default 250,000 tokens; 0 = no cap).
6. Fill the Site Profile: brand, font, colours, greeting, chips, CTA,
   contact channels, Policies & process, Knowledge base.
7. Tick the robots consent checkbox.
8. Click **Rebuild catalog now** and watch the queue drain.
9. Purge the page cache, then test the chat on the front end.

For reliable batches add a server cron job:

```
*/5 * * * * php /path/to/wp-cron.php >/dev/null 2>&1
```

or run `wp cron event run --due-now` every five minutes.

## 4. Site Profile guide

- **Policies & process** — facts the pages do not state: hours, response
  times, payment and delivery terms. Always sent to the assistant.
- **Knowledge base** — curated facts and FAQ pairs (`Question? Answer.`),
  always sent *before* crawled pages, so prompt trimming can never drop them.
  Saving settings re-publishes the snapshot; no rebuild is needed.
- **Excluded URLs** — one prefix per line; matching pages are never crawled
  or quoted.
- **Limits** — max pages 10–5000 (default 200), pages per batch 5–100
  (default 30).
- **CTA** — label and page offered when a visitor is ready to act. The page is
  checked with a HEAD request; a 404 shows a warning in the admin.

## 5. Scheduling and freshness

| Hook | Schedule | Purpose |
|---|---|---|
| `cns_crawl_full` | weekly | Full rebuild from discovery |
| `cns_crawl_batch` | every 5 min (safety net) plus one-off +1 s after each batch | Processes up to batch_size pages within a 20 s budget |
| `cns_crawl_refresh` | daily | Re-reads the 30 least recently fetched pages with conditional requests |
| `cns_crawl_watchdog` | hourly | Restarts a crawl stalled for 15 min, fails it after 2 h |

Important: **editing a page does not trigger a rebuild.** Changes reach the
assistant when that page is re-read by the daily refresh (30 pages/day), by
the weekly full crawl, or immediately through **Rebuild catalog now**.

If the server sends `ETag`/`Last-Modified`, unchanged pages cost almost
nothing to re-check; otherwise the 30-page cap still bounds daily load.

## 6. Admin operations

- **Rebuild catalog now** — full rebuild; disabled while a crawl runs.
- **Stop crawl** — halts the current run; the previous snapshot stays live.
- **Process next batch** — runs one batch now (useful without server cron).
- **Clear catalog** — destructive: deletes the live snapshot, items, queue,
  state and locks. The assistant has no knowledge until the next rebuild.
- **Preview knowledge sent to Gemini** — shows the current snapshot text.

Warnings shown in the panel:

- `DISABLE_WP_CRON` set — nothing runs without a real server cron.
- CTA page unreachable (404/500).
- Configured Gemini model missing — a fallback model is used.
- Robots consent missing — crawling disabled.
- Failed URLs and last error from the current/last crawl.

## 7. Security and privacy

- Chat requests require a same-site Origin/Referer and a day-bucketed HMAC
  token embedded by the widget; cached pages stay valid for 30 days.
- Rate limits: 15 requests/minute and 60/hour per IP; body ≤ 20,000 chars;
  last 10 messages only.
- Daily token budget stops replies when exhausted.
- Gemini calls use a 12 s timeout, one retry on 429/5xx/timeout, a
  circuit breaker after repeated failures, and model fallback.
- Page text is treated as untrusted data (prompt-injection guarded); only
  URLs from the snapshot are ever emitted as links.
- No database schema, post meta or private endpoints are read.

## 8. Stored data

All state lives in `wp_options` (no custom tables, no files):

| Option | Autoload | Contents |
|---|---|---|
| `cns_settings` | yes | Site Profile and crawler settings |
| `cns_catalog_snapshot` | no | AI knowledge text + counts / URLs / titles |
| `cns_catalog_items` | no | Per-page digests with ETag/Last-Modified |
| `cns_crawl_state` | no | Stage, counters, failed URLs, last error |
| `cns_crawl_queue` | no | Pending URLs (deleted when done) |
| `cns_token_usage` | no | Daily Gemini token totals |
| `cns_lock_crawl`, `cns_lock_batch` | no | Atomic crawl locks |

Uninstall removes all of the above **only** when "Delete settings, snapshot
and crawl state when the plugin is deleted" is enabled.

## 9. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| "No sitemap, public REST listing or homepage links..." | Sitemap, REST and homepage all blocked; check WAF/security plugin or add a sitemap |
| Crawl stuck at "crawling" | WP-Cron not running (see `DISABLE_WP_CRON`), or use Process next batch / Clear |
| Chat returns 403 after update | Cached HTML lacks the new token; purge the page cache |
| Replies say the info is unavailable | Page not crawled or excluded; add it to the Knowledge base or check Excluded URLs |
| "Budget reached" reply | Raise the daily token budget or wait for next day |
| CTA warning 404 | Fix the CTA URL in the Site Profile |
| Crawl fails at <90% pages | Host blocking fetches; check server logs/firewall and retry |

## 10. Known limits

- Fully client-rendered (headless/JS-only) sites expose little text to any
  crawler; the assistant will only know what the HTML contains.
- Bot protection (Cloudflare challenges, aggressive WAF) can block fetches.
- Private, password-protected and noindex pages are intentionally skipped.
- Pages beyond `max_pages` are not crawled.
- Prices are known only when public on the page; instant database-level
  accuracy belongs to a database-connected tier, not this plugin.

## 11. Gemini model choice and cost

The **Gemini model** field accepts any model name your API key offers that
supports `generateContent`. Chat turns here are short (last 10 messages, reply
≤ 1200 chars, knowledge context ≤ 6000 chars), so a cheap "lite" model is
usually enough.

### No subscription fee

There is **no monthly minimum or subscription fee**. Gemini bills
pay-as-you-go per 1,000,000 (1M) tokens, and the lite/flash models also have a
free tier with modest per-minute and per-day quotas. For a production site,
enable billing on the Google Cloud project that owns the key. The plugin sends
normal (non-batch) requests, so the Standard prices apply.

Prices below are Standard tier, checked **9 December 2026**. Google bills in
**USD**; peso amounts are a reference conversion at **₱64 = US$1** (rounded,
9 Dec 2026). Your card's conversion rate and bank fees apply, and a weaker peso
raises the peso figure — the USD price is the fixed one.

| Model name | Input per 1M (USD / ₱) | Output per 1M (USD / ₱) | Notes |
|---|---|---|---|
| `gemini-2.5-flash-lite` | $0.10 / ₱6.40 | $0.40 / ₱25.60 | Cheapest; fine for FAQ-style answers |
| `gemini-3.1-flash-lite` | $0.25 / ₱16.00 | $1.50 / ₱96.00 | Slightly cheaper than the default |
| `gemini-3.5-flash-lite` | $0.30 / ₱19.20 | $2.50 / ₱160.00 | Plugin default and built-in fallback |
| `gemini-3-flash-preview` | $0.50 / ₱32.00 | $3.00 / ₱192.00 | Preview; stronger flash-class |
| `gemini-3.6-flash` / `gemini-3.8-flash` | $0.75 / ₱48.00 | $3.75 / ₱240.00 | Introductory price; doubles to $1.50/₱96 and $7.50/₱480 on 1 Jan 2027 |
| `gemini-3.1-pro-preview` | $2.00 / ₱128.00 | $12.00 / ₱768.00 | Pro class; overkill for short support answers |

The lite and flash models above have a free tier. `gemini-2.0-flash` and
`gemini-2.0-flash-lite` no longer appear on Google's current price list and
should be treated as retired — use `gemini-2.5-flash-lite` instead. Newer
families appear regularly; check the current price page before typing a new
name into the field.

### Cost per chat turn

A typical turn sends about 2,500 input tokens (curated facts, matched page
lines and recent messages) and returns at most 500 output tokens.

| Model | Approx. cost per turn (USD / ₱) | Turns per US$1 (₱64) |
|---|---|---|
| `gemini-2.5-flash-lite` | $0.00045 / ₱0.029 | ~2,200 |
| `gemini-3.1-flash-lite` | $0.0014 / ₱0.088 | ~725 |
| `gemini-3.5-flash-lite` (default) | $0.0020 / ₱0.13 | ~500 |
| `gemini-3.6/3.8-flash` (until 31 Dec 2026) | $0.0038 / ₱0.24 | ~265 |
| `gemini-3.6/3.8-flash` (from 1 Jan 2027) | $0.0075 / ₱0.48 | ~133 |
| `gemini-3.1-pro-preview` | $0.011 / ₱0.70 | ~90 |

Example: 300 conversations × 3 turns = 900 turns, about **US$1.80 (≈₱115)** on
the default model. A quiet site spends cents to a few dollars (tens to a few
hundred pesos) per month; the **Daily token budget** caps the worst case.

Rules of thumb:

- Start with the default **lite** model. Move up only if visitors get thin or
  generic answers; `gemini-2.5-flash-lite` is the budget option.
- Avoid **pro** models here — they cost several times more and add little for
  short support answers.
- After saving a new name, reload the admin page: if the key does not offer
  that model, a warning appears and replies fall back to the default.
- Switching to a non-Google provider requires a code change, not just a new
  name in this field.

### Can two sites share one Gemini API key?

Yes. A key belongs to a Google Cloud project, not to a domain, so two sites can
run the concierge at the same time on one key. Caveats:

- **Shared quota and rate limits.** Both sites draw on the same project, so a
  busy site or a 429 response affects the other. This matters most on the free
  tier.
- **Shared billing, separate budgets.** Each site's **Daily token budget**
  counts only its own local usage, so two sites do not add up to one combined
  cap. Set each budget with the total in mind, or add a Google Cloud budget
  alert on the project.
- **Shared restrictions.** Model access applies to both; if you add IP
  restrictions to the key, list every server.
- Per-visitor chat limits, the circuit breaker and the 30-day token are per
  site and unaffected.

For client work, prefer **one key per site** (ideally one project per client).
That separates billing and quota, lets you revoke one client without touching
the others, and keeps usage reports meaningful. Keep the key in `wp-config.php`
(`CNS_GEMINI_API_KEY`), never in the database. Concierge Sync reads the same
constant, so one definition covers both plugins.
