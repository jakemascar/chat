# Concierge Sync — Manual

Plugin version: 1.1.0
Applies to: WordPress 6.0+, PHP 7.4+ (PHP 8.1+ recommended)

Concierge Sync is the database-connected tier of the Concierge family: a
drop-in AI chat assistant that reads the site's own published content and
answers visitor questions about services, pricing rules, process and
turnaround. It links visitors to real pages and to a configured call to
action.

It is meant for sites where the client permits database access. The
public-pages companion is **Concierge Scout**, which crawls public URLs and
never reads the database. Install one per site.

Related documents:

- `CLIENT-REQUIREMENTS.md` — what a new client/site must provide before install.
- `ARCHITECTURE.md` — class map, data flow and storage layout.

## 1. How it works

1. **Read** the site's published pages (up to 80) and posts (up to 30) through
   the WordPress API, skipping cart, checkout, account, login, search, feed
   and admin paths.
2. **Digest** each entry: type, title, URL and a short summary that keeps the
   opening sentence, price/term sentences and up to two question → answer
   pairs. Raw HTML is discarded.
3. **Cache** the snapshot text in a transient for one hour. Saving, deleting,
   trashing or restoring any post clears the cache, and so does saving the
   Site Profile, so the assistant sees edits on the next chat request.
4. **Answer** from the snapshot plus your curated knowledge and policies. On
   sites above 60 entries, only the header, the curated blocks and the lines
   that match the question are sent to Gemini. The assistant may add one link
   button to a real page or to the configured CTA.

## 2. Requirements

| Item | Requirement |
|---|---|
| WordPress | 6.0 or newer |
| PHP | 7.4 or newer (8.1+ recommended) |
| Database access | The client permits the plugin to read published content |
| Outbound HTTP | The server must be able to call Google's Gemini API |
| AI | A Google Gemini API key, or `CNS_GEMINI_API_KEY` in `wp-config.php` (`CSYNC_GEMINI_API_KEY` is also accepted) |
| Page cache | Must be purged after activation and plugin updates |

Not required: WP-Cron, a sitemap, WooCommerce, or any self-fetching of the
public site. Only the CTA page is checked with a HEAD request.

## 3. Installation

1. Upload the `concierge-sync` zip through **Plugins → Add New → Upload**, or
   copy the folder to `/wp-content/plugins/`.
2. Deactivate any other concierge plugin first; only one should be active.
   Upgrading from the old "TaskTweaky AI Concierge" build? Deactivate it,
   activate **Concierge Sync**, then remove the old folder over SFTP/SSH.
   Existing settings, the key and contact channels are imported on activation.
3. Open **Concierge Sync** in the admin menu.
4. Enter the Gemini API key (leave blank on later saves to keep it), or skip
   this row entirely when the key comes from `wp-config.php` — it becomes a
   read-only note then.
5. Set the daily token budget (default 250,000 tokens; 0 = no cap).
6. Fill the Site Profile: brand, business description, font, colours,
   greeting, teaser, chips, CTA, contact channels, Policies & process,
   Knowledge base.
7. Purge the page cache, then test the chat on the front end.

The snapshot builds on the first chat request or when you click **Rebuild
knowledge snapshot**.

## 4. Site Profile guide

- **Brand name** — used in the prompt and widget header. Blank uses the site
  title.
- **Business description** — one sentence telling the assistant what the
  business does.
- **Policies & process** — facts the pages do not state: hours, response
  times, payment and delivery terms. Always sent to the assistant.
- **Knowledge base** — curated facts and FAQ pairs (`Question? Answer.`),
  always sent *before* page content, so prompt trimming can never drop them.
- **Quick questions** — up to four starter chips.
- **CTA** — label and page offered when a visitor is ready to act. The page is
  accepted even when it is not in the snapshot and is checked with a HEAD
  request; a 404 shows a warning in the admin.
- **Contact channels** — Messenger, WhatsApp and email; used when the
  assistant cannot answer or the budget runs out.
- **Colours and font** — three colours and a font stack; the widget derives
  soft backgrounds and readable text colours automatically.

Saving the profile clears the cached snapshot, so new facts apply on the next
chat request without a rebuild.

## 5. Freshness and cache

| Event | Effect |
|---|---|
| Page/post saved, deleted, trashed or restored | Snapshot cache cleared |
| Site Profile saved | Snapshot cache cleared |
| Cache expired | Rebuilt after 1 hour (10 minutes when the site has no usable content) |
| **Rebuild knowledge snapshot** | Deletes the cache and rebuilds immediately |

No cron jobs are used. Edits are visible on the next request after saving,
because WordPress clears the cache at save time.

## 6. Admin operations

- **Rebuild knowledge snapshot** — deletes the cache and builds it now; the
  result is shown as an entry count.
- **Preview knowledge sent to Gemini** — shows the current snapshot text.

Status cards show the snapshot age, entry count (pages/posts), model, API key
source and today's token usage.

Warnings shown in the panel:

- No Gemini API key configured.
- CTA page unreachable (404/500) or not set.
- Configured Gemini model missing — a fallback model is used.

## 7. Security and privacy

- Chat requests require a same-site Origin/Referer and a day-bucketed HMAC
  token embedded by the widget; cached pages stay valid for 30 days.
- Rate limits: 15 requests/minute and 60/hour per IP; body ≤ 20,000 chars;
  last 10 messages only (user ≤ 500 chars, assistant ≤ 1,200 chars).
- Daily token budget stops replies when exhausted.
- Gemini calls use a 12 s timeout, one retry on 429/5xx/timeout, a circuit
  breaker after repeated failures, and model fallback.
- Site content is treated as untrusted data (prompt-injection guarded); only
  URLs from the snapshot or the configured CTA are ever emitted as links.
- Only published pages and posts are read. The plugin does not read orders,
  customers, members, private post meta or any custom table.

## 8. Stored data

All state lives in `wp_options` (no custom tables, no files):

| Key | Type / autoload | Contents |
|---|---|---|
| `csync_settings` | option, yes | Site Profile, key fallback, budget, uninstall opt-in |
| `csync_catalog_context` | transient, 1 h | Snapshot text, counts, URLs, ids, build time |
| `csync_token_usage` | option, no | Daily Gemini token totals |
| `csync_gemini_breaker` | transient, 300 s | Circuit-breaker state |
| `csync_models_available` | transient, 12 h | Models offered to the key |
| `csync_cta_check_<md5>` | transient, 12 h / 1 h | CTA reachability result |
| `csync_rl_m_<md5>`, `csync_rl_h_<md5>` | transients, 1 min / 1 h | Per-IP rate counters |

Upgrade path: settings stored by the old "TaskTweaky AI Concierge" build
(`id_ai_settings`) are imported on activation. Uninstall removes the new keys
**and** the legacy ones **only** when "Delete settings, snapshot cache and
usage data when the plugin is deleted" is enabled.

## 9. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Chat returns 403 after update | Cached HTML lacks the new token; purge the page cache |
| Replies say the info is unavailable | Content not published, path skipped (cart/account/search), or beyond the 80/30 caps; add it to the Knowledge base |
| Snapshot shows 0 entries | No published pages/posts and no curated facts; publish content or fill the Knowledge base |
| "Budget reached" reply | Raise the daily token budget or wait for next day |
| CTA warning 404 | Fix the CTA URL in the Site Profile |
| Model warning | The key does not offer that model; replies fall back to `gemini-3.5-flash-lite` |
| Settings empty after rename | Activate the plugin once so the one-time import from `id_ai_settings` runs |

## 10. Known limits

- Only the `page` and `post` post types are read; custom post types are not
  included in this build.
- Digests are truncated (600 chars per page, 240 per post plus FAQ pairs), so
  very long pages are represented by their most relevant sentences.
- Password-protected and private content is never read.
- Pages beyond the 80-page / 30-post caps are not included.
- Edits to a page cache excluded from WordPress hooks (imported directly into
  the database) are picked up after the transient expires or a manual rebuild.

## 11. Gemini model choice and cost

The **Gemini model** field accepts any model name your API key offers that
supports `generateContent`. Chat turns here are short (last 10 messages, reply
≤ 500 output tokens, knowledge context ≤ 8,000 chars), so a cheap "lite" model
is usually enough.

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
(`CNS_GEMINI_API_KEY`), never in the database. Scout reads the same constant,
so one definition serves both plugins; `CSYNC_GEMINI_API_KEY` also works if the
site already uses it.
