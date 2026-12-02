=== Dragon Broken Links - Broken Link Checker & 404 Fixer ===
Contributors: dragoncoreltd
Tags: broken links, broken link checker, link checker, dead links, 404
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.4.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Broken link checker that runs on your own server: find and fix dead internal, external and image links. No cloud, no credits, no monthly limits.

== Description ==

Dragon Broken Links is a broken link checker that scans your posts, pages and every other public post type (WooCommerce products included) for links, images, embeds and media that no longer work, and lets you fix them without leaving WordPress. The checking runs on your own server - there is no third-party checking service, no account, no per-link credits and no monthly quota. Everything is free: there is no paid version.

An external link only counts as broken after it fails three checks a few hours apart, and answers that usually mean bot-blocking or rate limits are kept apart for you to review, so you are not sent chasing links that were only down for a moment.

https://www.youtube.com/watch?v=XB8C7uvfPl0

= Why this one =

Most broken-link plugins either meter the free version to a few hundred links a month or push the real checking into a paid cloud subscription. Dragon Broken Links does the opposite: **internal and external checking is free and unlimited**, and it is built to be a good citizen on your server and on the sites it checks.

= What it checks =

* **Links, images, embeds and media** in every published post, page, product and custom post type - including inside reusable (synced) patterns, wherever they sit in the layout - with no link limit. Narrow the list of post types under Settings if you want to.
* **Internal links without touching your site** - resolved against your database: links to deleted, trashed, unpublished or renamed content, and images missing from your uploads folder, are flagged instantly with no requests to your own server.
* **Videos that disappeared** - YouTube and Vimeo videos, added with the Embed block or linked, are checked with the provider itself, because a deleted video's page still loads. A deleted video is reported as not found; a private one, or one whose owner turned embedding off, as Needs review. Embeds from other providers are checked like any other link.
* **External links politely** - one request per unique URL no matter how many posts use it, a few at a time, never more than a handful to the same site in one go.
* **Menus and site editor templates** - custom links in your classic menus, and the templates, template parts and navigation menus you have edited in the site editor (for the active theme), including navigation and social icon links. On by default, because visitors see these links on every page; untick them under Settings if you do not want them.
* **Custom fields and comments, if you want them** - tick *Custom fields* or *Approved comments* under Settings to also check web addresses in public custom fields and links in approved comments. Both are off by default because each adds a database query for every post read. A post is read again when one of its comments is approved, edited or removed.

= No false alarms =

* A link is only marked **Broken** after a hard failure (404, 410, dead domain, connection refused) is confirmed on three separate checks.
* A first failure shows as **Suspected** and is re-checked before it counts.
* Ambiguous answers (bot-blocking 403s, rate limits, timeouts, server errors) go to **Needs review**, never counted as broken.
* Servers that refuse HEAD requests get a second, body-free GET before the answer counts.

= Fix in place =

* **One calm report**: views on the left, the problem links in the middle, and the link you pick opens on the right with what went wrong, where it appears and how to fix it. Each address is listed once, however many posts use it.
* **Fix it everywhere it appears**: type the new address once, then save it in each post or page - block-editor aware, so both the block data and the rendered HTML are updated together and the editor never reports invalid content. Or remove the link and keep its text.
* **Undo**: every fix, removal and dismissal can be undone from the message that confirms it.
* **Images**: pick a replacement from the Media Library. When an uploaded image has gone missing but a file with the same name is still in your Media Library, the report suggests it.
* **Redirected links**: working links that permanently moved (every redirect a 301 or 308) are listed under Redirected with their new address, and one click updates each place to it. Temporary redirects (302, 303, 307) and links through well-known link shorteners are never listed; to keep any other link as it is, add it under Excluded addresses.
* Dismiss a URL everywhere it appears, and bring it back later from the Dismissed view, exactly where it was (Broken, Needs review, Suspected or Redirected).
* Re-check any single link on demand.
* **Keyboard friendly**: arrow keys move through the list, Enter opens a link, J and K step to the next and previous link, Esc closes it.
* **Scan now** with live progress, plus a background re-check every 15 minutes that works through every link on the cadence you choose - daily, weekly, monthly or never (a very large site, or slow hosts, can take longer).
* **WP-CLI**: `wp dragon-broken-links scan`, `list` and `recheck` for large or headless sites.

= Your rules, your team =

* **Excluded addresses**: list URLs, domains, subdomains or URL patterns with `*` (such as `https://amzn.to/*`) under Settings, and matching links are skipped and shown under Excluded. A line that is not a rule is refused and named, never dropped silently.
* **Editors can use the report**: let editors scan, re-check, dismiss and fix links in the posts they can edit, while settings and bulk tools stay with administrators.

= Bulk tools =

* **Replace a domain** across every broken, suspected and needs-review link at once - for a site that moved, or a linked site that changed its address. Only the domain changes; the rest of each link stays as written, and on posts and pages each change creates a revision you can restore. Links it cannot change (in custom fields, comments, menus, synced patterns, posts you cannot edit, or pages built with Elementor, Beaver Builder or Bricks) are counted, and page-builder pages are named so you can fix them in the builder.
* **Dismiss all needs-review links** in one click.
* **Export to CSV**: the broken and needs-review links, one row for each place a link is used, with status, type and post.

= Alerts and scheduled scans =

* **Email alerts** (off until you switch them on): when a scan finds links that have newly become broken, one email lists them. It goes to the site admin email, or to the addresses you enter. No email is sent when nothing new broke.
* **Scheduled full re-scan**: every post is read again in the background, weekly by default (or daily, or off), so links that reach a post without it being saved - imports, custom fields, changes made outside the editor - are found too.

= Secure by design =

External checks refuse to reach private, internal, link-local, cloud-metadata and reserved addresses, re-validate every redirect hop, pin the connection to the address that was validated, and never read more than the first few kilobytes of a response.

= Works with Dragon Redirect Manager =

If [Dragon Redirect Manager](https://dragoncore.ltd/plugins/dragon-redirect-manager) is active, a broken internal link gets a one-click **Create redirect** action, so you can point the old address somewhere sensible without leaving the report.

= Free and unlimited =

Everything above is free and unlimited - no link cap, no cloud account, no credits.

= Multisite =

Works per site. Each site has its own report, settings and background re-check; there is no network-wide view.

== External services ==

This plugin makes no connection to Dragon Core or any third-party checking service, and sends no data about your site anywhere.

YouTube and Vimeo videos are checked through the provider's public oEmbed endpoint (`https://www.youtube.com/oembed` and `https://vimeo.com/api/oembed.json`) instead of the page, because a deleted video's page still loads: the request asks whether that one video still exists, from your own server, with the same User-Agent and safety rules as any link check. It is only made for video links and embed blocks your own content contains. [YouTube terms](https://www.youtube.com/t/terms), [Google privacy](https://policies.google.com/privacy), [Vimeo terms](https://vimeo.com/legal), [Vimeo privacy](https://vimeo.com/legal/privacy/policy).

To test an external link it sends an HTTP HEAD request (then a GET, if HEAD is refused) to that URL from your own server, once per unique URL, with the User-Agent `Mozilla/5.0 (compatible; DragonBrokenLinks/<version>; +https://dragoncore.ltd/plugins/dragon-broken-links)`. The linked site therefore sees a normal request for that page coming from your server's IP address; nothing about your site, its content or its users is included. Internal links are checked against your database and are never requested, with one exception: a Media Library file that another plugin (an offload or CDN plugin) serves from a different address is requested at that address, the same way as an external link. Requests to private, loopback, link-local and reserved addresses are refused.

If you switch on email alerts, the alert email is sent with WordPress's own mail function (`wp_mail()`) to the addresses you enter (or the site admin email), through whatever mail setup your site already uses. It contains your site's name, the broken links and a link to the report. The plugin itself makes no other connection for it.

== Installation ==

1. Install and activate the plugin from the Plugins screen, or upload the `dragon-broken-links` folder to `/wp-content/plugins/`.
2. Go to **Tools → Broken Links**.
3. Press **Scan now**. Links are re-checked automatically in the background afterwards.

== Frequently Asked Questions ==

= Does it use an external service? =

No. There is no cloud account, no API key, no per-link credits, and nothing is reported to Dragon Core or anyone else. The only outbound traffic is the request your server makes to each external link to see whether it still works, and, for YouTube and Vimeo videos, to the provider's oEmbed endpoint (see "External services" above).

= Is there a limit on links or scans? =

No. Every unique URL is checked once per cycle, however many posts link to it, and there is no cap on links, posts or scans.

= What is the difference between Broken, Suspected and Needs review? =

**Broken** - failed on three separate checks with a hard error (404, 410, no such domain, connection refused). **Suspected** - failed once; it is re-checked before it counts as broken. **Needs review** - the site answered but ambiguously (403, 429, timeout, server error), which is often bot-blocking rather than a dead page; open it, and dismiss it if it works.

= Why is a working link shown as "Needs review"? =

Some servers answer automated requests with a 403, 429 or a timeout even though the page is fine for real visitors. Rather than cry wolf, Dragon Broken Links flags those for you to decide, and never counts them as broken automatically.

= Will checking links slow down or overload my site? =

No. External links are checked in small, throttled batches within a fixed time budget, and each unique URL is checked only once. Internal links are resolved from the database rather than by making requests to your own site.

= Does it check images? =

Yes - `<img>` sources, plus iframes, video, audio, embeds and embed blocks (YouTube, Vimeo and the other providers the Embed block supports) in your posts and pages. A YouTube or Vimeo video is checked with its provider, so a deleted or private video is reported even though its page still loads; fixing it changes the embed block itself, and removing it takes the block out. Internal images are checked against the uploads folder (including resized variants); external ones are requested like any other link. Gallery thumbnails and `srcset` variants of an image that exists are not checked separately.

= Can I schedule scans? =

Yes. Links are re-checked automatically in the background (every 15 minutes, working through every link daily, weekly or monthly - your choice under Settings), and a post is re-scanned whenever you save it. On top of that, every post is read again on a schedule - weekly by default, or daily, or off - under **Settings → Full re-scan**.

= Does it scan WooCommerce products and custom post types? =

Yes. Every public post type is scanned by default - posts, pages, WooCommerce products and any custom post type your theme or plugins register. Untick the ones you do not want under **Settings → What to scan**.

= Does it scan comments or custom fields? =

Yes, if you switch it on: tick **Custom fields** and/or **Approved comments** under **Settings → What to scan**. Links found there are reported with the post they belong to. Fixes and removals from the report, and domain replace, only change post content, so fix those links where they are stored (the report tells you when a link is in a custom field or comment).

= Can it email me when a link breaks? =

Yes. Tick **Email alerts** under Settings. When a scan finds links that have newly become broken, you get one email listing them, sent to the site admin email or to the addresses you enter. Links that were already broken are not sent again, and no email goes out when nothing new broke. A link that breaks when you re-check it by hand is sent straight away, or with the running scan's email if a scan is in progress. The email uses your site's normal mail setup, so if other WordPress emails reach you, these will too.

= Can I change a domain in all my links at once? =

Yes: **Tools → Broken Links → Bulk tools → Replace a domain** points every broken, suspected and needs-review link on the old domain at the new one. Working links are left alone. Links it cannot change are counted in the result, and pages built with a page builder are named.

= Can I export the report? =

Yes: **Bulk tools → Export findings (CSV)** downloads the broken and needs-review links, one row for each place a link is used.

= I'm coming from Broken Link Checker - can I keep my dismissed links? =

Yes. If Broken Link Checker's data is still in your database, **Bulk tools → Import from Broken Link Checker** carries your dismissed links over so you do not have to re-triage them. Nothing is removed from Broken Link Checker.

= My scan does not seem to run on its own. =

Background scanning uses WP-Cron, which only runs when your site gets traffic. On a quiet site, click **Scan now**, or run `wp dragon-broken-links scan` from WP-CLI. If WP-Cron is turned off on your site, the report says so: background checks then run only when your server calls wp-cron.php on a schedule.

= Does editing a link change my content safely? =

Yes. Fixes are applied through the block parser, updating both the block data and the rendered HTML together, so the editor never reports invalid content. Classic (non-block) content is handled too, and on posts and pages every fix creates a revision you can restore from (some post types, such as WooCommerce products, keep no revisions). Right after a fix or removal, Undo in the confirmation puts the content back as it was, as long as nobody has changed the post since. Removing a link from a button keeps the button and its text. Pages built with Elementor, Beaver Builder or Bricks keep their own copy of the content, so their links are fixed in the builder; the report says so and offers to open the page.

= Can I stop some links from being checked? =

Yes. Under **Settings → Excluded addresses**, enter one rule per line: a full URL (`https://example.com/page`), a domain (`example.com`, which also covers `www.example.com`), every subdomain of a domain (`*.example.com`), or a URL pattern with `*` as a wildcard (`https://amzn.to/*`). Domains are not case-sensitive; paths are. Matching links leave the report straight away and are listed under **Excluded**; remove a rule and its links are checked again. A line that is not a rule is not saved, and a notice names it.

= What does the Redirected view show? =

Links that work but whose every redirect is permanent (301 or 308) and ends at a different address - a page that moved, or a site that changed domain. Open one and the new address is filled in for you: save it in each place, with the same revision-safe edit as any other fix. Temporary redirects (302, 303, 307) and links through well-known link shorteners (such as bit.ly, t.co and amzn.to) are never listed, and neither are moves that only add https, www or a trailing slash. To keep any other link as it is, add it under **Settings → Excluded addresses**. A link joins the view when it is next checked.

= Can editors use the report? =

Yes. Under **Settings → Who can use the report**, choose **Editors and administrators**. Anyone who can edit other people's posts can then open the report, scan, re-check and dismiss links, and fix links in the posts they can edit. Fixing templates needs the right to edit the theme. Settings, Bulk tools, the CSV export, the import and Create redirect stay with administrators.

= Does it check menus and templates? =

Yes, by default. **Navigation menus** covers the custom links in your classic menus (Appearance → Menus); they are reported with the menu they are in and changed there. **Templates and navigation (site editor)** covers the templates, template parts and navigation menus you have edited in the site editor, for the active theme; their links are fixed from the report like a post's. A theme's own template files are not read. Untick either under **Settings → What to scan**.

= Does it work on multisite? =

Yes, per site: each site keeps its own report, settings and background re-check.

== Screenshots ==

1. The report: views on the left and every problem link in one list, each address once with what went wrong, how many places use it and when it was last checked.
2. Pick a link and it opens beside the list: what is wrong, the new address, and a Save for each place it appears. Places the plugin cannot change, such as Elementor pages and menus, open where they are changed.
3. A missing image: choose a replacement from the Media Library, or take the suggested file with the same name.
4. Suspected links failed their first check. They are checked again a few hours apart before they count as broken, so a site that was only down for a moment is not reported.
5. Settings: what is scanned, how often, excluded addresses, email alerts and who can use the report.
6. Bulk tools: replace a domain across every failing link, dismiss all needs-review links, export to CSV, and import dismissed links from Broken Link Checker.

== Upgrade Notice ==

= 1.4.5 =
A broken link that answers a re-check unclearly no longer has to be confirmed all over again, and no longer sends a second alert email for the same break.

= 1.4.4 =
Saving a fix now tells you whether the new address works, Scan now checks the listed problems again, and links inside synced patterns point you to the pattern instead of offering a Save that cannot work.

= 1.4.3 =
Broken Links now uses the design kit shared by the Dragon plugins. The screens work exactly as before.

= 1.4.2 =
Tidier report controls and columns on laptop screens, a status key that stays out of the way, and a clearer Settings screen.

= 1.4.1 =
Embed blocks are now read and checked, and YouTube and Vimeo videos are checked with their provider, so a deleted video is reported. Bring it back puts a dismissed link back exactly where it was.

= 1.4.0 =
A redesigned report: pick a link, see what is wrong, and fix it in every place it appears, with Undo. Import from Broken Link Checker moves to Bulk tools.

= 1.3.0 =
Adds exclusion rules, a Redirected view with one-click Use final URL, report access for editors, and scanning of menus and site editor templates (on by default). Edit URL now edits in place in the report.

= 1.2.1 =
Working links to PDFs and other files are no longer reported as broken when the file sits beside WordPress with a space in its name, at the site root of a WordPress installed in its own folder, or in the Media Library but served from a CDN or cloud storage.

= 1.2.0 =
Adds email alerts, a weekly full re-scan (on by default, can be turned off), optional custom field and comment scanning, domain find-and-replace, bulk dismiss and CSV export. Alerts and custom field and comment scanning stay off until you switch them on.

= 1.1.13 =
Fixes for Elementor pages, button links and phone links, and a faster first scan on sites with many links to one website.

= 1.1.12 =
Security checks now run inside every report action. The report and fixes work as before.

= 1.1.11 =
Confirmed broken links stay confirmed, and upgrades no longer stop with an error.

= 1.1.10 =
Faster internal link checking and more accurate reports.

= 1.1.9 =
Translation-ready throughout.

= 1.1.6 =
A redirect target without a #fragment now inherits the fragment of the address it was redirected from (RFC 9110), so the recorded final address of a redirect chain is complete. Reported by Mike Kuketz.

= 1.1.5 =
Fixes four edge cases in link fixing and redirect following reported by Mike Kuketz: data-href/data-src attributes are no longer rewritten, URL matching is case-sensitive, relative redirect targets resolve per RFC 3986, and a failed save is reported as a failure.

= 1.1.4 =
Adds a one-time WordPress.org review prompt on the Broken Links screen after your first scan or fix. No other changes.

= 1.1.3 =
Every public post type (products and custom post types included) is now scanned, and the background re-check cadence is yours to choose. Click Scan now once after updating to read the newly covered content.

= 1.1.2 =
Copy polish only. If you are on 1.0.x, see the 1.1.0 notes - that update fixes a bug that could corrupt other blocks in a post when a link was edited or removed.

= 1.1.1 =
The report's status key is now visual. If you are on 1.0.x, see the 1.1.0 notes - that update fixes a bug that could corrupt other blocks in a post when a link was edited or removed.

= 1.1.0 =
Important: fixes a bug where editing or removing a link could corrupt other blocks in the same post. Also flags deleted pages and missing images properly, keeps your dismissals across edits, and checks links far faster in the background. Update straight away.

== Credits ==

The WordPress.org listing icon is drawn with glyphs from Lucide (https://lucide.dev), ISC License. Copyright (c) for portions of Lucide are held by Cole Bemis 2013-2022 as part of Feather (https://feathericons.com, MIT License). All other copyright (c) for Lucide are held by Lucide Contributors 2022. The plugin itself does not include these icons.

== Changelog ==

= 1.4.5 =
* Fixed: a link already confirmed as broken that answered a re-check unclearly (a timeout, a refusal or a server error) lost its failed-check count, had to fail three more checks hours apart, and then sent a second "newly broken" alert email for the same break. It now keeps its count, is listed as Broken again on its next failure, and is not emailed twice. Only a link that worked in between counts as newly broken. Since 1.4.4 re-checks every listed problem on Scan now, this could happen on any scan.

= 1.4.4 =
* New: saving a fix checks the new address. An address on your site is checked with the save, and any other address straight after it, so the message says "The new address works" or that it does not, and a mistyped address is listed at once instead of after the next scan.
* Fixed: a link that a post only shows through a synced pattern no longer offers "Save here", which the plugin then refused. The place names the pattern and offers Edit pattern, since the change has to be made there and reaches every post that uses it.
* Fixed: Scan now checks every link listed as Broken, Needs review or Redirected again, instead of only the links that were due, and says how many posts it read and links it checked. Suspected links keep their schedule, since their failed checks only count when they are hours apart.
* Fixed: Scan now clears places recorded in posts that were unpublished or deleted while the plugin was not running.
* Changed: a classic menu place says which menu location shows it, or that none does, so it is not confused with a block navigation menu of the same name.
* Changed: on a phone, the reading pane's Re-check and Dismiss buttons keep their words. The Dismissed pane no longer repeats itself.

= 1.4.3 =
* Changed: the screens now use the design kit shared by the Dragon plugins, so Broken Links, Checkout Guard and Speed Doctor look and behave alike. Everything works as before. Labels next to Settings and Bulk tools controls are set in semibold, and on narrow screens the last-scan line sits above the Scan now button.

= 1.4.2 =
* Fixed: on a typical laptop screen the report's search, type and sort controls no longer leave the sort menu alone on a second line. They sit in one row when there is room, and stack neatly when there is not.
* Fixed: the report's columns are rebalanced so "Found in" gets more room, and hovering a cut-off address, problem or post title shows it in full.
* Changed: "What the statuses mean" opens on your first visit only, and stays folded after that unless you open it.
* Changed: Settings is easier to scan. The two groups under What to scan are labelled, the longer explanations are behind "How this works", and every section has a one-line description.

= 1.4.1 =
* New: embed blocks (YouTube, Vimeo and the other providers the Embed block supports) are read and checked. YouTube and Vimeo videos, embedded or linked, are checked through the provider's oEmbed endpoint, so a deleted video is reported as "Video or embed not found" and a private one, or one whose owner turned embedding off, as Needs review. Embeds from other providers, and anything the provider does not answer clearly, are checked as a page, as before.
* New: Save changes an embed block's address and the address shown in it together, so the block stays valid in the editor; Remove takes the embed block out. Undo works for both.
* Changed: Bring it back puts a dismissed link back exactly where it was (Broken, Needs review, Suspected or Redirected) with its failed-check count, and queues it for the next background check instead of checking it at once, so no alert is sent again. Links dismissed before this version, and links imported from Broken Link Checker, are checked again at once as before.

= 1.4.0 =
* New: the report is redesigned as one screen: views on the left, the problem links in the middle, and the link you pick opens on the right with what went wrong, where it appears and how to fix it. Each address is listed once, with the number of places it appears; 25 per page. Click a column heading to sort by it.
* New: fix a link in every place it appears: type the new address once, then save it in each post or page. Places the plugin cannot change (pages built with Elementor, Beaver Builder or Bricks, and menus) are listed with a button that opens them where they are changed.
* New: Undo in the confirmation after a fix, a removal or a dismissal. A fix is only undone while nobody has changed the post since.
* New: choose a replacement image from the Media Library, and a suggestion when a missing upload has a file with the same name elsewhere in the Media Library.
* New: Needs review links start with "Check it yourself": open the link, and dismiss it if it works.
* New: keyboard support: arrow keys move through the list, Enter opens a link, J and K step to the next and previous link, Esc closes it.
* New: Report and Settings links on the Plugins screen.
* Changed: the first scan counts links that failed their first check, and the report says when they will be confirmed, so a first scan whose dead links are all external no longer reads as "0 broken".
* Changed: Settings and Bulk tools are redesigned to match the report, and Import from Broken Link Checker moves from Settings to Bulk tools.
* Changed: the report's fonts ship inside the plugin; nothing is loaded from outside.

= 1.3.0 =
* New: "Do not check these links" under Settings. One rule per line: a full URL, a domain (`example.com` also covers `www.example.com`), every subdomain (`*.example.com`) or a URL pattern with `*` (`https://amzn.to/*`). Matching links are excluded at once and listed under the new Excluded view; removing a rule brings its links back on the next check. Lines that are not rules are refused and named, never dropped silently.
* New: a Redirected view lists working links whose every redirect is permanent (301 or 308) and ends at a different address, with a one-click Use final URL that rewrites the link through the same block-aware edit as Edit URL. Temporary redirects (302, 303, 307) and links through well-known link shorteners are never listed, and neither are moves that only add https, www or a trailing slash; to keep any other link as it is, add it under Do not check these links. The shortener list can be changed with the `dragonbrokenlinks_shortener_hosts` filter. Existing links join the view as they are re-checked.
* New: "Who can use the report" under Settings. With editors allowed, anyone who can edit other people's posts can scan, re-check, dismiss and fix links in the posts they can edit. Settings, Bulk tools, the CSV export, the import and Create redirect stay with administrators.
* New: navigation menus and site editor templates are scanned. Custom links in classic menus are reported with their menu and changed under Appearance > Menus; templates, template parts and navigation menus edited in the site editor (active theme) are read like posts and fixed from the report by users who can edit the theme. Both are on by default, on new sites and on sites updating from an earlier version, because visitors see these links on every page; untick them under Settings > Also scan.
* New: navigation link and social icon blocks, which keep their address only in the block, are now checked wherever they are used.
* Changed: Edit URL and Create redirect now edit the address in place in the report row instead of a browser prompt, and results and errors show as notices at the top of the report, announced to screen readers.
* The link database gains one column for the Redirected view; it is added automatically on update.

= 1.2.1 =
* Fixed: working links to PDFs and other files were reported as broken in three cases: a file beside WordPress whose name has a space or other encoded character (such as /downloads/Info%20Blatt.pdf), a file at the site root when WordPress is installed in its own folder, and a Media Library file that a plugin (such as an offload or CDN plugin) serves from another address instead of this server. That file is now checked at the address visitors get, so it still shows as broken if it is missing there too. Links already reported clear on their next re-check.

= 1.2.0 =
* New: email alerts. Switch them on under Settings to get one email listing the links that have newly become broken when a scan finishes. They go to the site admin email or to the addresses you enter, and nothing is sent when nothing new broke.
* New: scheduled full re-scan. Every post is read again in the background, weekly by default (daily or off under Settings), so links added without the post being saved are found. It uses the existing background re-check, a little at a time.
* New: optional scanning of public custom fields and approved comments (off by default). A post is read again when one of its comments is approved, edited or removed.
* New: a Bulk tools tab with site-wide domain find-and-replace across broken, suspected and needs-review links (pages built with Elementor, Beaver Builder or Bricks are skipped and named), a button to dismiss every needs-review link, and a CSV export of the findings.
* The plugin no longer links to Dragon Broken Links Pro: the features above are now built in. If the Pro add-on is installed, deactivate it; the built-in versions stay off while it is active. Its settings are not carried over, so turn on email alerts and custom field or comment scanning under Settings afterwards. Webhook and Slack alerts and the scan history chart are not part of the plugin.

= 1.1.13 =
* Fixed: Edit URL and Remove link no longer report success on pages built with Elementor, Beaver Builder or Bricks, where the change could not reach the live page. The report now says to fix the link in the builder and opens the builder for you.
* Fixed: removing the link from a button keeps the button and its text instead of making the button disappear.
* Fixed: short phone, SMS and fax numbers (such as tel:911) are no longer reported as broken pages. Rows already reported for them clear on the next scan.
* Faster scanning when many links point to one website: links to other websites are no longer held up behind them, and background checks continue every couple of minutes until the queue is clear, still checking each website politely.
* On sites with WP-Cron turned off, the report explains that background re-checks need a server cron job.
* Uninstall removes the plugin's scheduled checks on every site, and so does network deactivation (on very large networks, uninstall does it).
* The FAQ no longer promises a revision for post types that keep none, such as WooCommerce products.

= 1.1.12 =
* Every report action (scan, re-check, edit, unlink, dismiss, restore, create redirect) checks its security token and your permission itself.
* Fixed: a malformed edit or redirect request gets a clear error instead of a server error.
* Fixed: uninstall deletes data only when the opt-in is clearly on (1, true, yes or on), not for a value set to "false" or "no".

= 1.1.11 =
* Fixed: re-reading a post no longer resets its links' history, so confirmed broken links stay broken and alerts do not repeat.
* Fixed: a one-time error on the first request after some upgrades.
* Links caught by a redirect show as redirected, and Create redirect re-checks the link straight away.
* A link whose host changes (for example after moving from staging) is re-classified and checked again.
* Tab counts match the listed rows. On subdirectory multisite, links to sibling sites are no longer reported as broken.
* Uninstall runs per site on multisite.

= 1.1.10 =
* Internal links and images are no longer held to the per-host limit meant for external sites, so large sites are checked much faster.
* Links inside synced patterns are found inside layout blocks, and can be fixed from the report.
* Excluded links are reviewed again when an exclusion rule is lifted, and links no post contains any more are removed.
* Tab counts now match the listed links.

= 1.1.9 =
* Every screen, email and alert is now translatable, so community translations from translate.wordpress.org cover the whole plugin. Counts use proper plural forms, and numbers and dates follow your site's language.
* Scan progress reads naturally in every language.

= 1.1.8 =
* Corrected the readme: Dragon Broken Links Pro is an annual licence, not a one-time purchase. No code changes.

= 1.1.7 =
* An "Upgrade to Pro" link on the Plugins screen, a one-line pointer at the foot of the plugin's own screens, and a single dismissible note once the plugin has done its job. All three disappear when the Pro add-on is active; nothing in the free plugin is locked or changed.
* The Pro card on the settings screen is hidden once Pro is active.

= 1.1.6 =
* Fixed: when a redirect chain sets a #fragment on one hop and a later hop has none, the fragment is now carried to the final address as RFC 9110 requires (/start redirected to /middle#new and then to /target is recorded as /target#new). Fragments are never sent to the server.
* Thanks to Mike Kuketz (kuketz-blog.de) for the report.

= 1.1.5 =
* Fixed: Edit link and Remove link only touch real href and src attributes. Attributes such as data-href, data-src and xlink:href were also matched and could be changed.
* Fixed: Edit link and Remove link match the URL value case-sensitively. Two links differing only in letter case are no longer both changed when only one was chosen.
* Fixed: relative redirect targets (Location headers such as ?x=1, #section, ./page or ../page) are resolved per RFC 3986, so the redirect is followed to the right address.
* Fixed: when WordPress refuses to save the updated post, the fix is reported as failed instead of as done.
* Thanks to Mike Kuketz (kuketz-blog.de) for reporting all four.

= 1.1.4 =
* Asks for a WordPress.org review once, only on the Broken Links screen and only after a scan has finished or a link has been fixed. "Maybe later" snoozes it for a month and "No thanks" is permanent.
* Listing title, description and tags now say what the plugin does, so it is easier to find in the plugin directory.

= 1.1.3 =
* New: every public post type is scanned - WooCommerce products and custom post types included - with a checklist under Settings to narrow it down.
* New: the background re-check cadence is a setting: daily, weekly, monthly or never.
* Changed: sites updating from 1.1.2 re-read all content on the next scan so the newly covered post types are picked up.

= 1.1.2 =
* Copy: plainer punctuation throughout the report, settings and documentation.

= 1.1.1 =
* Report: the status key is now three labelled pills instead of a paragraph, so Broken / Suspected / Needs review are recognisable at a glance.
* Report: dismissed and not-yet-checked rows get a neutral pill.

= 1.1.0 =
* Fixed: editing or removing a link could corrupt the other blocks in that post (JSON escapes in block attributes such as `&`, `--` or backslashes lost their backslash on save). Every fix is now saved exactly as the editor would.
* Fixed: dismissed links (including those imported from Broken Link Checker) were forgotten when the post containing them was next edited.
* Fixed: a link to a domain that no longer exists was reported as "needs review" instead of broken.
* Fixed: "Remove link" did nothing for URLs containing a query string.
* Fixed: "Create redirect" on a query-style link (/?p=123) would have redirected the homepage; such links now explain why they cannot be redirected.
* Fixed: switching the weekly re-check back on after turning it off left every already-checked link never re-checked.
* New: internal links to deleted, trashed, draft or renamed pages are now detected (old slugs are followed), and internal images missing from the uploads folder are flagged - all from the database, with no requests to your own site.
* New: iframes, video, audio, embeds and reusable (synced) patterns are scanned.
* New: Dismissed view with a Restore action; the report shows counts per view, a plain-English reason for every link, a status legend and a proper first-run message.
* Improved: background re-checks now run every 15 minutes within a fixed time budget, so sites with many thousands of links get through them in about a week; "Scan now" always re-reads every post, never runs two scans at once, and shows which phase it is in.
* Improved: servers that refuse HEAD get a body-free GET before the answer counts, reducing false "needs review" results.
* Security: the connection is pinned to the address that passed the private-network check, closing a DNS-rebinding window; multicast, NAT64, 6to4, Teredo, documentation and benchmark ranges are refused; a redirect back onto your own site is never followed; no more than 64 KB of any response is read.
* Housekeeping: the manual scan stays inside PHP's time limit; the uninstall opt-in now removes every trace; the cron event self-heals on sites that never ran the activation hook.

= 1.0.8 =
* Critical fix: the admin area could show a fatal error on sites running 1.0.4–1.0.7 because the Broken Link Checker import helper was not being loaded. Every admin screen now loads correctly. Please update straight away.

= 1.0.7 =
* Reliability: the background re-check now stops within a fixed time budget so a large backlog can never overrun a single cron run.

= 1.0.6 =
* Compatibility: tested up to WordPress 7.1.
* Housekeeping: corrected the contributor name in the plugin readme.

= 1.0.5 =
* Documentation: clarified that link checking requests external URLs from your server while using no third-party service.

= 1.0.4 =
* Data safety: uninstalling the plugin no longer deletes its data unless you explicitly opt in first (new setting under Settings) - a reinstall now picks up exactly where you left off.
* New: one-click import of your dismissed links from Broken Link Checker, so a site switching over does not have to re-triage.

= 1.0.3 =
* Polish: one-row toolbar (scan, status, filters and search together), always-visible row actions, segmented filter control, more breathing room under the admin bar, and severity markers that now survive WordPress core's last-row style. Grammar fix in the scan summary.

= 1.0.2 =
* New look: the report and settings now wear the Dragon design system - clearer status pills with reason codes, severity markers on rows, monospace URLs, and a consistent Dragon Core header. No behaviour changes.

= 1.0.1 =
* Added a filter so Dragon Broken Links Pro can scan additional content sources such as custom fields and comments.

= 1.0.0 =
* Initial release.
