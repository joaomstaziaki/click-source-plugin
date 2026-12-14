# Changelog — Click Source

## 2.0.8 — 2026-12-14
- Bulk Create Outreach: each link row has an optional **Destination URL** (`bulk_destination_row[]`). A row that sets one gets that destination; a blank row uses the shared field, now labelled **Default destination URL** and no longer HTML-required. Server-side, every row must resolve to a destination (own or default) or the form errors naming the row; each resolved destination is loop-checked against `/go/` the same way the single Add Link form is. Rows are still created with `meta_input`, so edge sync sees the final `_click_source_dest`. No meta key or meaning changes; `_click_source_dest` is per-link as it always was.
- `/go/` redirects now carry the visitor's own query parameters on to the destination. Google Ads appends `gclid` (or `gbraid` / `wbraid` on iOS) to every ad's final URL; the redirect used to rebuild the Location from only the link's ch / md / cmp / cr and drop everything else, so the Google tag on the landing page never saw the click ID, `_gcl_aw` was never set, and purchase conversions could not be matched to the ad (smart bidding bid blind; GA4 showed the traffic as organic / referral). Click Source's own Direct credit was never affected.
- New `click_source_go_redirect_url( $dest, $link_args, $query )` builds the Location; the handler passes the raw query string from `REQUEST_URI` (not `$_GET`, so web-server rewrite parameters are never forwarded and keys keep their exact spelling). Precedence: the link's own ch / md / cmp / cr always win (same `add_query_arg` call as before, so a request with no query string produces a byte-identical URL), parameters already on the destination are kept and never replaced, then filtered incoming parameters are appended only when the key is not already set.
- Never forwarded (`CLICK_SOURCE_GO_DROP_PARAMS`, case-insensitive): `ch`, `md`, `cmp`, `cr`, `src`, `lk`, `click_source_go`. A forwarded `md` on a link with no Outreach would fill the blank field and steal last-touch credit from the link. Everything else is forwarded, including the visitor's `utm_source` / `utm_medium` / `utm_campaign` / `utm_content` (so GA4 sees the ad's own tagging), `gclid`, `gbraid`, `wbraid`, `gad_source`, `gad_campaignid`, `fbclid`, `msclkid`, `ttclid`, `utm_term`, `utm_id`, and any other vendor parameter.
- Landing capture: UTMs are now read only when none of `ch` / `md` / `cmp` / `cr` is on the URL. Before, each field fell back to its UTM separately, so `?cmp=x&utm_medium=cpc` recorded Outreach `cpc`. Now a URL carrying any short param takes its touch from the short params alone, and UTM-only URLs behave as before. This is what makes forwarding UTMs safe: a `/go/` landing URL always carries the link's `cmp`, so a forwarded `utm_medium` can no longer fill a blank Outreach and create a second, unlinked touch. It also fixes the same split for destinations with UTMs baked in. The logic moved into `click_source_attrib_touch_from_query()` (used by the `init` hook); the footer script for cached pages applies the same rule. Packed `?src=` is unchanged.
- Behavior change to note: a hand-built URL that mixes short params and UTMs (for example `?cmp=x&utm_source=email`) now records only `cmp`. Tag a URL with one dialect or the other.
- Limits (the query string is public input): key must match `^[A-Za-z0-9_.\-]{1,64}$` (array keys such as `gclid[]` are skipped), values with control bytes or longer than 512 characters are skipped rather than truncated, the first occurrence of a repeated key wins, at most 20 parameters and 2,000 appended characters, keys and values `rawurlencode`d. Forwarded data cannot change the destination host or path; `wp_safe_redirect` still validates the host. The added cost on a `/go/` request is pure string work, about 6 µs, with no extra queries or HTTP calls.
- Nothing stored changes: no meta key, cookie, table, REST route, or report field. Click counting, the attribution cookie, the host allowlist, `no-store` headers and the early `plugins_loaded` handler are unchanged. Rolling back to 2.0.7 loses no data.
- Deployment notes: per-click IDs make each landing URL unique, so add the per-click keys you forward to your page cache's ignore-query-string list to keep landing pages cached. An edge redirect service must apply the same forwarding rule and drop list, and always put the link's `cmp` (stub fallback) on the landing URL, before `/go/*` is routed to it (README, standalone redirect mode, rollout step 4). Deploy this plugin version first: forwarded UTMs are safe only with the new landing-capture rule in place.
- Test: `tests/phpunit/test-go-passthrough.php` (22 cases: click IDs and UTMs forwarded, attribution keys dropped, link / destination precedence including destination UTMs over incoming ones, fragment, bad keys / arrays / control bytes, size and count limits, encoding, host and path unchanged, no-query regression, forwarded landing touch merges into the `/go/` touch, a blank link field is not filled from a forwarded UTM, capture ignores UTMs beside short params, UTM-only and packed `src` capture unchanged, footer script follows the same rule).

## 2.0.7 — 2026-12-05
- Add Link field order: URL stub, destination, Channel, Campaign, Medium, Execution.
- "＋ Add new…" is at the top of the Channel, Campaign, and Medium menus.
- Link Groups can create a new parent group from the add-group form.
- Links page: Add New Link is left of Bulk Create Outreach. A link in a subgroup is listed only there. Ungrouped shows its published-link count.
- Report columns: Clicks, Direct orders, Direct conv. rate, AOV, Direct revenue.
- Groups: Quick Edit includes Parent Link Group, bulk actions can move selected groups under one parent, and the parent menu can create a parent.

## 2.0.6 — 2026-11-24
- Admin wording only. The wp-admin menu now reads "Click Source" instead of "Tracking Links", and its screens and messages say "link" instead of "tracking link" (All Links, Add New Link, Edit Link, "Copy links" bulk action, notices and errors). The `click_source_link` post type, its capabilities, and every `click_source_` key, cookie, table and REST route are unchanged, so existing links, groups and report data carry over untouched.

## 2.0.5 — 2026-11-24
- Renamed the plugin display name from "Click Source" to "Click Source" (header, admin notices, docs, repo). **The installed folder and main file stay `click-source/click-source.php`** so WordPress treats the upload as an update of the active plugin, not a second plugin; the release zip is still `click-source.zip` (`npm run zip`). No `click_source_` key, cookie, table, REST namespace, or Action Scheduler group changed.
- README install step no longer says "delete the old entry first": Plugins → Delete runs `uninstall.php` (since 1.18.2), which drops the derived tables, every tracking link and group, and every `click_source_*` option. The folder is frozen precisely so that step is never needed.

## 2.0.4 — 2026-11-02
- `GET /wp-json/wc-click-source/v1/links` serves the Tracking Links catalog with the same callback, capability check and envelope as `click_source/v1/links`. WooCommerce authenticates its consumer keys on any `wc-` namespace, so an external reader can read the catalog with the store's WooCommerce API key instead of a WordPress Application Password. Motivation: a production store-side change once broke Application Password login for every account and took the catalog feed down with it; the WooCommerce key kept working throughout. `click_source/v1` is unchanged (frozen namespace); nothing else in the plugin changes. The constant is `CLICK_SOURCE_REST_WC_NAMESPACE`.
- Test: `tests/phpunit/test-rest-wc-namespace.php` (both routes registered, anonymous refused, shop manager served).

## 2.0.3 — 2026-09-07
- Added opt-in private systemd sync for link outbox, click imports and paginated reconciliation only. These three hooks no longer enqueue shared Action Scheduler/WP-Cron work in private mode, and existing queued callbacks are inert.
- Reuses the existing outbox and stores only import cadence/reconciliation cursor in non-autoloaded operational options. A nonblocking private lock, 20-second work budget, two-second bridge request timeout and existing systemd limits bound resource use.
- Order-attribution metadata and reporting retries, schema/cleanup behavior, shared scheduler concurrency, public redirects and API contracts are unchanged. Default mode remains the existing scheduler for unconfigured sites.

## 2.0.2 — 2026-09-07
- Retired automatic legacy audience cleanup by operator request. Activation and admin visits no longer start the purge; existing queued callbacks and direct legacy cleanup calls are inert. Historical Indirect/Assist order metadata, audience tables, options and files are preserved.
- Removed the obsolete cleanup-in-progress warning without falsely marking the purge complete. Indirect/Assist matching remains disabled; Direct attribution, click/report migration and Bun synchronization are unchanged.

## 2.0.1 — 2026-09-06
- The existing signed bridge now supports the standalone Bun redirect service with unchanged API, configuration constants, cookie names, and attribution metadata.
- Allowed the exact HTTP loopback endpoint `http://127.0.0.1:8787`; remote endpoints still require HTTPS. Pausing synchronization no longer re-enables the origin PHP redirect handler when its separate disable flag is set.
- Bulk-created links supply destination/dimensions through `meta_input` before save hooks; bulk-created and duplicated links are also queued after their final metadata is saved.
- Serialized outbox processing with the existing cross-request mutex prevents overlapping scheduled senders from replaying older link data out of order.

## 2.0.0 — 2026-09-02
- Added an opt-in Cloudflare edge bridge. Tracking-link saves enter a durable MySQL outbox and sync to the Worker with signed, idempotent requests; publishing, drafting, trashing, deleting, and renaming links all produce the correct active/disabled edge records.
- Added signed absolute click-snapshot imports every five minutes. Edge totals are stored separately and applied to the existing daily/lifetime counters as deltas, so retries are idempotent and pre-cutover WordPress clicks are preserved.
- `CLICK_SOURCE_EDGE_SYNC_ENABLED` enables synchronization without changing public traffic. `CLICK_SOURCE_EDGE_REDIRECTS_ENABLED` disables the PHP `/go/` handler only when the full endpoint/store/secret configuration is valid, allowing a two-stage rollout.
- Action Scheduler calls now verify that an action ID was created and fall back to WP-Cron when WooCommerce has loaded the API before initializing its data store.
- Legacy click/aggregate migrations now check every destination write and commit before deleting source postmeta/options. Failed table creation or writes stop the migration and retain the source data.

## 1.19.4 — 2026-08-26
- Aggregate sync memos the last written counted/snapshot signature instead of a boolean, so a second status change in the same request (CLI, cron, bulk) can decrement. Trash and permanent delete now subtract the stored snapshot (HPOS + legacy post storage). Identical re-syncs still skip.

## 2026-08-26 — staging smoke.ps1 (not a plugin release)
- `$home` renamed (`$homeResp`) so PowerShell no longer fatals on the automatic `$HOME`. `Get-GoSlug` uses `$($prefix)posts` and `mysqli_report(MYSQLI_REPORT_OFF)` so slug lookup can fail closed instead of exit 255.

## 1.19.3 — 2026-08-26
- Report row expand no longer shows "No further breakdown" for channels that have campaigns. AJAX sends `Y-m-d` range strings; the branch query ran them through `click_source_attrib_day()`, which casts to int (`2026-08-01` → timestamp 2026 → 1970) and scanned an empty date range.

## 1.19.2 — 2026-08-26
- CPT capabilities no longer map the singular meta caps (`edit_post` / `read_post` / `delete_post`) to `manage_woocommerce` — WordPress registers those values as global meta caps, which made every bare `current_user_can( 'manage_woocommerce' )` resolve to `do_not_allow` and hid the WooCommerce and Tracking Links admin menus site-wide. Plural primitives only; `map_meta_cap` derives the singulars. Sites that ran 1.18.2–1.19.1 need only this update (the meta-cap registry is rebuilt each request; no migration or flush).

## 2026-08-26 — in-repo tests (not a plugin release)
- Added PHPUnit + wp-env scaffolding (`tests/`, `phpunit.xml.dist`, export-ignore from the install zip). Cases cover C1 (no include-time `/go/`), schema install not on the storefront, fail-closed aggregate snapshot + `Throwable` rollback, checkout/`wc-api` defer, touch normalization, same-site `/go/` loop rejection, and audience purge not writing `click_source_audience_removed_version` while Indirect rows remain. Plugin `Version:` stays 1.19.1.

## 1.19.1 — 2026-08-25
- `/go/` no longer runs at plugin include time. `wp_safe_redirect()` is not defined until `pluggable.php`, which WordPress loads after all plugin files — the 1.19.0 include-time call fatals with a 500 after counting the click. Intercept stays on `plugins_loaded` at `PHP_INT_MIN` (before other plugins' hooks, still before `init` and the theme).
- Pending-cookie footer script is printed on every storefront page. The JS still no-ops when the URL has no tags. Cached pages primed without UTMs (LiteSpeed `DROPQS utm*`) can still capture a tagged landing.
- Aggregate table sync catches `Throwable`, rolls back, and retries instead of leaving an open transaction. Footer no longer casts array query args to string.

## 1.19.0 — 2026-08-25
- `/go/` redirects as soon as this plugin file can run: count, set the cookie, 302, exit. That skips WooCommerce `init`, the theme, and the main query (and any plugins still waiting to load). `DONOTCACHEPAGE` / no-store headers stay. `template_redirect` remains a fallback.
- Place Order and `wc-api` payment callbacks no longer UPDATE aggregate tables. Frozen order attribution meta is still stamped in-request; `click_source_agg_sync_order` is enqueued (1s first retry, then the existing backoff). Rebuild and wp-admin status changes still sync immediately.

## 1.18.3 — 2026-08-25
- Schema install no longer runs on public requests. `dbDelta()` stays on activate, throttled wp-admin, and hourly cron; after 5 failures it stops until an admin load. `/go/` never calls it.
- Audience purge is chunked (2,000-row deletes, mutex, verify-before-done). Activation only schedules the work. `click_source_audience_removed_version` is written only after a recount is zero. wp-admin shows a warning until it finishes.
- Aggregate table bumps check `$wpdb->last_error` and run in a transaction with the snapshot write. A failed bump rolls back and uses the existing retry instead of marking the order synced. Failed daily click inserts return to `_click_source_clicks_missed` for drain.

## 1.18.2 — 2026-08-18
- Define `CLICK_SOURCE_AGG_RETRY_MAX` (10). The 1.17.2 retry path fatals on PHP 8 without it, including Place Order under lock contention. Backoff now reaches the documented 5 minutes.
- Tracking Links CPT capabilities map to `manage_woocommerce`, matching Report / REST / the groups taxonomy. Editors no longer see the menu.
- Report first paint no longer loads every combo into HTML. Summary tables come from per-dimension queries (top 500); breakdowns load over AJAX. Combo-key decode cache is bounded.
- Order CSV deal flags come from one item-meta query per batch. Download decrypts once. In-flight export `.bin` files are not GC'd while their session transient exists.
- `/go/` prefetch checks all Purpose headers. Checkout zero-wait requires `wp_doing_ajax()`. Decrementing a missing agg day no longer inserts a phantom generation. Export `.htaccess` is Apache 2.4 compatible. Pending-cookie script ships only on tagged URLs (`click_source_script_nonce` filter, escaped). Click-drain re-arms are capped. Schema migrate is not run on every wp-admin request. `uninstall.php` drops derived tables/links/options and keeps frozen order meta.

## 1.18.1 — 2026-08-15

## 1.18.0 — 2026-08-15
- Click counts live in `wp_click_source_clicks` (`INSERT ... ON DUPLICATE KEY UPDATE`), so SMS blasts no longer serialize on a per-link mutex or silently drop daily totals. Lifetime `_click_source_clicks` is unchanged.
- Daily order aggregates live in `wp_click_source_agg_days` / `wp_click_source_agg_combos` with atomic increments. Checkout no longer contends on a day-wide blob lock. Report/REST/export read those tables in a few queries instead of hundreds of options.
- Existing click-log postmeta and `click_source_agg_*` options migrate in the background after activate (and on wp-admin loads) until the copy finishes; then the old blobs are deleted. Hourly cron prunes table rows older than 395 days.
- Cloudflare install steps now say not to put `click_source_attrib` cookies on a bypass-on-cookie rule (the default cache key already ignores cookies). `/go/*` still bypasses cache.

## 1.17.2 — 2026-08-15
- Click-log lock misses no longer drop daily counts: they increment an atomic `_click_source_clicks_missed` sidecar and Action Scheduler drains it into the day log. Lifetime increment on a brand-new link serializes the first INSERT so two rows cannot split the counter.
- Aggregate lock misses at checkout enqueue a background retry (up to 10, backoff 30s–5m) instead of leaving the report short until a manual rebuild. Snapshot meta is saved before the day option so a crash self-heals instead of double-counting.

## 1.17.1 — 2026-08-15
- Zip builds use `git archive` so `.git` is not shipped into `wp-content/plugins/`. Extra `/go/` redirect hosts apply only during a tracking-link redirect, not to login `redirect_to`.
- Cache/CDN install steps now require ignoring `click_source_attrib` cookies so campaign visitors stay cacheable. Scanner/prefetch user-agents are not counted as clicks; the redirect still happens.
- Report, summary CSV, and REST aggregates prime all day-option rows in one query. REST `detail` pages after the first skip the aggregate. The links catalog primes post/meta/term caches instead of N+1 `fields=ids` lookups.
- Click-log windowing compares `Y-m-d` strings; combo-key decode and day-bounds are memoized. Click-log meta is primed in chunks. GET_LOCK support is cached; lock names include the database name so two stores on one MySQL server do not collide.
- Combo maps cap at 5,000 keys per day (overflow bucket). Stale `click_source_agg_*` options older than 395 days are pruned hourly. Rewrite flush is mutexed. Execution copy-suffix lookup is one query. CSV formula guard no longer treats `+1e5` as a safe numeric.
- Legacy orders-list column reads post meta instead of hydrating each order. Channel/Outreach/Campaign dropdowns cache distinct values for an hour. Rewrite-version and audience-removed flags autoload. Export steps run until a ~10s budget instead of one 25-order round trip.

## 1.17.0 — 2026-08-14
- Removed audience-list matching entirely (imports, tables, HMAC hashing, matching workers, Audience Lists admin, report/REST merge). Direct cookie attribution is the only conversion credit this plugin records.
- On activate and the next wp-admin load, drops `click_source_audience_*` tables/options/files and deletes historical `_click_source_indirect_*` order meta (postmeta and HPOS) with set SQL, not an order walk.
- Stripped Indirect/Assist from the orders panel, Attribution Report, order CSV, summary CSV, and REST aggregates. `export_schema_version` is now `2`. External consumers must treat missing audience/indirect fields as absent.

## 1.16.2 — 2026-08-14
- Checkout Place Order no longer waits on report-aggregate locks. Classic `wc-ajax=checkout` and Store API checkout use a zero-wait mutex so a busy report rebuild cannot stall the success response (the usual cause of a second click and a duplicate order). The same order is synchronized at most once per request.

## 1.16.1 — 2026-08-14
- Stopped `/go/` destinations that point at another `/go/` URL from 302-looping; those clicks now land on the shop instead and the editor rejects the destination.
- Registered a real `/go/<slug>/` rewrite (still uncacheable) and match the slug after stripping the site path, so subdirectory installs and extra path segments work.
- Click counting no longer waits on the storefront: lifetime clicks increment in SQL, the daily log uses MySQL `GET_LOCK` with no wait, and a missed log lock is recorded instead of dropping the visitor.
- Mutex unlock now matches by lock token (integer expiry on the options fallback) so a serialized float cannot leave the lock stuck.
- Attribution cookies (HttpOnly and pending) are scoped to the site root host so www and apex share the journey.
- Group-hierarchy repair no longer takes a lock on every wp-admin request after it has finished.
- Rebuild/export progress compares saved state loosely so int/string option round-trips no longer abort a slice.
- Execution values are enforced unique on save, bulk create, and copy. Channel/Outreach/Campaign dropdowns read distinct postmeta instead of the 200 newest links.
- Report click rows load only links that have a click log. Counted-order aggregate resync uses the in-memory order object instead of a second `wc_get_order()` on every update.

## 1.16.0 — 2026-08-12
- Disabled audience-list imports, matching, live order hooks, WP-Cron/Action Scheduler workers, stale-import cleanup, admin UI, and report/REST merging to remove the production performance regression. Existing audience tables, options, files, matches, and historical order metadata are preserved untouched.
- Simplified wp-admin reports to direct attribution metrics while preserving existing REST and export field contracts with zero audience-derived aggregates.
- Bounded custom report/rebuild/export ranges to 365 days and tracking-link daily click logs to 366 days.
- Reused one tracking-link click-log traversal per report and restored historical click reporting for draft links.
- Fixed packed `src` parsing so empty field positions no longer shift dimensions.
- Direct aggregate snapshots now resynchronize changed totals/dimensions on completed-order updates without recursive hooks.

## 1.15.0 — 2026-08-11
- Added authenticated `GET /wp-json/click_source/v1/links` catalog export for external hierarchy sync (stub, four dimensions, destination, status, groups, clicks), paginated, without changing `_click_source_*` meta contracts.
- Attribution and links REST responses now include `plugin_version` and `export_schema_version` for additive external consumers.

## 1.14.3 — 2026-08-11
- Documented the frozen hierarchy/attribution data contract for external database consumers: additive-only feature rules and a pre-merge checklist.

## 1.14.2 — 2026-08-10
- Moved Est. AOV directly after Audience in report tables.
- Moved and renamed Audience conv. rate beside AOV; it is calculated from estimated total orders divided by audience entries, independently of clicks.

## 1.14.1 — 2026-08-10
- Attribution reports now display finalized audience sizes while historical matching is still running or retrying.
- Partial indirect-order results remain excluded until matching completes, preventing incomplete attribution totals from appearing final.

## 1.14.0 — 2026-08-10
- Added WooCommerce Action Scheduler as the primary every-minute audience matching runner, with the existing WP-Cron event retained as a fallback.
- Existing stuck jobs receive an immediate asynchronous scheduler kick after upgrade.
- Added a background-worker heartbeat and per-audience retry errors to Audience Lists so blocked scheduling or processing is visible and actionable.

## 1.13.1 — 2026-08-10
- Incomplete and failed staging imports are now visible in Audience Lists and can be deleted before import or matching finishes.
- Cancelling an import is coordinated with active import/replacement workers, removes recipients imported so far and the encrypted upload, and prevents stale browser requests from recreating or finalizing the deleted audience.

## 1.13.0 — 2026-08-10
- Made audience matching fully automatic after upload or edit; manual Resume matching controls are no longer needed.
- Increased the interrupted-job background worker cadence from hourly to every minute and made it automatically recover non-staging audience jobs in error state.
- Replaced raw JSON parsing alerts from interrupted matching requests with a clear notice that background processing will continue.

## 1.12.1 — 2026-08-10
- Fixed concurrent audience matching jobs treating temporary per-order lock contention as a permanent synchronization failure.
- Contending jobs now preserve their cursor, back off briefly, and retry the same order automatically without showing an error or skipping progress.

## 1.12.0 — 2026-08-10
- Replaced the matching-row redirect with direct AJAX resume controls that show live processed/total progress, retry temporary lock contention, and visibly report failures.
- Matching and recoverable error rows can now be edited; saving safely replaces their prior matching job with a fresh old/new-window rematch.
- Added server-side audience search across Execution, Channel, Campaign, Outreach, type, and status.
- Added confirmed, resumable audience deletion. A deleting audience is excluded from eligibility while affected orders are re-matched, then its matches, hashed recipients, and send record are removed transactionally; cron continues interrupted deletions.

## 1.11.0 — 2026-08-10
- Added selectable Execution or Outreach audience scope. Execution lists remain unique by `utm_content`; Outreach lists are unique by Channel + Campaign + Outreach and can coexist with Execution lists.
- Outreach-scoped audiences roll audience, indirect, and assist metrics through Outreach, Campaign, and Channel without inventing button-level Execution credit. The newest eligible send remains Indirect and older eligible sends remain Assists.
- Direct clicks suppress duplicate audience credit at the matching scope: the same Execution for Execution lists, or the same Channel/Campaign/Outreach path for Outreach lists.
- Replaced offset-based audience matching with bounded order-ID cursor progress and added processed/total counts plus a Resume matching action for interrupted or recoverable jobs.
- Migrated existing audience rows and indexes to versioned scope keys without changing send IDs, recipient hashes, matches, or live `_click_source_*` order metadata contracts.

## 1.10.0 — 2026-08-10
- Added settings-only editing for imported audiences: Execution, Channel, Campaign, Outreach, sent time, and attribution window can now be changed without replacing recipient data.
- Saving an audience edit safely re-runs matching across the union of its old and new attribution windows, updating indirect/assist assignments and embedded order metadata while the list is temporarily marked as matching.

## 1.9.5 — 2026-08-05
- Added estimated average order value to every Attribution Report row and expanded breakdown, calculated as combined direct + indirect revenue divided by combined direct + indirect orders.

## 1.9.4 — 2026-08-05
- Reordered Attribution Report columns from most direct evidence to least direct: clicks, direct results and rate, audience, indirect results, assists, then estimated totals.
- Added estimated total orders/revenue (direct + indirect, excluding non-additive assists) and estimated audience conversion (estimated total orders divided by audience entries), with an on-page explanation of the estimate.

## 1.9.3 — 2026-08-04
- Enforced hierarchical link-group membership: assigning a tracking link to a nested group now automatically assigns it to every parent group.
- Added a resumable 100-link admin migration that repairs missing parent assignments on links grouped before this version.

## 1.9.2 — 2026-08-04
- Added a permission-checked “Move to draft” action beside each non-draft link in the group-first Tracking Links browser, with a warning that the public `/go/` redirect will stop until republished.

## 1.9.1 — 2026-08-04
- Added quick group assignment directly to the group-first Tracking Links browser. Select individual or all visible links, choose a nested group, and assign them without opening each link editor.
- Assignments are additive, permission-checked, and limited to 100 links per action; affected group views refresh safely after each assignment.

## 1.9.0 — 2026-08-04
- The main Tracking Links page now opens with a hierarchical, group-first browser. Nested groups expand to reveal child groups and their individual links.
- Each grouped link shows its title, status, stub, attribution path, Copy link action, and Edit action. Ungrouped links have their own expandable section.
- The original flat WordPress management table remains available in a collapsed “All links” section for bulk editing and administrative workflows.

## 1.8.3 — 2026-08-04
- Reworked report rebuilding into short resumable steps: aggregate reset runs 25 days at a time and order synchronization runs 10 orders at a time, avoiding hosting request timeouts.
- Rebuilds now use stable ID-cursor pagination instead of mutable offsets, persist each step, and display the actual server error when interrupted.

## 1.8.2 — 2026-08-04
- Hardened order CSV exports against hosting request timeouts by processing one locked 25-order batch per AJAX request instead of running repeated 100-order batches for up to 12 seconds.
- Export progress is now checked for persistence, concurrent steps cannot append duplicate records, and failures display the actual server response instead of only a generic button message.

## 1.8.1 — 2026-08-04
- Attribution Report sections (By Channel, Campaign, Outreach, Execution, and Link) now start collapsed and expand on click, reducing the initial page length while preserving row drill-downs and filters.

## 1.8.0 — 2026-08-04
- Added hierarchical Link Groups for organizing tracking links into nested outreach, campaign, or operational structures.
- Added individual and bulk “Copy tracking links” actions. Copies are created as drafts with destination, attribution dimensions, and group assignments preserved, but click/order statistics reset.
- Added **Bulk Create Outreach** to create up to 100 grouped links at once with shared Channel, Campaign, Outreach, destination, and publication status while individually naming each title, URL stub, and Execution.
- Bulk creation can use an existing nested group or create a new group under an existing parent.

## 1.7.1 — 2026-08-03
- Audience Lists now provides individual dropdowns for Execution, Channel, Campaign, and Outreach using values from tracking links and prior audience uploads, while retaining an “Add new” option for UTM-only sends.

## 1.7.0 — 2026-08-03
- Added privacy-safe, execution-level Email/SMS audience lists with site-local send times, configurable attribution windows, selected-identifier priority, optional WooCommerce customer IDs, send-scoped HMAC contact hashes, and no retained plaintext email/phone.
- Audience CSV imports are AES-256-GCM encrypted, bound to the initiating WooCommerce manager, processed in resumable slices, deduplicated, staged before replacement, and cleaned up when stale.
- Counted orders now match eligible audience sends live and through resumable historical backfills. Direct cookie attribution remains authoritative; otherwise the latest eligible send is Indirect and older eligible sends are deduplicated Assists.
- Indirect and assist metadata is shown on orders and appended to order CSV/REST detail rows. Status reversals and edits to counted orders recompute the idempotent match ledger.
- Reordered report sections to Channel → Campaign → Outreach → Execution → Link and added Audience, Direct, Indirect, Assisted, Click, and Direct conversion metrics across the admin UI, summary CSV, and REST aggregates. Link rows remain direct-only.
- Added versioned audience send/member/match tables, activation and first-load schema upgrades, automatic backfill recovery, and explicit report guidance that matched post-send attribution is not proof of causal lift.

## 1.6.1 — 2026-08-03
- Allow `/go/` tracking links to redirect to allowlisted extra external hosts.

## 1.6.0 — 2026-08-01
- **Checkout Block support:** Store API checkouts now receive the same first-touch, last-touch, link, and journey metadata as classic checkout.
- Customer acquisition is stamped only when an attributed order first reaches Processing or Completed, rather than when an unpaid order is merely created.
- Attribution cookies are normalized before every write and kept below a conservative browser size limit. The primary journey cookie is now HttpOnly; a bounded pending cookie captures tags on cached landing pages and is normalized into the main journey on the next dynamic request.
- **Redirect correctness:** `/go/` responses now emit explicit no-store/no-cache headers, and destination parameters are encoded exactly once.
- **Report integrity:** clicks, order aggregates, date ranges, rebuilds, and reports now share the WordPress site timezone. Atomic locks prevent concurrent click/order updates from overwriting one another.
- Daily aggregates now use generation-aware per-order snapshots, making live status changes idempotent during rebuilds. Dimension tuples are encoded safely, so values containing `|` no longer corrupt grouping.
- **Secure exports:** temporary order-export files are AES-256-GCM encrypted, bound to the initiating user, purged when stale, and decrypted only through the authenticated download action.
- REST summaries now use the same daily aggregates as the admin report. `detail=1` is paginated with `page` and `per_page` (default 100, maximum 250).

## 1.5.3 — 2026-07-24
- **Reverted 1.5.2:** the attribution cookie is no longer cleared after a conversion. Repeat purchases within the 21-day window credit the original touch again (matching GA4/affiliate-tool convention). Operator decision.

## 1.5.2 — 2026-07-24
- **Conversions now consume the journey:** the attribution cookie is cleared on the thank-you page, so a repeat purchase needs a fresh tagged click to be attributed (prevents one click claiming multiple orders and >100% conversion rates). Cleared client-side on order-received only — failed payment attempts keep their cookie for the retry. Expect campaign revenue to read lower than GA4's for the same campaign (GA4 keeps crediting the old click); the customer's one-time acquisition stamp is unaffected.

## 1.5.1 — 2026-07-24
- **"Continue rebuild" is gone.** Rebuild now runs the same auto-stepping way as the export: one click, live progress on the button ("Rebuilding… 3,200 orders"), page refreshes with fresh numbers when done. An interrupted run resumes from where it stopped on the next click; a completed one starts fresh.

## 1.5.0 — 2026-07-24
- **Orders export rebuilt as background-step generation** (the host kills any long admin request at a fixed wall-clock limit, which truncated every previous streaming approach — 381 rows, then 189). The button now builds the CSV in ~12-second AJAX steps with live progress ("Exporting… 2,400 / 6,100"), assembles it in a protected uploads folder (`click-source-exports/`, deny-all), and downloads the finished file when complete (file deleted after download; sessions expire after 1 hour). Same architecture as WooCommerce's own product exporter.

## 1.4.4 — 2026-07-24
- **Fix: orders export truncated mid-stream** (downloaded file stopped after ~381 oldest rows, so the newest — attributed — orders never appeared). Cause: slow offset pagination let the request get killed partway. Now: one lightweight IDs-only query, then row-by-row streaming with the output buffer cleared, no PHP time limit, periodic flushes. Handles any range size.

## 1.4.3 — 2026-07-23
- **Fix: "Export orders CSV" produced a white page** (request died from memory/time limits at high order volume). The export now streams in 200-order batches with raised PHP limits — constant memory, output flows immediately, works at any range size. Row-building logic extracted into `click_source_attrib_order_row()`, shared with the collector.

## 1.4.2 — 2026-07-23
- Orders CSV / REST detail rows: new `customer_id` (Woo user ID, 0 = guest) and `customer_email` columns right after `order_id`.
- **Customer acquisition stamp:** the first time a logged-in customer converts through a tracked touch, their user record gets `_click_source_acquisition` (channel/campaign/outreach + date + order id) — written once, never overwritten. The order panel shows "Customer acquired via: …" when present.

## 1.4.1 — 2026-07-23
- **"Marketing Attribution" panel on every order edit screen** (HPOS + legacy): explicitly states "This order is a conversion from:" with labeled Channel / Campaign / Outreach / Execution / Link rows, first touch when the journey has multiple, and touch count + days-to-convert. Untracked orders say so plainly.
- Orders CSV columns renamed and reordered to the report vocabulary: `first_channel, first_campaign, first_outreach, last_channel, last_campaign, last_outreach, last_execution, last_link`. Internal meta keys unchanged. REST `detail=1` rows use the same names.

## 1.4.0 — 2026-07-23
- **New "Export summary CSV"** button: the report tables as data — dimension, value, orders, revenue, clicks, conv_rate_pct, plus tracked/untracked totals. This is where clicks and conversion rates live (they're per-dimension, not per-order).
- Orders CSV: new `touches` (journey length) and `days_to_convert` (first touch → purchase, days) columns; filename now `attribution-orders-…`.
- **Fix:** the CSV formula-injection guard was corrupting negative numbers (e.g. refund totals exported as `'-68.6`); plain numbers now pass through intact.

## 1.3.3 — 2026-07-23
- **Fix: "Continue rebuild" restarted (and re-wiped) instead of continuing** when using a rolling "Last N days" window. Rolling ranges resolved against the ever-moving current second, so each continue click looked like a new range, wiped the day aggregates, and re-processed only the first slice — leaving UTM-attributed orders missing from the report. Now: rolling windows snap to UTC day boundaries, and an in-progress rebuild always continues its stored range (states older than 24h are abandoned). Run one full Rebuild after updating to restore the tallies.

## 1.3.2 — 2026-07-23
- Tracking Links list: new "Link" column with a **Copy link** button (copies the /go/ URL to the clipboard, flashes "Copied!") and a **More info** button opening a dialog with the stub, share URL, destination, all four dimensions, lifetime clicks, and 30-day clicks / orders / revenue / conversion.

## 1.3.1 — 2026-07-23
- Report tables: search accepts multiple comma-separated terms (row shows if it matches any); every row has a checkbox; per-table "Hide selected", "Show only selected", and "Reset" buttons. All client-side — nothing changes stored data.

## 1.3.0 — 2026-07-23
- Drill-down arrows on every expandable table, always one level more specific: Channel → Campaign › Outreach › Execution; Campaign → Outreach › Execution; Outreach → Execution. (Execution and Link are already the most specific.)
- Breakdown lines now show clicks and conversion rate alongside orders and revenue, sorted by revenue.
- Each link's edit page shows lifetime clicks plus last-30-day clicks / orders / revenue / conversion rate.
- Tracking Links list gains Clicks / Orders / Revenue / Conv. (30d) columns.
- Internal: report data's single channel-rooted `tree` replaced by `trees` (Channel / Campaign / Outreach roots) with clicks flowing into every node.

## 1.2.0 — 2026-07-23
- **Live-updating aggregates:** the report no longer loads every order at open. Counted orders are added to per-day aggregate rows (`click_source_agg_YYYY-MM-DD` options) the moment their status enters Processing/Completed, and subtracted if they leave (cancel/refund). Opening the report sums those day rows — milliseconds, always current, any range.
- **Rebuild data** button on the report backfills a range from order history (20-second slices; large ranges resume via "Continue rebuild"). Run once per range after updating.
- **Search boxes** above every table — type to filter rows client-side (helps with the noisy legacy-UTM values).
- CSV export and REST API still compute live from orders (exact, slower — fine for occasional use).

## 1.1.2 — 2026-07-23
- Report: the standalone drill-down section is gone; the By Channel table now has an expand arrow (▸) inside each channel row — click to open that channel's Campaign › Outreach › Execution breakdown inline beneath the row.
- Note: orders stamped before 1.1.0 have no link field, so they never appear in the By Link table (they still count in the other tables). Not data loss — the field didn't exist yet.

## 1.1.1 — 2026-07-23
- CSV export / REST detail rows: three new columns — `coupon_codes` (codes used on the order, `|`-separated), `discount_total`, and `deal_applied` (flags automatic discount-rule deals such as BOGO via Woo Discount Rules, detected by its `wdr` order-item meta).

## 1.1.0 — 2026-07-23
- New dimension: **Medium** (`md` / `utm_medium`), displayed as **Outreach** in reports. UTM mapping is now the standard one: utm_source → Channel, utm_medium → Outreach, utm_campaign → Campaign, utm_content → Execution. (Previously utm_medium fed Channel.)
- Report labels: "Creative" → **Execution**, medium → **Outreach**. Internal meta keys unchanged (`_click_source_last_creative` etc.); new `_click_source_first/last_medium` and `_click_source_last_link` keys added.
- Tracking link editor: operator-chosen **URL stub** field (uniqueness enforced via wp_unique_post_slug — taken stubs get a numeric suffix); **Channel / Medium / Campaign are dropdowns** of previously used values (newest first) with a "＋ Add new…" option; Execution stays free text.
- `/go/` clicks now record the link slug (`lk`) in the touch, so orders attribute to the exact link.
- Report: **By Link** table; **drill-down tree** Channel › Campaign › Outreach › Execution with expandable arrows; **custom date range** (from/to) alongside the quick 7–365-day links; CSV/REST accept `from`/`to` params too.
- Packed `?src=` format extended: 4 parts = channel.medium.campaign.execution (3/2/1-part forms unchanged).

## 1.0.7 — 2026-07-22
- Docs: added README.md (how the system works, install, param formats, report/API, gotchas). No code changes.

## 1.0.6 — 2026-07-22
- `/go/` links now set the attribution cookie themselves (on the store domain) before redirecting, so attribution survives funnels on subdomains or external pages that drop URL parameters. Cookie logic refactored into a shared `click_source_attrib_record_touch()`.
- `/go/` destinations may now point at subdomains of the site's own root domain (e.g. a funnel subdomain); redirects to unrelated hosts remain blocked.

## 1.0.5 — 2026-07-22
- Renamed plugin to "Click Source" (folder/file `click-source`). Internal `click_source_` prefix unchanged — all stored data, cookies, and API routes carry over.

## 1.0.4 — 2026-07-22
- Admin menu: back to a top-level "Tracking Links" item with the link icon, now positioned below the WooCommerce/Marketing cluster (menu_position 59) instead of up near Comments. Report is its submenu again.

## 1.0.3 — 2026-07-22
- Admin menu: moved out of the top-level sidebar into the WooCommerce menu — "Tracking Links" and "Attribution Report" now live alongside Orders/Coupons.
- Report period-switcher URLs updated for the new menu location.

## 1.0.2 — 2026-07-22
- Report: Clicks and Conv. rate columns added next to Orders/Revenue in all three dimension tables.
- Report: 180-day and 365-day windows added to the period switcher.
- `/go/` redirect now keeps a per-day click log (`_click_source_clicks_log`) on each tracking link, so clicks are windowed the same way orders are. Clicks recorded before 1.0.2 exist only in the lifetime total shown on the link's edit screen.
- Report footnote clarifying click coverage and data permanence (nothing is ever deleted; the window is only a view).
- Added this changelog.

## 1.0.1 — 2026-07-22
- Renamed plugin from "EIM Source Attribution" to "Click Source Conversion Attribution"; code prefix `eim_` → `click_source_` across functions, constants, meta keys, cookie, post type, REST namespace.
- Cookie attribution window changed from 30 to 21 days.
- Security hardening: cookie contents normalized/whitelisted on every read; CSV formula-injection guard on export; report/export/API `days` parameter capped at 365; capability check added to the tracking-link save handler.
- Rebuilt distribution zip with forward-slash entry paths (PowerShell Compress-Archive backslash paths broke extraction on the Linux server).

## 1.0.0 — 2026-07-21
- Initial release: multi-touch attribution cookie (channel / campaign / creative, up to 10 touches), order stamping at checkout (first touch, last touch, full journey), Attribution column on the orders screen, Tracking Links post type with `/go/` redirects and click counting, Attribution Report page, per-order CSV export, authenticated REST API (`click_source/v1/attribution`).
