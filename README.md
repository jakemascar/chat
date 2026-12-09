# Concierge chat plugins

WordPress AI concierge plugins that answer visitor questions from a site's own
content. One codebase, two tiers, chosen by the access the client permits.

## Plugins

| Path | Plugin | Tier |
|---|---|---|
| `wordpress/concierge-scout/` | **Concierge Scout** | Public pages only; crawls sitemaps and public URLs and never reads the database |
| `wordpress/concierge-sync/` | **Concierge Sync** | Database-connected tier; reads published content directly and stays in sync on save; use only when the client permits site access |

Each plugin folder is a complete, installable WordPress plugin. Build the
install zip from the plugin folder itself; zips are not tracked.

## Docs

- `wordpress/concierge-scout/docs/` — operations manual, client requirements and architecture.
- `wordpress/concierge-sync/docs/` — operations manual, client requirements and architecture.
- `wordpress/concierge-scout/readme.txt` — install steps, FAQ and changelog.
- `wordpress/concierge-sync/readme.txt` — install steps, FAQ, model guidance and changelog.
