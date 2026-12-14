# Click Source

WordPress/WooCommerce plugin for campaign attribution: short tracking links with click counts, multi-touch cookie attribution, per-order source stamping, reports, CSV exports, and a REST API. Single file, no dependencies beyond WooCommerce.

Built and battle-tested in production: this plugin has attributed revenue across two live WooCommerce stores through high-volume SMS and email campaigns since 2025.

## How it works (the 30-second version)

```
SMS / email / ad
      │ contains
      ▼
store.com/go/my-campaign/        ← click counted + attribution cookie set HERE
      │ 302 redirect
      ▼
destination (shop page, or funnel on a subdomain — UTMs in URL for GA4)
      │ visitor browses, leaves, comes back… (cookie persists 21 days)
      ▼
checkout → order stamped with channel / campaign / creative
      ▼
Click Source → Report: orders, revenue, clicks, conv. rate per dimension
```

The URL only needs to carry attribution **once**, at the entry click. After that the HttpOnly cookie (`click_source_attrib`, 21 days, up to 10 touches within the browser-safe size budget) remembers — including across a funnel on a subdomain, because the cookie is set on the store domain during the `/go/` redirect hop, before the visitor ever reaches the funnel. A small pending cookie also preserves tags when a normal landing page is served from cache; PHP normalizes and merges it on the next dynamic request.

## The four dimensions

Every touch records up to four values (report label in parentheses where it differs):

| Dimension | UTM | Meaning | Example |
|---|---|---|---|
| Channel | `utm_source` | where the traffic comes from | `sms`, `email`, `tiktok` |
| Medium (**Outreach**) | `utm_medium` | the kind of push | `blast`, `drip`, `paid` |
| Campaign | `utm_campaign` | the push | `july-flash-sale` |
| Creative (**Execution**) | `utm_content` | individual send / variant — **globally unique** | `jul21-sms1`, `variant-a` |

Orders store the **first** touch, the **last** touch, the exact `/go/` link clicked, and the full journey. The report groups by last touch.

## Ways to tag a link

1. **Click Source links (preferred):** wp-admin → Click Source → Add New Link. Fields are URL stub (unique — taken stubs auto-suffix), destination, Channel, Campaign, Medium / outreach, then Execution. Channel, Campaign, and Medium are dropdowns of previously used values, with "＋ Add new…" at the top of each list; campaign defaults to the stub. Share `store.com/go/<stub>/`. Clicks are counted per day and orders attribute to the exact link; the list page and each link's edit screen show 30-day clicks / orders / revenue / conversion.
2. **Short params:** `?ch=sms&md=blast&cmp=july-flash-sale&cr=aud-a`
3. **Standard UTMs:** `utm_source` → channel, `utm_medium` → medium/outreach, `utm_campaign` → campaign, `utm_content` → execution. Use these when GA4 should see the traffic too. From 2.0.8, UTMs are read only when none of `ch` / `md` / `cmp` / `cr` is on the URL; if any short param is present, UTMs are ignored for attribution (they stay on the URL for GA4). Tag a URL with one dialect or the other, not a mix.
4. **Packed:** `?src=sms.blast.july-flash-sale.aud-a` (channel.medium.campaign.execution) — dots between fields, hyphens inside values. 3 parts = channel.campaign.execution; 2 = channel.campaign; a single dotless `?src=x` records as campaign only.

Clicks are only counted for `/go/` links; UTM-only traffic shows "—" in the report's clicks column (use the sending platform's click stats as the denominator there).

## Incoming parameters on `/go/` links (2.0.8)

Ad platforms append their own parameters to the final URL: Google Ads adds `gclid` (or `gbraid` / `wbraid` on iOS) plus `gad_source` / `gad_campaignid`, Meta adds `fbclid`, Microsoft `msclkid`, TikTok `ttclid`. The `/go/` redirect carries them on to the destination, so a `/go/` link can be the final URL of an ad and the platform's tag on the landing page still sees its click ID and can match the purchase conversion.

- **Attribution keys are never forwarded:** `ch`, `md`, `cmp`, `cr`, `src`, `lk` (and the `click_source_go` rewrite variable). The link stays the only source of Channel / Outreach / Campaign / Execution. Everything else is forwarded, including the visitor's `utm_source` / `utm_medium` / `utm_campaign` / `utm_content`, so GA4 sees the ad's own tagging.
- **Why forwarded UTMs can't take credit:** a `/go/` landing URL always carries the link's `cmp` (it falls back to the stub), and the landing capture ignores UTMs whenever any of `ch` / `md` / `cmp` / `cr` is present. A link with a blank Outreach stays blank instead of being filled from `utm_medium`, so the landing visit merges into the `/go/` touch.
- **Precedence:** the link's own values win, then parameters already baked into the destination URL (they are kept, never replaced), then incoming parameters whose key is not already set.
- **Limits:** keys `^[A-Za-z0-9_.\-]{1,64}$` only, values up to 512 characters (longer ones are skipped, not cut), at most 20 parameters / 2,000 characters, everything percent-encoded. Forwarded data cannot change the destination host or path. A `/go/` request with no query string produces exactly the same URL as before 2.0.8.
- **Caching:** per-click IDs make each landing URL unique. If your page cache keys on the query string, add `gclid`, `gbraid`, `wbraid`, `gad_source`, `gad_campaignid`, `fbclid`, `msclkid`, `ttclid` (and any other per-click key you forward) to its ignore / drop-query-string list (LiteSpeed's default list already covers `gclid`, `fbclid` and `utm*`), so landing pages keep being served from cache. The `/go/` request itself does no extra work beyond a few microseconds of string handling.
- **Google Ads setup:** Admin → Account settings → Auto-tagging must be on (the default) for `gclid` to be appended. Use one `/go/` link per ad group (or per Performance Max asset group) as the final URL, and one per sitelink, since Google rejects sitelinks that share a URL. Check: open `/go/<slug>/?gclid=TEST123` in a private window; the landing page's address bar should show `gclid=TEST123` next to the link's `cmp=…`, and DevTools → Application → Cookies should show `_gcl_aw` containing `TEST123`.

## Organizing and creating links

- **Nested groups:** the main Click Source → All Links page is a group-first browser: expand nested groups to reveal child groups and individual links. Assigning a link to a nested group automatically includes it in every parent group. On Add or Edit Link, **+ Add New Link Group** can create the parent at the same time: choose "＋ Add new…" in Parent link group and type the new parent name. Select loaded links and use Quick group assignment without opening their editors; each row can also move a live link to draft after confirmation. Click Source → Groups manages the hierarchy, and the original flat management table remains available in a collapsed section.
- **Copy links:** use Copy beneath one tracking link, or select several links and choose “Copy tracking links” from Bulk actions. Copies are drafts and retain destination, attribution dimensions, and groups without inheriting click history.
- **Bulk Create Outreach:** creates up to 100 links in one group. Choose shared Channel, Campaign, Outreach, a default destination, and publish/draft status, then enter a title, URL stub, globally unique Execution, and (optionally) a per-link Destination URL for every row. A row with its own destination uses it; a blank one uses the default (2.0.8). The group can be existing or newly created beneath another group.

## When does an order count as a conversion?

Attribution is **stamped** at order creation (the moment "Place Order" is clicked — the last moment the cookie is reachable), for both classic and Checkout Block/Store API checkouts. It **counts** in the report while the order's status is Processing or Completed. Pending/failed/on-hold orders are stamped but not counted until they progress; cancelled/refunded orders drop out retroactively. Customer acquisition is written only when an attributed order first reaches a counted status. Orders are dated by creation in the WordPress site timezone, not payment.

## Where results live

- **Click Source → Report** — collapsed, click-to-expand sections in Channel → Campaign → Outreach → Execution → Link order. It reports cookie-based (Direct) clicks, orders, revenue, click conversion rate, and AOV. Custom ranges are capped at 365 days. “Rebuild data” runs in short resumable reset/order steps to stay below hosting time limits. From 1.18.0, daily clicks and those aggregates live in derived tables (`wp_click_source_clicks`, `wp_click_source_agg_days`, `wp_click_source_agg_combos`); frozen `_click_source_*` order meta is unchanged.
- **Orders list** — "Attribution" column per order; the Marketing Attribution panel shows last-touch Direct values, first touch, and journey stats.
- **Export orders CSV** — one row per order with Direct first/last/journey fields. Short, locked AJAX batches avoid hosting timeouts; temporary files are AES-256-GCM encrypted, user-bound, and purged when stale.
- **Export summary CSV** — one row per dimension value with orders, revenue, clicks, and conversion rate (`export_schema_version` 2; audience/indirect/assist columns were removed in 1.17.0).
- **REST API** — `GET /wp-json/click_source/v1/attribution?days=30` returns Direct aggregates. Add `&detail=1&page=1&per_page=100` for paginated per-order rows (`per_page` maximum 250). `GET /wp-json/click_source/v1/links` returns the Tracking Links catalog for database hierarchy sync. Responses include `plugin_version` and `export_schema_version`. Auth: HTTP Basic with a WordPress **Application Password** for a WooCommerce manager.
- Attribution meta (`_click_source_*`) also rides along in the standard WooCommerce REST API's order `meta_data`.

## Standalone redirect mode (2.0.1+)

The plugin can hand the public `/go/` hot path to a companion edge redirect service (a small standalone HTTP service — **not included in this repo**; the signed HTTP contract is described below and in the code) that handles public redirects, cookies and buffered click counts. WordPress remains the source of truth for link definitions, reporting and order attribution. To remove web-server/PHP worker pressure, route `/go/` **before** the origin web server, not through a proxy pass on the same server. Normal landing-page/checkout traffic still reaches WordPress. **The plugin is fully functional without this** — the PHP `/go/` handler is the default and stays available as the fallback.

The bridge is off by default. Configure a store identifier (any short slug naming this site to the edge service) and a shared per-store secret, matching the edge service's configuration:

```php
define( 'CLICK_SOURCE_EDGE_ENDPOINT', 'http://127.0.0.1:8787' );
define( 'CLICK_SOURCE_EDGE_STORE', 'mystore' );
define( 'CLICK_SOURCE_EDGE_SECRET', '<at-least-32-random-characters>' );
define( 'CLICK_SOURCE_EDGE_SYNC_ENABLED', true );
define( 'CLICK_SOURCE_EDGE_REDIRECTS_ENABLED', false );
```

HTTP is allowed only for the exact loopback host/port above. Remote endpoints require HTTPS. Existing constant names and signed API contracts are unchanged.

Link saves write a local outbox row. A serialized background sender syncs definitions with retries/backoff; daily reconciliation repairs drift. Absolute click snapshots import every five minutes, applying only the delta from the last snapshot. This avoids duplicate imports and preserves pre-cutover counts. Ensure cron/Action Scheduler runs independently of visits to /go/.

Rollout:

1. Deploy the edge service without changing public routing; verify loopback health with a synthetic canary link.
2. Configure the plugin with both flags false, then enable sync only. Wait for catalogue reconciliation and a successful import; resolve any retries.
3. Route one real WordPress-created canary link directly to the edge service. Test HTTPS cookie acceptance, pending-before-linked order, counts/imports, disabled/unknown links and checkout attribution. Synthetic canaries alone do not prove order attribution. Do not load-test production.
4. Expand to all of `/go/*` after the canary passes, then set `CLICK_SOURCE_EDGE_REDIRECTS_ENABLED=true` to disable the origin PHP handler. **Before this step, the edge service must forward incoming query parameters the same way the PHP handler does since 2.0.8** (see "Incoming parameters on `/go/` links": drop the attribution keys, keep destination parameters, same limits). Otherwise ad click IDs such as `gclid` are lost the day routing flips and ad-platform conversion matching breaks. It must also always put at least one of the link's `ch` / `md` / `cmp` / `cr` on the landing URL, with `cmp` falling back to the stub as the PHP handler does: forwarded UTMs are safe only because a short param is always present. Deploy plugin 2.0.8 (the new landing-capture rule) before the edge service starts forwarding UTMs.

The plugin redirect flag controls only PHP, not the edge service or public routing. Give the edge service its own kill switch; when its redirects are off it should return 503 rather than silently assuming a PHP fallback. Roll back to a known-good edge release or a separately prepared static map, not campaign traffic through WordPress.

## Install / update

### Catalog under a `wc-` namespace (2.0.4)

`GET /wp-json/wc-click-source/v1/links` is the same catalog as `click_source/v1/links`:
same callback, same `manage_woocommerce` check, same `plugin_version` /
`export_schema_version` envelope. The difference is who can authenticate it.
WooCommerce authenticates its REST consumer keys only on namespaces that start
with `wc/` or `wc-`, so under this alias an external reader can send the store's
WooCommerce key (HTTP Basic `ck_...:cs_...`) and never touch WordPress's
Application Password login. The key's user must hold `manage_woocommerce` and
the key needs read permission.

### Optional private sync runner (2.0.3)

For hosts where Action Scheduler is unreliable under load, the non-autoload
option `click_source_edge_private_runner=1` moves link-outbox delivery, click
imports and link reconciliation to an external bounded WP-CLI runner (e.g. a
systemd timer); order-reporting retries are unchanged. Do not enable this
option without such a runner and an active timer: ordinary scheduled sync
callbacks become no-ops. Flag-off restores normal scheduling. The runner still
shares WordPress/MySQL resources; it just doesn't execute in the web server.

1. Plugins → Add New → Upload Plugin → `click-source.zip` (build it with `npm run zip`) → Activate. On later updates, upload again and choose "Replace current with uploaded" — the zip's folder is always `click-source/` so WordPress upgrades the entry in place. **Never use Plugins → Delete to update**: Delete runs `uninstall.php`, which drops the click/report/edge tables, all tracking links and groups, and every `click_source_*` option. If a stale copy under a different folder ever has to go, deactivate it and remove the folder over SFTP/SSH. Confirm the plugin folder has **no** `.git` directory.
2. **Settings → Permalinks → Save** once, so `/go/` URLs resolve.
3. **When edge mode is not active, exclude `/go/*` from page caching** (cache plugin / CDN). The PHP fallback sends no-store/no-cache headers as defense in depth, but an explicit cache bypass is still required.
4. **Do not let attribution cookies bypass the page cache.** After a `/go/` click (and on any UTM landing), visitors carry `click_source_attrib` and `click_source_attrib_pending`. `/go/` itself must stay uncached; the rest of the store should still cache.

   **Cloudflare (yes, this is the right place for the edge):**
   - Caching → Cache Rules: keep (or add) a rule that **bypasses cache for `/go/*`**.
   - Do **not** add `click_source_attrib` or `click_source_attrib_pending` to a “Bypass cache on cookie” rule. Cloudflare’s default cache key does **not** include cookies; a bypass-on-cookie rule is what would uncache campaign visitors.
   - If you use **Automatic Platform Optimization (APO)** for WordPress, open the APO / Cloudflare WordPress plugin cookie list and confirm those two names are **not** treated as session cookies that force a miss.
   - Custom cache keys that include cookies are Enterprise-only; if you have one, do not put these two names in the Cookie include list.
   - Verify: click a `/go/` link, then load the homepage and check `cf-cache-status: HIT` (and `cf-apo-via: cache` if APO is on).

   **Origin cache plugin** (LiteSpeed, WP Rocket, nginx FastCGI): leave these cookies out of “never cache cookies.” The homepage HIT has to happen at the origin too, or Cloudflare will see `Cache-Control: private` / `Set-Cookie` and bypass. LiteSpeed `CacheKeyModify -qs:utm*` (DROPQS) is fine: the pending-cookie script is in every storefront footer and reads `location.search` in the browser. Optionally also DROPQS `ch`/`md`/`cmp`/`cr`/`src` for cache hit-rate — `/go/` still bypasses cache and sets the HttpOnly cookie server-side.
5. **Rate-limit `/go/*` at the edge.** Security → WAF → Rate limiting rules: e.g. 20 requests / 10 seconds per IP on `/go/*` → JS challenge (not block — a real SMS blast can burst). `/go/*` already bypasses cache, so this sits next to that rule. Prefer challenge so legitimate bursts still redirect; the goal is to stop counting abusive traffic. If there is no edge WAF, skip this — do not add an in-PHP counter. If **Wordfence** rate limiting is on, check Firewall → Rate Limiting before a blast so it does not throttle legitimate `/go/` bursts.
6. Test in incognito: hit a `/go/` link → land on destination with params → `click_source_attrib` cookie visible in DevTools → place a test order → it appears in the Report.

## Gotchas

- `/go/` destinations may be the store or any subdomain of its root domain. Extra owned hosts can be added with the `click_source_extra_go_hosts` option or `click_source_extra_go_hosts` filter; they apply only during a `/go/` redirect, not to `wp-login.php?redirect_to=`. The extra-host list is empty by default. A destination that is itself a `/go/` URL on this site (or a subdomain) is rejected and those clicks fall through to the shop. An allowlisted *external* host that redirects back to this site's `/go/` is a browser loop the plugin cannot see — do not point extra-hosts at another `/go/`.
- After updating, **Settings → Permalinks → Save** once so the `/go/<slug>/` rewrite is registered. While edge redirects are disabled, the plugin still intercepts the path in PHP at `plugins_loaded` (before WooCommerce `init` and the theme).
- Empty/looping destinations fall through to `home_url( '/shop/' )`. Confirm the shop permalink is `/shop/` (WooCommerce → Settings → Products → Shop page).
- Some SMS/marketing platforms' trigger links (e.g. GoHighLevel) redirect to their configured URL *exactly* — bake all params into the destination; params appended to the short link are dropped.
- Attribution is per-browser: cross-device buyers and people who never passed a tagged link land in the untracked bucket (undercounted, never miscounted).
- Dimension values are grouped by exact string — `sms` ≠ `SMS`. Keep a shared naming doc.

## Changelog

See [CHANGELOG.md](CHANGELOG.md). Every change bumps the version header and adds an entry.

## Development

Tests are PHPUnit against the WordPress test library — see [tests/README.md](tests/README.md). `npm run zip` builds the installable zip via `git archive` (dev files are excluded through `.gitattributes` `export-ignore`).

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
