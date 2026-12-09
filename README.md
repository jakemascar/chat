# TaskTweaky AI chat

WordPress plugins for an AI concierge that answers visitor questions from a
site's public pages.

## Layout

| Path | Plugin | Tier |
|---|---|---|
| `wordpress/concierge-scout/` | Concierge Scout | Public pages only; never reads the database |
| `wordpress/ai-concierge/` | AI Concierge | Database-connected tier; used only when the client permits site access |

Each plugin folder is a complete, installable WordPress plugin. Build the
install zip from the plugin folder itself; zips are not tracked.

## Docs

Every plugin ships its own manual:

- `docs/README.md` — operations manual
- `docs/CLIENT-REQUIREMENTS.md` — hand-off checklist
- `docs/ARCHITECTURE.md` — classes, data flow and storage
