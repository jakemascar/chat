=== Concierge Scout ===
Contributors: tasktweaky
Tags: ai, chatbot, sitemap, content, assistant
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI assistant that reads the site's public pages and answers visitor questions. Works on any WordPress site; only the Site Profile is site-specific.

== Description ==

Concierge Scout builds its knowledge from what any visitor can already see, so it works on any WordPress site without database schema access:

* Discovers public URLs from the WordPress sitemap (`wp-sitemap.xml`), then Yoast/Rank Math (`sitemap_index.xml`) and finally `sitemap.xml`. When no sitemap is readable it falls back to the public WordPress REST listing (`/wp-json/wp/v2/pages` and `/posts`), then to the homepage's internal links.
* Reads each page: heading/title, main content and meta description, with navigation, headers, footers and scripts stripped. Digests keep the opening sentence, price/terms sentences and up to two question → answer pairs.
* Groups pages into sections from the sitemap post types (Pages, Blog posts, custom types).
* Validates every rebuild: if fewer than 90% of pages survive, the previous snapshot is kept.
* Re-reads a rotating slice of 30 pages daily with `If-None-Match` / `If-Modified-Since`, so unchanged pages cost almost nothing.

The assistant answers only from that snapshot plus the policies and knowledge base you write, and can add one link button that points to a real page. Links are validated server-side, so the AI cannot invent URLs.

Concierge Scout is the public-pages tier of the Concierge family. Its database-connected companion, **Concierge Sync**, reads the site's published content directly and is used only when the client permits database access. Install one per site.

The plugin folder ships a `docs/` set: `README.md` (manual and operations), `CLIENT-REQUIREMENTS.md` (hand-off checklist) and `ARCHITECTURE.md` (class map, data flow, storage).

**Site Profile (the only per-site setup)**

Brand name and monogram, font family, accent / hover / header colours, greeting, teaser, up to four quick questions, CTA label and URL, policies text, an extra knowledge base (facts and FAQ pairs always sent first), Messenger and WhatsApp links.

**What it does not do**

* It does not read the database, post meta or private endpoints.
* It does not see live stock, prices held behind AJAX, or availability.
* It does not crawl URLs excluded in the Site Profile.

== Installation ==

1. Upload the `concierge-scout` folder to `/wp-content/plugins/`.
2. Activate **Concierge Scout** in Plugins. Only one concierge plugin should be active.
3. Open **Concierge Scout** in the admin menu.
4. Enter a Gemini API key, or define `CNS_GEMINI_API_KEY` in `wp-config.php` — the key row then becomes a read-only note and nothing needs to be pasted.
5. Fill in the Site Profile: brand, colours, font and chat copy.
6. Confirm the robots.txt / terms checkbox, then click **Rebuild catalog now**.
7. Watch the queue drain (batches run through WP-Cron; **Process next batch** runs one immediately), then test the chat on the front end.

For reliable batches, add a server cron job:

`*/5 * * * * php /path/to/wp-cron.php >/dev/null 2>&1`

or run `wp cron event run --due-now` every five minutes.

== Frequently Asked Questions ==

= Which pages are included? =

Every public URL the site exposes: sitemap first, then the public REST listing, then homepage links when neither exists — minus WordPress internals, cart, checkout, account, search, feeds and the excluded URLs you list.

= How fresh is the snapshot? =

A full crawl runs weekly. Thirty of the least recently read pages are refreshed daily, with conditional requests so unchanged pages are skipped. The admin panel shows the snapshot time and page count.

= Can I edit what the assistant knows? =

Yes. Policies & process and the Knowledge base in the Site Profile are sent with every answer, before any crawled page. Save and they apply immediately; no rebuild needed.

= How do I change the colours or copy? =

Everything visible is in the Site Profile. The shared widget CSS reads `--ttc-primary`, `--ttc-primary-hover`, `--ttc-header` and `--ttc-font` from those settings.

= Which Gemini model should I use? =

A lite flash model. There is no monthly subscription — Gemini bills per token, and the lite/flash models also have a free tier. `gemini-3.5-flash-lite` is the default and fallback; `gemini-2.5-flash-lite` costs less and `gemini-3.1-flash-lite` sits between them. The field accepts any model on your key that supports `generateContent`, and the admin warning shows when a name is not offered. `docs/README.md` has current prices, per-turn costs and shared-key notes.

= Can two sites share one Gemini API key? =

Yes. Keys belong to a Google Cloud project, not a domain, so two sites can run at once on one key. They then share that project's quota, rate limits and billing, and each site's daily budget counts only its own usage. For client work use one key per site so quota, billing and revocation stay separate. Keep the key in `wp-config.php`, never in the widget.

= Why did no link button appear? =

The model only adds a button for a URL that exists in the snapshot (or your CTA URL). If the page is excluded or was not crawled, the tag is stripped.

= Does it need WooCommerce? =

No. WooCommerce pages are crawled like any other page when they are public.

== Changelog ==

= 1.2.2 =
* Admin: when the API key comes from a `wp-config.php` constant, the password field is replaced by a plain note, so nobody is asked to paste a key that is already set. The status card now just says "From wp-config.php".
* Admin: the Gemini model field explains that names are checked automatically and links to the model reference.
* Docs: new "Choosing a Gemini model" section listing cheap, effective models, and a matching FAQ entry.

= 1.2.1 =
* Widget: host theme section/header spacing, decoration and pseudo-elements are now reset inside the panel, removing the large white gaps around the chat.
* Widget: the clear and close buttons carry their own tooltips instead of inheriting the header's "Drag to move" hint.

= 1.2.0 =
* Discovery: when no sitemap is readable, the crawl now falls back to the public WordPress REST listing (`/wp-json/wp/v2/pages` and `/posts`) and then to internal links found on the homepage, so the plugin works without a sitemap. Only same-site public REST reads are allowed.
* Knowledge: new Site Profile "Knowledge base" field for facts and FAQ pairs. It is sent to the assistant before crawled pages, so manual answers, prices and guarantees are never dropped by prompt trimming.
* Parsing: page digests keep the opening sentence plus price/terms sentences and up to two question → answer pairs; numbers and prices stay verbatim.
* Refresh: the daily slice rises to 30 pages and sends `If-None-Match` / `If-Modified-Since`; unchanged pages are skipped, so a 200-page site is fully revisited in about a week.

= 1.1.0 =
* Crawler: split into fetcher, parser, sitemap and snapshot classes; pages are fetched five at a time in parallel and parsed with the DOM, so a full rebuild is several times faster.
* Crawler: noindex and canonicalised pages are counted as skipped instead of failed, and the 90% snapshot check now compares against pages actually attempted.
* Crawler: atomic option locks, an hourly watchdog that restarts or stops stalled crawls, and a Stop crawl button.
* Chat: requests now need a day-bucketed site token and a same-site origin, plus a daily Gemini token budget with automatic fallback when it is reached.
* Chat: Gemini calls retry once on 429/5xx/timeout, open a short circuit breaker after repeated failures, fall back to gemini-3.5-flash-lite when the configured model is unavailable, and send only the snapshot lines relevant to the question.
* Widget: request timeout with a Retry button, clear-conversation button, focus trap, aria-expanded/controls, and contrast-aware text colours for custom accents.
* Admin: ETA, skipped counts, failed-URL list, CTA reachability check, model availability check, DISABLE_WP_CRON warning and token usage today.
* Uninstall: data is only removed when the new opt-in setting is enabled.

= 1.0.4 =
* Crawler: the next batch is scheduled as soon as the previous batch finishes instead of waiting 60 seconds, so a small site completes in minutes rather than one batch per minute.

= 1.0.3 =
* Chat: when the AI cannot answer, replies now say it does not have that detail, keep the CTA button, and show an email contact when Messenger and WhatsApp are both empty.
* Settings: new Contact email field.

= 1.0.2 =
* Admin: live crawl progress bar with an AJAX endpoint that polls every 3 seconds, updates the queue and progress cards, pauses in hidden tabs, and reloads once when the crawl finishes.
* Admin: rebuild button is disabled while a crawl is running.

= 1.0.1 =
* Widget: reset theme strong/b styling so header and launcher keep their designed size and spacing.
* Widget: teaser bubble now stays until dismissed or opened, first nudge at 4s, and nudges resume when the tab becomes visible.

= 1.0.0 =
* Generic sitemap crawler: post-type sections, content extraction, meta-description fallback.
* Site Profile for brand, colours, font, chat copy and CTA.
* Shared neutral widget with a monogram mark and PAGE_LINK buttons.
* Snapshot validation, rotating daily refresh and failure alert email.
