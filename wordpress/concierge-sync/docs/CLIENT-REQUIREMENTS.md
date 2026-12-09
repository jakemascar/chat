# Concierge Sync — Client Hand-off Checklist

Use this one-page list before installing the plugin on a client site.
Concierge Sync reads the site's published content from its database, so
database access permission is required. It does not read or crawl public URLs.

## 1. Access and permissions we need

- [ ] WordPress administrator account (or someone who can install plugins)
- [ ] Written confirmation that the client permits the plugin to read
      published pages and posts from the site's database
- [ ] A Google Gemini API key owned by the client, or approval to create one
      with their billing account (pay-as-you-go per token, no monthly fee —
      see `docs/README.md` §11)
- [ ] Page-cache / CDN access (or a client contact) to purge the cache after
      activation and updates
- [ ] SSH/SFTP access to remove any previous concierge plugin folder

## 2. Hosting checks (one minute)

| Check | Pass when |
|---|---|
| PHP | 7.4 or newer (8.1+ preferred) |
| WordPress | 6.0 or newer |
| Outbound HTTPS | Server can reach `generativelanguage.googleapis.com` |
| Scheduling | Not required — no cron jobs are used |
| Database | Standard WordPress database; the plugin uses the WordPress API |

## 3. Brand and content inputs

- [ ] Brand name (and the initial used as the monogram)
- [ ] One-sentence business description
- [ ] Font family (must already be loaded by the site)
- [ ] Accent, hover and header colours (hex)
- [ ] Greeting, teaser text, up to four quick questions
- [ ] Primary CTA: label + URL (verify the page returns 200)
- [ ] Contact channels: Messenger, WhatsApp, email
- [ ] Policies & process: hours, response times, payment/delivery terms
- [ ] Knowledge base: 10–30 facts and FAQ pairs the pages state badly or not at all

## 4. Site Profile fields (admin)

Brand name · business description · font · colours · greeting · teaser ·
quick questions · CTA label and URL · Policies & process · Knowledge base ·
Messenger · WhatsApp · contact email · daily token budget ·
delete-data-on-uninstall.

## 5. Acceptance test after install

1. Deactivate and remove any earlier concierge plugin; activate Concierge
   Sync. Existing settings from the old TaskTweaky AI Concierge build are
   imported automatically.
2. Click **Rebuild knowledge snapshot**; the admin shows an entry count and
   snapshot age.
3. Ask three real questions (price, process, contact) and confirm answers
   match the published pages or the curated knowledge.
4. Edit one page, save it, and confirm the next chat answer reflects the edit
   without a manual rebuild.
5. One link button appears only for a real page or the configured CTA.
6. Rate limits and the daily budget are configured with the client.
7. Cache purged; the widget opens and answers on the live site.

## 6. What the client should know

- Edits to published pages and posts are visible on the next chat request;
  their save clears the knowledge cache automatically.
- Only published pages and posts are read. Orders, customers, members,
  private post meta and custom tables are never accessed.
- Password-protected and private content is invisible to the assistant.
- Custom post types are not included in this build.
- Uninstalling keeps data unless the opt-in delete setting is enabled.
- Only one concierge plugin should be active on a site.

## 7. Not in this product

- Public-page-only mode for sites that forbid database access — use
  **Concierge Scout** for that tier.
- Order lookups, member areas or live stock from custom tables.
- Custom post type content (pages and posts only in this build).
- Automated crawling, sitemaps or cron-based refresh; content freshness comes
  from save hooks and the one-hour cache.
