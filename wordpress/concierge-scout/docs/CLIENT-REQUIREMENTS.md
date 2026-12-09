# Concierge Scout — Client Hand-off Checklist

Use this one-page list before installing the plugin on a client site.
Concierge Scout reads only public pages; no database access is needed or
requested.

## 1. Access and permissions we need

- [ ] WordPress administrator account (or someone who can install plugins)
- [ ] Permission to run automated reads of the site's public pages
      (robots.txt / terms confirm it; client signs the consent checkbox)
- [ ] A Google Gemini API key owned by the client, or approval to create one
      with their billing account (pay-as-you-go per token, no monthly fee —
      see `docs/README.md` §11)
- [ ] Page-cache / CDN access (or a client contact) to purge the cache after
      activation and updates

## 2. Hosting checks (one minute)

| Check | Pass when |
|---|---|
| PHP | 7.4 or newer (8.1+ preferred) |
| WordPress | 6.4 or newer |
| Outbound HTTP | Server can request its own public domain |
| Scheduling | WP-Cron enabled, or a server cron exists / can be added |
| Sitemap | `wp-sitemap.xml` / `sitemap_index.xml` / `sitemap.xml` loads, or `/wp-json/wp/v2/pages` is public |
| Public pages | Key pages load for a logged-out visitor (not behind a WAF challenge) |

If sitemap, REST and homepage links are all blocked, the crawl cannot start.

## 3. Brand and content inputs

- [ ] Brand name and monogram initial
- [ ] Font family (must already be loaded by the site)
- [ ] Accent, hover and header colours (hex)
- [ ] Greeting, teaser text, up to four quick questions
- [ ] Primary CTA: label + URL (verify the page returns 200)
- [ ] Contact channels: Messenger, WhatsApp, email
- [ ] Policies & process: hours, response times, payment/delivery terms
- [ ] Knowledge base: 10–30 facts and FAQ pairs the pages state badly or not at all
- [ ] Pages that must never be quoted (excluded URL prefixes)

## 4. Site Profile fields (admin)

Brand name · font · colours · greeting · teaser · quick questions · CTA label
and URL · Policies & process · Knowledge base · Messenger · WhatsApp · contact
email · excluded URLs · max pages · batch size · robots consent · daily token
budget · delete-data-on-uninstall.

## 5. Acceptance test after install

1. Activation seeds defaults and schedules the crawler.
2. First rebuild completes; admin shows a snapshot timestamp and page count.
3. Ask three real questions (price, process, contact) and confirm answers
   match the pages or the curated knowledge.
4. One link button appears only for a real page.
5. Rate limits and the daily budget are configured with the client.
6. Cache purged; the widget opens and answers on the live site.

## 6. What the client should know

- Edits to pages appear after the next daily refresh of that page, the
  weekly full crawl, or a manual **Rebuild catalog now**.
- The plugin does not read orders, customers, members or private content.
- Pages behind login are invisible to the assistant by design.
- Uninstalling keeps data unless the opt-in delete setting is enabled.

## 7. Not in this product

- Database-connected features (exact live stock/prices from post meta,
  order lookups, member areas) — those belong to the database-connected tier.
- JS-only rendered content, or sites that block automated public reads.
- Content beyond the configured `max_pages` cap (default 200).
