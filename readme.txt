=== Click Source ===
Contributors: joaomstaziaki
Tags: attribution, tracking links, utm, woocommerce, campaign tracking
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2.0.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Campaign tracking links with click counts, multi-touch attribution cookies, and WooCommerce order attribution.

== Description ==

Click Source answers "which campaign made this order?" without an external analytics stack.

* Short `/go/<stub>/` tracking links with per-day click counts and auto-suffixed unique stubs.
* Multi-touch attribution: an HttpOnly first-party cookie remembers up to 10 touches for 21 days, across subdomain funnels and cached landing pages.
* Four dimensions per touch — channel, medium, campaign, creative — settable via tracking links, short params, standard UTMs, or a packed `?src=` format.
* Works as an ad's final URL: ad-platform click IDs (`gclid`, `gbraid`, `wbraid`, `fbclid`, `msclkid`, `ttclid`, …) and the ad's own UTMs are carried through the `/go/` redirect, so the platform can still match conversions and GA4 sees the ad's tagging, while the link stays the only source of attribution.
* Bulk-create up to 100 outreach links at once, with a shared default destination and optional per-link destinations.
* WooCommerce orders are stamped at creation with first touch, last touch, the exact link clicked, and the full journey; the report counts them only in Processing/Completed.
* Collapsed drill-down report (clicks, orders, revenue, conversion rate, AOV), orders-list column, encrypted CSV exports, and an authenticated REST API.
* Optional hand-off of the public redirect hot path to a standalone edge service, with signed sync and reconciliation (the plugin is fully functional without it).

Single file, no dependencies beyond WooCommerce. Built and battle-tested in production through high-volume SMS and email campaigns.

== Installation ==

1. Upload the `click-source` folder to `/wp-content/plugins/`, or upload the zip via Plugins → Add New.
2. Activate the plugin.
3. Save Settings → Permalinks once so `/go/` URLs resolve.
4. Exclude `/go/*` from page caching (cache plugin / CDN).

See the README for cache-plugin specifics, the edge service bridge, and the REST API.

== Changelog ==

See CHANGELOG.md in the repository: https://github.com/joaomstaziaki/click-source-plugin
