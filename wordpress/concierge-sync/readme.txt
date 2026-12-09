=== Concierge Sync ===
Contributors: tasktweaky
Tags: chat, ai, concierge, customer support
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Concierge Sync is the database-connected tier of the Concierge family: an AI chat assistant that answers from the site's own published content and links visitors straight to the right page or form.

== Description ==

Adds a chat widget to the site. The assistant is grounded in the site's own published pages and posts plus the facts, policies and FAQs you save in the Site Profile, and answers questions about services, pricing rules, process and turnaround.

This build is for sites where the client permits database access. Content is read directly from the database on the first chat request and cached; publishing or editing a page rebuilds the cache automatically. For sites that only permit public page access, use **Concierge Scout** instead — the public-pages tier that crawls the site without ever reading the database.

When the visitor is ready to act, the assistant appends a single validated link tag that the widget renders as a button, for example "Get started". Only URLs that exist in the site snapshot or the configured CTA URL can be linked.

All business-facing copy — brand name, description, greeting, teaser, quick questions, colours, font, policies and contact channels — is editable under **Concierge Sync → Site Profile**, so the same plugin fits any WordPress site.

The plugin folder ships a `docs/` set: `README.md` (manual and operations), `CLIENT-REQUIREMENTS.md` (hand-off checklist) and `ARCHITECTURE.md` (class map, data flow, storage).

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open **Concierge Sync** in the admin menu.
4. Save the Gemini API key (or define `CNS_GEMINI_API_KEY` in `wp-config.php`; `CSYNC_GEMINI_API_KEY` also works).
5. Review the Site Profile: brand, description, greeting, quick questions, CTA URL and label, policies and contact channels.
6. Open the front end and click the chat launcher. The snapshot is built on the first chat request; use **Rebuild knowledge snapshot** after large content changes.

== Frequently Asked Questions ==

= What is the difference between Concierge Sync and Concierge Scout? =

**Concierge Sync** (this plugin) reads the site's own database, so it sees published content immediately and refreshes the cache when a page is saved. **Concierge Scout** is the public-pages tier: it crawls sitemaps and public URLs only, never touching the database, so it works on sites where that is the only access the client grants. Use one per site, chosen by the access the client permits.

= Which pages are included? =

Published pages and posts. Cart, checkout, my-account, login, search and feed URLs are skipped automatically; the plugin never edits theme, plugin or core files.

= How do I make it fit another site? =

Everything visitors see comes from the Site Profile: colours, font, title, greeting, teaser, quick questions and CTA. Saving the profile clears the cached snapshot so the new facts are used on the next chat request.

= Which Gemini model should I use? =

Any Gemini model that supports `generateContent`. There is no monthly subscription — Gemini bills per token, and most models also have a free tier. `gemini-3.5-flash-lite` is the default and fallback; `gemini-2.5-flash-lite` costs less and `gemini-3.1-flash-lite` sits between them. Model names and prices change; check Google's documentation before raising limits. If the configured model stops being offered, replies fall back to `gemini-3.5-flash-lite` and the settings screen shows a warning. `docs/README.md` has current prices, per-turn costs and shared-key notes.

= Can two sites share one Gemini API key? =

Yes. Keys belong to a Google Cloud project, not a domain, so two sites can run at once on one key. They then share that project's quota, rate limits and billing, and each site's daily budget counts only its own usage. For client work use one key per site so quota, billing and revocation stay separate. Keep the key in `wp-config.php`, never in the widget.

= How do I change the colours? =

Set **Accent**, **Accent hover** and **Header** in the Site Profile. The widget derives soft backgrounds and readable text colours automatically; no CSS edits are needed.

= Why does a link button not appear? =

The AI may only link to pages that appear in the snapshot or the configured CTA URL. Rebuild the snapshot after adding a page.

= What happens when the daily budget runs out? =

The assistant stops calling the API and replies with the contact details from the Site Profile. Raise **Daily token budget** or set it to 0 for unlimited.

== Changelog ==

= 1.1.0 =
* Renamed from TaskTweaky AI Concierge to Concierge Sync. Settings, the Gemini key (including the old `ID_AI_GEMINI_API_KEY` constant) and contact channels are carried over.
* Security: signed chat token, same-host origin check, 20,000 character body cap and IP rate limits on the chat endpoint.
* Gemini client: 12 second timeout, one retry on 429/5xx/timeout, circuit breaker, automatic fallback when the configured model disappears, and daily token budget.
* Content: excerpt digests with prices and FAQ pairs, curated facts and policies always sent first, and relevance-based retrieval on larger sites.
* Site Profile: brand, business description, greeting, teaser, quick questions, font, three colours, CTA label/URL, facts and contact channels are all editable.
* Widget: request timeout with Retry, "Start a new conversation", teaser dismiss button, focus trap, accessible panel labelling and theme-proof CSS.
* Admin: status cards (snapshot, entries, model, API key, tokens today), CTA and model warnings, and a synchronous rebuild button.
* Uninstall: optional opt-in removal of settings, snapshot cache and usage data.

= 1.0.2 =
* Chat: when the AI cannot answer, replies now say it does not have that detail, keep the Submit a Task button, and show an email contact when Messenger and WhatsApp are both empty.
* Settings: new Contact email field.

= 1.0.1 =
* Widget: reset theme strong/b styling so header and launcher keep their designed size and spacing.
* Widget: teaser bubble now stays until dismissed or opened, first nudge at 4s, and nudges resume when the tab becomes visible.

= 1.0.0 =
* First tasktweaky build: database-backed site snapshot, PAGE_LINK action tags, tasktweaky-themed widget.
