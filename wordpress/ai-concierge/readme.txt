=== TaskTweaky AI Concierge ===
Contributors: tasktweaky
Tags: chat, ai, concierge, customer support
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI website concierge that answers from your published pages and links visitors straight to the right page or task form.

== Description ==

Adds a chat widget to the site. The assistant is grounded in the site's own published pages and posts plus the policy text you save in settings, and answers questions about services, pricing rules, process and turnaround.

When the visitor is ready to act, the assistant appends a single validated link tag that the widget renders as a button, for example "Submit a Task". Only page URLs that exist in the site snapshot (or the configured task-form URL) can be linked.

This plugin reads content from the site database. It does not crawl or call any other service.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open **TaskTweaky AI** in the admin menu.
4. Save the Gemini API key (or define `ID_AI_GEMINI_API_KEY` in `wp-config.php`).
5. Review policies, the task-form URL and the button label, then save.
6. Open the front end and click the chat launcher. The snapshot is built on the first chat request; use **Rebuild knowledge snapshot** after large content changes.

== Frequently Asked Questions ==

= Which pages are included? =

Published pages and posts. Cart, checkout, my-account, my-tasks, login, search and feed URLs are skipped automatically.

= How do I change the colours? =

The widget ships with the tasktweaky palette (`#ff5b4a` actions, `#5b3cf5` header). Edit `assets/css/concierge-widget.css` if the brand changes.

= Why does a link button not appear? =

The AI may only link to pages that appear in the snapshot or the configured task-form URL. Rebuild the snapshot after adding a page.

== Changelog ==

= 1.0.2 =
* Chat: when the AI cannot answer, replies now say it does not have that detail, keep the Submit a Task button, and show an email contact when Messenger and WhatsApp are both empty.
* Settings: new Contact email field.

= 1.0.1 =
* Widget: reset theme strong/b styling so header and launcher keep their designed size and spacing.
* Widget: teaser bubble now stays until dismissed or opened, first nudge at 4s, and nudges resume when the tab becomes visible.

= 1.0.0 =
* First tasktweaky build: database-backed site snapshot, PAGE_LINK action tags, tasktweaky-themed widget.
