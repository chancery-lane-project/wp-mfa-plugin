===  Markdown for Agents and Statistics ===
Contributors: chancerylaneproject
Tags: markdown, ai, llm, content negotiation, agents
Requires at least: 6.3
Tested up to: 7.2.0
Stable tag: 1.8.1
Requires PHP: 8.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Serve pre-generated Markdown files to AI agents via HTTP content negotiation.

== Description ==

Markdown for Agents and Statistics converts your WordPress content to Markdown and serves it
to AI agents and language model tools that request it via HTTP content negotiation
(`Accept: text/markdown`).

The Chancery Lane Project is a charity that helps organisations reduce emissions using the power of legal documents and processes. We've published this plugin as we believe that making content more legible for AI Agents makes a meaningful difference to their energy usage - not only by reducing the amount of tokens required (by up to 90% over HTML) to consume the content, but also minimising the server resources required to render, process and display pages at source.

**How it works:**

1. Posts and taxonomy archive pages are converted to Markdown and saved as static
   files on disk inside `wp-content/uploads/`.
2. When a visitor (or AI agent) requests a page with `Accept: text/markdown` in
   the HTTP headers, WordPress serves the pre-generated `.md` file directly —
   no page render required.
3. A `<link rel="alternate" type="text/markdown">` tag is added to each page's
   `<head>` so agents can discover Markdown versions automatically.

**Features:**

* Content negotiation (`Accept: text/markdown`, `?output_format=md`, or known AI User-Agents)
* **Taxonomy archive support** — category, tag, and custom taxonomy term pages served as Markdown post listings
* Automatic Markdown generation on post save; taxonomy archives auto-update when any post in the term changes
* Background bulk generation — runs as a WP-Cron job with live progress, so it survives closing the tab and never times out a page request
* Per-post-type field configuration — choose which meta/ACF fields go in frontmatter or body
* ACF support with dot notation for nested group fields (e.g. `group.subfield`)
* Content fields option — use ACF fields as the body content, instead of or alongside post_content
* Manifest generation with content hashes and change tracking per post type
* Incremental export — only re-export changed documents (`--incremental`)
* Delta file (`changes.json`) for RAG system sync
* Access statistics — logs AI agent requests with a dedicated stats admin page
* Access grouping by class of agent
* **Optional frontmatter fields** — hierarchy (parent/ancestors/children IDs), author display name, root-relative featured image paths
* **Topics section** — appends a `## Topics` section with linked taxonomy terms to the Markdown body
* **Export preview** — preview generated Markdown inline in the post editor without writing to disk
* **OKF directory indexes** — `index.md` listings at the export root and in every post-type and taxonomy directory (Open Knowledge Format), kept current automatically
* **OKF-compliant frontmatter and links** — `timestamp` and flat cross-taxonomy `tags` frontmatter keys, and internal links rewritten to point at the Markdown versions of pages (`?output_format=md`), always on
* **Downloadable OKF bundle** — optional `.zip` archive of the export tree with relative internal links, `manifest.json`, and an ARD discovery catalog panel, kept fresh via bulk-generation rebuilds and a debounced WP-Cron schedule
* **ARD catalog generation** — `ai-catalog.json` document for manual deployment to `/.well-known/`, discoverable by AI agent directories, shown automatically whenever the bundle toggle is on
* WP-CLI commands: `generate`, `generate-taxonomies`, `generate-indexes`, `prune-stats`, `status`, `delete`, `bundle`
* Fully unit-tested

== Installation ==

1. Upload the plugin to `/wp-content/plugins/markdown-for-agents/`, or install via the WordPress Plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Visit **Settings → Markdown for Agents** and choose which post types and taxonomies to generate.
4. Enable **Auto-generate on save** so files stay in sync as you publish or edit content (optional).
5. Click **Generate everything** to create Markdown for your existing content. On large sites you can also run `wp markdown-agents generate` and `wp markdown-agents generate-taxonomies` from WP-CLI.
6. Verify by appending `?output_format=md` to any post URL (or using an AI User-Agent) to confirm Markdown is served.

== Frequently Asked Questions ==

= Where are the Markdown files stored? =

Inside `wp-content/uploads/{export_dir}/` (configurable in Settings). Post files
live under `{export_dir}/{post-type}/{slug}.md`. Taxonomy archive files live under
`{export_dir}/taxonomy/{taxonomy}/{term-slug}.md`. Negotiated page requests are
served through WordPress. Direct uploads URLs are normally served by the web
server and bypass the plugin headers and counters.

= Will this slow down my site? =

No. Markdown files are generated ahead of time (on post save or via manual/CLI
bulk generation). Serving them is a simple file read, much faster than rendering
a full WordPress page.

= Can Markdown requests be made cheaper for the server? =

Most sites don't need to do anything. There is an experimental option, early
serving, for sites where Markdown requests are a real share of the load. It is
off unless you copy `mu-plugins/markdown-for-agents-early.php` from the plugin
into `wp-content/mu-plugins/`. Markdown requests are then answered before other
plugins and the theme load, with the same triggers and statistics. On one
Pressable site that cut each Markdown request from 250 ms of CPU to 13 ms;
other sites have not been measured. Early requests skip regular plugins and
the theme, so anything they do on every request, such as maintenance mode,
access rules or extra response headers, does not apply to them. It may change
or be removed in a later release. Read the
[early serving guide](https://github.com/chancery-lane-project/wp-mfa-plugin/blob/main/docs/early-serving.md)
before switching it on, and delete the file to switch it off.

= Does bulk generation need anything special on my host? =

Bulk generation (the "Generate everything" and per-post-type/taxonomy buttons)
runs in the background via WP-Cron, so WP-Cron needs to be working on the site.
If you have set `DISABLE_WP_CRON` and use a system cron to call `wp-cron.php`
instead, that cron must run as the same user as your web server, or the files
it writes will fail permission checks.

If WP-Cron is not working, a run sits at "running" with little or no progress
instead of failing outright — there is no page load to trigger the next batch.
Two things to check: whether `DISABLE_WP_CRON` is set with no system cron
actually running behind it, and whether a firewall or HTTP auth on the site is
blocking the loopback request WordPress makes to its own `wp-cron.php`.

= How do I stop a bulk generation run that's in progress? =

There is no cancel button, but deactivating the plugin (Plugins screen, no CLI
needed) stops a run immediately: it clears the job and unschedules its
background events. Reactivating leaves already-generated files untouched, and
you can start a new run from Settings. Note this is blunt — deactivating also
stops the plugin serving Markdown to agents until you reactivate it.

= AI agents are getting HTML instead of Markdown. Why? =

First confirm the post is public, eligible, and has a current export. Missing
files or excluded posts legitimately fall back to HTML. Otherwise inspect each
CDN, firewall and page cache: it may answer before WordPress runs, return cached
HTML or block the request. A UA-only request can receive warm cached HTML even
when the HTML response varies on Accept.

The advertised `?output_format=md` alternate is the preferred route when every
cache preserves that query parameter or explicitly bypasses it. It is not a
firewall bypass, and caches configured to ignore query strings can still answer
with the HTML entry. Direct upload URLs have separate static-cache behaviour.

= How do I let my CDN or cache serve Markdown to agents? =

Configure every cache layer, including any hosting-provider cache behind a CDN.
Bypass requests containing a Markdown Accept header, the `output_format` query
parameter, or a configured AI User-Agent where that layer supports the match.
Do not add User-Agent to the cache key: that fragments caching for every visitor.
Keep origin cache-control respected, and permit intended agents through security
controls separately from cache rules.

For LiteSpeed Cache, under Cache → Excludes, add the export directory (default
`/wp-content/uploads/wp-mfa-exports/`) to Do Not Cache URIs, `output_format` to
Do Not Cache Query Strings, and all configured agent substrings to Do Not Cache
User Agents, one per line. The Accept route additionally needs the README's
rewrite rule. Regenerate UA exclusions whenever the configured list changes.

The [CDN and cache guide](https://github.com/chancery-lane-project/wp-mfa-plugin/blob/main/docs/cdn-caching.md)
includes the worked configuration, other cache vendors, static-export caveats
and both-order verification. Negotiated Markdown's private/no-store headers
prevent storage only when the cache honours them; a forced TTL can defeat them.

= What is different about Cloudflare? =

If using cache-everything, choose an Edge TTL that respects origin cache-control.
Put a Bypass cache rule for the Markdown query or configured UA **after** it:
for conflicting cache settings the last matching rule wins. Generate the UA
expression from this installation's saved options, not a stale copied list.
Review bot/security policies and which layer manages robots.txt independently.

A controlled free-plan test on 21 September 2026 rejected an Accept-header Cache
Rule. Listed UA and query bypass worked; an unlisted client asking only through
Accept still received warm cached HTML. This was a related Wagtail deployment,
not verification of your WordPress host. Check current plan capabilities and
use the guide's procedure against your actual stack.

= How can I check what an agent actually receives? =

Use GET requests from an external network against a public post with an export:

```
H=https://example.com/your-post/
# Browser twice, to observe whether HTML really becomes cached.
curl -sS -D - -o /dev/null -A 'Mozilla/5.0' -H 'Accept: text/html' "$H"
curl -sS -D - -o /dev/null -A 'Mozilla/5.0' -H 'Accept: text/html' "$H"
# Listed UA-only must receive Markdown even after cached HTML.
curl -sS -D - -o /dev/null -A 'GPTBot/1.4' -H 'Accept: text/html' "$H"
curl -sS -D - -o /dev/null "$H?output_format=md"
# Unlisted Accept-only can receive HTML on Cloudflare free.
curl -sS -D - -o /dev/null -A 'MarkdownVerification/1.0' -H 'Accept: text/markdown' "$H"
# Browser after agents must still receive HTML.
curl -sS -D - -o /dev/null -A 'Mozilla/5.0' -H 'Accept: text/html' "$H"
```

Check status, Content-Type, cache headers and cache-hit indicators. Negotiated
plugin responses carry `X-Markdown-Source: markdown-for-agents`; direct static
exports need not. HTML alone does not prove a cache fault: check eligibility and
origin evidence too. Stop testing if a browser receives Markdown.

Also test agent first, then browser, using a confirmed uncached public URL or a
specifically agreed purge. Repeat for each trigger; ordering alone does not prove
cold cache state. The guide covers direct exports, HEAD checks and correlation.

= What do the access statistics count? =

The plugin counts singular-post Markdown GET selections made by WordPress, not
all agent traffic or confirmed body delivery. HEAD and other methods, taxonomy
archives, HTML fallback, direct static exports and bundles do not increment
these counters. Neither do cache hits or requests blocked before WordPress.
Versions before 1.7.2 also counted negotiated singular HEAD requests; the GET-only
correction is listed under 1.7.2 below.

Complete discovery and probes before a baseline snapshot because GET probes can
increment counters. For reconciliation, verify both correlation IDs in actual
origin records and compare UTC counter buckets after traffic has finished.
Document background traffic and CDN/static bypasses separately. Sending custom
headers does not make them appear in the usual combined access log.

= Should I publish an llms.txt file? =

`llms.txt` is a proposed convention for a single Markdown index of your site at
`https://example.com/llms.txt`, aimed at AI tools that look for a site-level
manifest. It is an emerging community convention, not an official standard, and
there is limited evidence that the major AI crawlers consume it yet — so treat it
as low-cost, optional, and complementary to the per-page discovery this plugin
already provides.

This plugin does not generate `llms.txt`. If you want one, publish a static file at your web root listing your
key pages with their `?output_format=md` URLs, and keep it in sync with published
and retired content or it will point agents at missing pages.

= What are taxonomy archive files? =

For every public taxonomy term (categories, tags, custom taxonomies) the plugin
generates a Markdown file listing all published posts in that term with links and
excerpts. These are served automatically when an AI agent requests a taxonomy
archive URL. This lets agents navigate your site structure by exploring term listings,
not just individual posts.

= What is the manifest.json file? =

A `manifest.json` is created inside each post-type export folder (e.g.
`wp-mfa-exports/post/manifest.json`) whenever the downloadable bundle toggle is
on (it's refreshed automatically before every bundle rebuild), or on demand via
`--with-manifest` or `--incremental`. It contains a registry of all exported
documents with content hashes and change tracking (new/modified/unchanged/deleted),
enabling RAG systems to identify what changed since the last export without
reprocessing all documents.

= How does incremental export work? =

Use `wp markdown-agents generate --incremental` to only re-export documents that
have changed since the last export. The plugin compares content hashes against the
previous manifest.json and skips unchanged posts. This also generates a
`changes.json` delta file listing new, modified, and deleted documents — your RAG
system can read this to know exactly what to re-embed.

= How do I configure fields per post type? =

In **Settings → Markdown for Agents**, each enabled post type has its own
"Field Configuration" section with two textareas:

* **Frontmatter fields** — meta or ACF fields added to the YAML frontmatter.
* **Content fields** — meta or ACF fields used as the body content, in the
  order listed. When set, the post body is left out unless you add a
  `post_content` line, which puts it at that position. For example, to keep
  the block editor content and add an ACF field after it under its label:

      post_content
      drafting_notes

Use dot notation for ACF group fields (e.g. `clause_fields.clause_summary`).
Plain meta keys work too (e.g. `_yoast_wpseo_title`). ACF relationship fields
are automatically converted to a list of post titles.

= Can I customise the Markdown output? =

Yes. Several filters are available:

* `markdown_for_agents_pre_convert` — filter HTML before conversion
* `markdown_for_agents_post_convert` — filter Markdown after conversion
* `markdown_for_agents_frontmatter` — modify frontmatter fields for a post
* `markdown_for_agents_taxonomy_frontmatter` — modify frontmatter fields for a taxonomy archive
* `markdown_for_agents_serve_enabled` — enable/disable serving for a specific post
* `markdown_for_agents_serve_taxonomies` — enable/disable serving for taxonomy archive pages
* `markdown_for_agents_cache_headers` — override the cache-related headers sent with the Markdown response (receives the access method since 1.6.1)
* `markdown_for_agents_html_headers` — modify or omit the `Link` and `Vary: Accept` headers added to HTML responses that have a Markdown alternate
* `markdown_for_agents_canonical_url` — change the page URL sent as `Link: <…>; rel="canonical"` with Markdown responses, or return an empty string to omit it
* `markdown_for_agents_file_generated` — action fired after a file is written
* `markdown_for_agents_file_deleted` — action fired after a file is deleted

= Can I let CDNs/full-page caches cache the Markdown responses? =

By default the Markdown response is sent with `Cache-Control: private, no-store, max-age=0` (plus `X-LiteSpeed-Cache-Control`, `X-Accel-Expires` and `Vary: Accept, User-Agent`). This is deliberate: the Markdown is negotiated on the *same URL* as the HTML page, so a shared cache that ignores or normalises `Vary` could otherwise store the Markdown variant and replay it to ordinary browsers expecting HTML.

The safe way to relax this is per access method, which the `markdown_for_agents_cache_headers` filter receives as its third argument (since 1.6.1). Requests via `?output_format=md` can be cached publicly only when every cache preserves that query parameter in its key. Accept negotiation requires every cache to distinguish the negotiated variants. UA-only responses should remain private and bypass caches: keying on Accept alone does not separate them from browsers with the same Accept header. Map any header to an empty string to omit it entirely:

```
add_filter( 'markdown_for_agents_cache_headers', function ( array $headers, string $filepath = '', string $access_method = '' ) {
	// Only after verifying every cache key preserves output_format.
	if ( 'query-param' === $access_method ) {
		$headers['Cache-Control']             = 'public, max-age=300';
		$headers['X-LiteSpeed-Cache-Control'] = '';
		$headers['X-Accel-Expires']           = '';
	}
	// 'accept-header' and 'ua' responses share the HTML page's URL — leave
	// them private: a cache that ignores `Vary` (many do, including some
	// managed WordPress hosts and CDNs) would replay Markdown to browsers.
	return $headers;
}, 10, 3 );
```

The default values on `$filepath` and `$access_method` are deliberate: plugin versions before 1.6.1 pass fewer arguments to this filter, and required parameters would fatal every Markdown response with an `ArgumentCountError` if the snippet outlives a plugin downgrade (or is deployed ahead of the upgrade). With the defaults it is a safe no-op on older versions and activates automatically on 1.6.1+.

This filter governs only the cache-related headers listed above. The `Content-Signal` and `X-Markdown-Source` headers are sent separately and are unaffected (`Content-Signal` has its own `markdown_for_agents_content_signal` filter).

One caveat on caching the query-param URL: if a cache in front of the site is configured to *ignore query strings* when building cache keys, `?output_format=md` collapses onto the page URL's key and a public Markdown response could be served to browsers. The default therefore stays private; opt in only when you know your cache keys include the query string.

= Why do HTML pages send `Vary: Accept` and a `Link` header? =

Since 1.6.1, pages that have a Markdown alternate send two extra headers with the HTML response: `Link: <…?output_format=md>; rel="alternate"; type="text/markdown"` (protocol-level discovery, visible to HEAD requests and clients that do not parse HTML) and `Vary: Accept` (tells spec-correct shared caches not to replay a stored HTML variant to a client asking for `text/markdown` on the same URL — without it, a primed page cache answers agents with HTML before WordPress runs).

Both can be modified or removed with the `markdown_for_agents_html_headers` filter (map a header to an empty string to omit it). You may want to omit `Vary: Accept` if your cache layer refuses to store responses whose `Vary` lists anything beyond `Accept-Encoding`, as full-page caching then stops working entirely; in that case rely on the query-param URL for agent access instead.

= How do I generate taxonomy archives via WP-CLI? =

```
wp markdown-agents generate-taxonomies
wp markdown-agents generate-taxonomies --taxonomy=category
wp markdown-agents generate-taxonomies --dry-run
```

== Screenshots ==

1. Settings page with export options and bulk generation.
2. Post meta box showing file status, regenerate button, and inline Markdown preview.
3. WP-CLI status output.

== Changelog ==

= 1.8.1 =
* Fix: `wp markdown-agents generate` now shows how many posts each post type has. The progress bar was given no total, so it read 100% from the first post and never showed progress, however long the run.
* Fix: a full `wp markdown-agents generate` now clears the "regenerate" notice in wp-admin for each post type it finishes, as the background job already did. Sites that regenerated from the command line were still told to regenerate.
* Fix: `wp markdown-agents status` now counts child pages, which are exported to subfolders (`city/boston/trends.md`) since 1.7.3. They were reported as missing; on one site, 93 city child pages that were there all along.
* Fix: one post that throws an error no longer stops `wp markdown-agents generate`. The post's ID and the error are shown, the run carries on, and old files are kept as they are when any post fails.
* Feature: an interrupted `wp markdown-agents generate` carries on where it stopped when you run the same command again within a day, with the same plugin version, repeating at most 10 posts. `--force` starts again from the first post; it was documented before but did nothing.
* Feature: `wp markdown-agents generate` ends each post type with its average time per post and its five slowest post IDs, so a slow run shows where the time goes. `--debug=markdown-agents` logs every post's time.
* Feature: `wp markdown-agents generate --sleep=<seconds>` pauses after each post, to spread the load on a busy server.
* Feature: a post type's Content fields can keep the post body. Add a `post_content` line to the list to export the block editor content at that position, alongside ACF or meta fields such as drafting notes. Before, setting Content fields always left the post body out. Lists without the line work as before.
* Fix: blocks no longer run together in the Markdown. A Details summary, an image or embed caption, and a table caption are now each on their own line, so a heading after one of them stays a heading and words from neighbouring blocks no longer merge. Files already exported change when they are next generated.
* Fix: Preformatted blocks are exported as fenced code blocks, so their spacing and line breaks survive when the Markdown is read or rendered. They were plain text before, and the paragraph after them joined the same line.
* Feature: the Markdown body of a post now starts with its title as a level 1 heading (`# Post Title`). The title was only in the frontmatter, so an agent or tool that drops the frontmatter got a body with no title. Files already exported gain the heading when they are next generated.
* Feature: taxonomy archive Markdown now has a `modified` date in its frontmatter: the newest `modified` date among the posts it lists. Post exports had one and archives did not, so a tool deciding whether to fetch an archive again had nothing to go on. Archive files gain it when they are next generated.
* Fix: `wp markdown-agents generate-taxonomies`, `generate-indexes` and `prune-stats` now work as documented. They were only registered with underscores (`generate_taxonomies`), which still work.
* Fix: `wp markdown-agents generate --post-id=<id>` now says why it skips a post, for example because it is password-protected. It said "Failed", as if something had gone wrong.
* Performance: early serving now answers child pages of hierarchical post types whose URL starts with the type's slug, such as `/city/lagos/trends/`. It could not find their files and left them to WordPress, which served the same Markdown about ten times slower; on one site that was 12% of the Markdown requests early serving should have answered.
* Fix: early serving no longer answers with a 500 error when an AI agent asks for a URL with two or more dots in one segment, such as `/assets/report_v.5_final.pdf`. Those requests are left to WordPress. Only sites that have switched early serving on were affected.
* Performance: long command-line runs use less memory. WordPress's in-memory cache is emptied every 500 posts; on a test site with 1,800 heavy posts the peak fell from 122 MB to 105 MB, for under 1% more time.

= 1.8.0 =
* Experimental: optional early serving, off unless you switch it on. Copy `mu-plugins/markdown-for-agents-early.php` into `wp-content/mu-plugins/` and Markdown requests are answered before other plugins, the theme and the main query load, using the same triggers, response headers and statistics as before. On one Pressable site that took a Markdown request from 250 ms of CPU and 28 MB to 13 ms and 6 MB. It finds the export from the URL path and serves it only if the file's own permalink matches. It stands aside while anything hooks a serving filter it can't apply, while a regular plugin or the theme hooks one of the two response filters it does apply or moves the uploads directory, and after a plugin or theme change until a full page load has checked again. It leaves any URL it can't match, including the posts page, and any URL with a query string other than `output_format`, to WordPress. Responses carry `X-Markdown-Source: markdown-for-agents-early`. It skips regular plugins and the theme, has been measured on one site only, and may change or be removed; read docs/early-serving.md first.
* Developer: Markdown responses and their statistics are sent by a new `MarkdownResponder` class shared by both serving routes. No change to hooks or output.
* Feature: Markdown served through WordPress (`?output_format=md`, `Accept: text/markdown` or a known AI User-Agent) now names the page as canonical with `Link: <…>; rel="canonical"`: the post's own canonical URL from `wp_get_canonical_url()`, or the term's archive URL for taxonomy archives. Search engines and AI search indexes then cite the page rather than the Markdown. Direct `/wp-content/uploads/…` file URLs are served by the web server and don't get the header. New `markdown_for_agents_canonical_url` filter to change or omit it.
* Feature: access statistics are now cleaned up automatically. Daily totals older than the period set under Settings → Agent Detection → Statistics are deleted once a day by WP-Cron. The default is 365 days, so no existing site loses data on update (statistics started in March 2026). Choose 30, 90 or 180 days, or keep everything. `wp markdown-agents prune-stats` still works for one-off clean-ups.
* Feature: RiverBot and ibou-search are now recognised as AI search indexers. Both name themselves but were not on the list, so one site's statistics missed about 1,650 of their page requests in a week (plus 3,300 Markdown requests from ibou-search, which were counted but not categorised).
* Feature: YouBot (You.com) and KeenableBot are recognised as AI search indexers, and ClueWeb-Crawler (Carnegie Mellon's research corpus crawler) as a training crawler. KeenableBot and ClueWeb-Crawler are served Markdown on their User-Agent, because they asked for it or followed Markdown links; YouBot is counted but served HTML. The same three join the shared agent-signals list (revision 2) used by MfA Signals and MfA Homepage.
* Feature: AzureAI-SearchBot is recognised as an AI search indexer. It names itself but was not on the list, so one site's statistics missed its 164 page reads in a week. It is counted but served HTML, because it never asked for Markdown, and it has no operator, because Microsoft doesn't document it. It also joins the agent-signals list (revision 3).
* Feature: meta-webindexer, Meta's crawler for Meta AI search, is now served Markdown on its User-Agent. It was recognised but served HTML, and on one site about 1,000 of its page reads a week got HTML while it followed Markdown links 58 times. Sites with saved settings are offered it once under Settings → Agent Detection. The agent-signals list (revision 3) serves it too.
* Fix: a site whose saved agent list was empty when it updated to 1.7.3 now gets back the 13 agents that have been on the list since 1.1.0, including GPTBot, ChatGPT-User, ClaudeBot and PerplexityBot. The update treated them as deliberately removed, so they were never served Markdown on their User-Agent. A list that still holds any of the 13 keeps its removals. Sites already updated to 1.7.3 or later are not changed: check Settings → Agent Detection and add any of the 13 that are missing.
* Fix: images in exported Markdown are no longer split from what follows them. A blank line was forced after any image followed directly by a character, which broke linked images (`[![Logo](logo.png)](https://example.com)` lost its link), moved a full stop after an image into a paragraph of its own, and changed image syntax shown inside inline code and code blocks. Run `wp markdown-agents generate --force` (or regenerate from the settings screen) to fix files already exported.
* Fix: a link that wraps a whole card (image, tags, heading, summary) now exports as one valid Markdown link. Headings, list items and blank lines were put inside the link text, so Markdown readers ended the link early, the card's title and summary lost their link, and a stray `](url)` was left behind. Link text that runs over more than one line is now joined into one line with single spaces. Heading, bullet and quote markers are dropped; all text, numbers and images are kept. Links whose text is already on one line are unchanged. Regenerate to fix files already exported.
* Fix: shortcodes and blocks that read the current post now render against the post being exported. Generation ran with no global post under WP-CLI and cron, and with whichever post was already set during an admin save, so anything calling `get_the_ID()` or `get_post()` with no argument got the wrong post or none. On one site, a report page's key data exported as "No parent post found." while the page itself showed the figures. The global post and the loop globals `setup_postdata()` sets are restored after each post. Regenerate to fix files already exported.
* Fix: the statistics screen shows the `Mozilla` label as "Unidentified (browser-like)". It is what gets recorded when a client posing as an ordinary browser asks for Markdown, and it read like the name of an agent. Stored labels are unchanged.
* Developer: new `markdown_for_agents_stats_sections` action on the Agent Stats screen, passed the date range shown. A companion plugin such as MfA Signals can add its own sections there, for example the pages agents read as HTML, which this plugin does not count.
* Change: the admin menu is now "Agents", with "Stats" as its first item. It read "Agent Stats" twice, and MfA Signals and MfA Homepage add "Signals" and "Homepage" under it. The page address is unchanged, so bookmarks and links still work.
* Fix: a post that moves to any non-public status now loses its Markdown file. Only private, draft, pending and trash were handled, so a published post that was scheduled again or moved to a custom status (for example by an editorial workflow plugin) kept its file. Serving was already blocked; the file stayed on disk and in the bundle.
* Fix: taxonomy archives no longer list password-protected or excluded posts. They showed the post's title and its manual excerpt, which WordPress itself hides for protected posts. Regenerate taxonomy archives to fix files already exported.
* Fix: with automatic generation turned off, existing taxonomy archives are now refreshed when a post becomes private, draft, scheduled, trashed, password-protected or excluded. Before, they kept listing the post until the next manual run. Archives that do not exist yet are not created.
* Fix: the export directory's `.htaccess` now uses `Require all denied` on Apache 2.4, keeping `Deny from all` for Apache 2.2. Apache 2.4 ignores `Deny from all` unless mod_access_compat is loaded, so direct requests for the `.md` files could succeed. An unmodified `.htaccess` from an earlier version is replaced on the next write; a customised one is left alone. nginx does not read `.htaccess`: see the CDN and cache guide.
* Performance: on HTML pages, the Markdown alternate for the `Link` header and the `<link rel="alternate">` tag is now worked out once per request instead of twice.

= 1.7.4 =
* Fix: bulk generation is lighter on large sites. The `index.md` listings were rebuilt from every published post at the end of every background tick, so each tick got slower as the site grew. They are now rebuilt once, after the last batch.
* Fix: generation no longer fetches embeds. WordPress turned every embed URL (YouTube, Vimeo, block-editor embeds and so on) into the provider's HTML. Because generation runs outside a page view, it missed the embed cache the site already had, so each embed meant a fresh HTTP request, including requests from the site to itself. The `<iframe>` that came back was then converted to nothing. The embed URL is now kept as a plain link in the Markdown. Sites with many embeds generate much faster and put less load on the server while a job runs. The `markdown_for_agents_autoembed` filter turns the old behaviour back on.
* Feature: new `markdown_for_agents_tick_interval` filter to set the pause between background ticks (default 1 second), so a small server can be given time to serve other requests while a job runs.

= 1.7.3 =
* Fix: child pages with the same slug under different parents (for example `/about/team/` and `/services/team/`) no longer overwrite each other's Markdown file. Child pages of hierarchical post types are now exported under their ancestors' slugs (`page/about/team.md`); top-level pages and non-hierarchical types keep their paths. After updating, regenerate (Settings → Generate everything, or `wp markdown-agents generate`) so child pages get their new files. Regenerating also removes the old flat files.
* Fix: renaming or moving a post deletes its Markdown file at the old path, and renaming or moving a parent page regenerates its child pages at their new paths (when auto-generate is on).
* Fix: the `markdown_for_agents_export_path` filter can now point at a directory that does not exist yet. Such paths were previously ignored without warning.
* Fix: `wp markdown-agents delete --post-type` now removes files in subdirectories too.
* Fix: Markdown responses no longer start with stray whitespace printed by a theme or another plugin (for example a tab after a closing `?>`), which stopped strict parsers from finding the front matter.
* Fix: sites with saved settings now pick up AI User-Agent strings added to the defaults in later releases. Each new default is added once, so strings an admin removed stay removed. Mozilla-style bot User-Agents (e.g. bingbot, Applebot) are now labelled by their own name in the statistics instead of 'Mozilla'.
* Fix: Markdown requests for category and tag archives are now counted in the statistics. The statistics page lists term archives alongside posts (for example "Category: News"). The database table gains an `object_type` column; the migration runs automatically on update. Term history starts from the update.
* Fix: HTML in frontmatter values (for example ACF WYSIWYG fields, titles and excerpts) is converted to plain text, and HTML entities are decoded. Regenerate after updating to clean existing files.
* Fix: internal links in exports now point at the target page's canonical URL with `?output_format=md` instead of the static `.md` file in uploads. Some web servers send those files as `application/octet-stream` or block them (403), so agents could not follow the links. Pagination links stay as HTML links. Regenerate after updating.
* Fix: pagination links in exports generated from the block editor no longer point at `wp-admin/post.php` with a nonce. Content is now rendered as if requested at the post's permalink.
* Feature: Generate everything, per-post-type generation and `wp markdown-agents generate` now delete Markdown files that the run did not rewrite, so files left at old paths (after a slug or parent change, or for posts deleted while auto-generate was off) are removed. Nothing is deleted if any post fails to generate. `wp markdown-agents generate --incremental` does not delete files.
* Feature: after updating, sites with existing Markdown files see an admin notice asking them to regenerate, with a link to the Generate everything button. The notice goes away when regeneration finishes.
* Feature: new `markdown_for_agents_post_relative_path` filter to change a post's export path. Unlike `markdown_for_agents_export_path`, it is honoured by manifests, index listings and link rewriting as well as generation and serving. The README has snippets for WPML and Polylang sites where translations share a slug.
* Feature: new `markdown_for_agents_is_eligible` filter to stop otherwise eligible posts being exported.
* Feature: a Reset button beside Filter on the statistics page, shown whenever a filter or non-default date range is applied. It returns to the default view: all pages, operators, agents and methods over the last 7 days.

= 1.7.2 =
* Feature: the statistics page opens on the last 7 days by default. Last 30 days, This month, All time and custom dates are unchanged.
* Feature: statistics dashboard summary showing recorded Markdown requests, most requested page, leading agent and leading operator for the selected filters and date range. Ties are shown as ties, and deleted posts are labelled by ID.
* Feature: operator cards (OpenAI, Anthropic, Google, …) with per-agent totals. Selecting a card filters the summary, chart and tables while keeping other filters. Agents without reviewed operator details are counted under Unattributed, so the cards always add up to the total. New `markdown_for_agents_agent_operators` filter.
* Feature: Top pages table listing the 10 most requested pages, with request counts and share of the total, for the selected filters and date range. Tied pages share a rank. Selecting a page filters the whole report.
* Feature: the statistics page filter is now a type-to-search box with suggestions, replacing a dropdown that listed every page ever requested. Page titles load in a single query.
* Fix: the statistics chart now includes Unknown requests (as a grey top layer), so each bar adds up to the day's total and the chart matches the summary and cards.
* Fix: statistics cards no longer overflow the screen on narrow (phone-width) admin screens.
* Fix: count only singular Markdown GET selections. HEAD probes and other HTTP methods no longer inflate page-access statistics; negotiated response headers remain available.
* Docs: add Cloudflare rule ordering and free-plan limitations, a bypass-expression generator from saved agent options, complete LiteSpeed UA exclusions, both-order GET verification and CDN/static statistics caveats. Correct unconditional cache guarantees.

= 1.7.1 =
* Fix: frontmatter keys for nested (dot notation) fields are no longer dropped or renamed when two configured fields share the same leaf name, or when a leaf name clashes with an automatic key such as `author` or `tags`. Colliding fields now keep their full dotted path as the key. Non-colliding fields keep their existing short key, so output for existing sites is unchanged.
* Fix: taxonomy terms and posts used as frontmatter values are now serialised as their term name or post title instead of a class name, in list items as well as single values.
* Docs: new Caching section covering the cache headers the plugin sends, why a full-page cache can answer `Accept`-negotiated requests before WordPress runs, and the LiteSpeed Cache exclusions and `.htaccess` rules to configure.

= 1.7.0 =
* Bulk generation now runs as a background WP-Cron job: starting a run returns immediately, and it continues in the background provided WP-Cron is working on the site. If WP-Cron is not working, progress only advances while a wp-admin page is open (see the FAQ for what to check).
* Fixed a bug where a run containing posts skipped for good reason (password-protected, draft, excluded from export) could run forever instead of finishing.
* Bulk generation no longer slows down the further it progresses through a large site.
* Generating taxonomy archives no longer loads every term of every public taxonomy into memory before starting, and the export bundle (`.zip`) is rebuilt in its own step rather than tacked onto whichever request happens to finish last.
* A run that is interrupted (e.g. by a server restart) now resumes automatically, without needing to be started again by hand.
* Progress now shows skipped counts separately from errors, and starting a second run while one is already in progress shows that run's live progress instead of an error.
* Added the `markdown_for_agents_tick_budget` filter, for site owners who want to tune how many seconds each background tick may spend.

= 1.6.2 =
* Refresh the default AI User-Agent list from 13 strings to 70, sourced from the Cloudflare Radar bot directory. Radar verifies bot operators rather than accepting community reports, and its `AI_ASSISTANT`, `AI_SEARCH` and `AI_CRAWLER` categories map directly onto the plugin's existing On-demand, Search and Training intent categories. New entries include `MistralAI-User`, `Google-Agent`, `DuckAssistBot`, `meta-externalfetcher`, `Claude-SearchBot`, `Bravebot`, `Amzn-SearchBot`, `Cloudflare-AI-Search`, `KimiBot`, `PetalBot`, `GoogleOther`, `CloudVertexBot` and `ICC-Crawler`. Each entry in `Options::get_defaults()` is annotated with its source.
* Fix a mismatch between detection and stats categorising: `OAI-SearchBot`, `Claude-User` and `Perplexity-User` were classified by the stats "intent" categories but were absent from the detection list, so the On-demand category could never be populated from User-Agent matches.
* Extend the intent-category map to cover every shipped User-Agent string. The change is strictly append-only: all thirteen original User-Agent strings are retained and each still matches to the same stored label and resolves to the same category as in 1.6.1, so existing statistics are unaffected. New entries use specific rather than broad substrings, so no agent's history splits across two labels — `Applebot` is deliberately excluded for this reason, since it would shadow the existing `Applebot-Extended` label.
* Existing installations keep their saved User-Agent list; the new defaults apply to fresh installs. To adopt them, drop the saved value so the defaults reapply: `wp option patch delete markdown_for_agents_options ua_agent_strings`. Note that emptying the settings textarea is not equivalent — that saves an empty list and stops User-Agent matching altogether.

= 1.6.1 =
* Harden content negotiation against full-page caches that ignore `Vary` (observed on managed WordPress hosting: a cached HTML variant is served at the edge before WordPress runs, so `Accept: text/markdown` requests receive HTML). HTML responses for pages with a Markdown alternate now send `Vary: Accept` plus an HTTP `Link: <…>; rel="alternate"; type="text/markdown"` header, so HEAD-only clients and non-HTML-parsing agents can discover the query-param URL, which is immune to cache-variant confusion. New `markdown_for_agents_html_headers` filter to modify or omit either header.
* The `markdown_for_agents_cache_headers` filter now receives the access method (`query-param`, `accept-header` or `ua`) as a third argument, so cache policy can be relaxed only for query-param requests (a distinct URL with its own cache key) while same-URL negotiated responses stay uncacheable. Defaults are unchanged.
* Performance and scaling fixes: bundle builds on large exports no longer risk timing out (the `.zip` writer now scales linearly with file count instead of quadratically), and internal links written against a post's previous slug are resolved correctly again.
* Bulk generation errors are now surfaced in the admin UI, with per-item detail (post/term and reason) rather than a silent failure or bare count.
* Add a "Settings" link to the plugin's entry on the Plugins list page.

= 1.6.0 =
* Add OKF (Open Knowledge Format) directory indexes: `index.md` listings generated at the export root and in every post-type and taxonomy directory, regenerated automatically as content changes. New `wp markdown-agents generate-indexes` command (with `--dry-run`); `status` and `delete --all` are index-aware.
* Add OKF-compliant frontmatter: `timestamp` and flat cross-taxonomy `tags` frontmatter keys, and internal links in Markdown bodies and taxonomy archives rewritten to point at the `.md` file versions. Always on.
* New filters `markdown_for_agents_flat_tags` and `markdown_for_agents_index_content`; new actions `markdown_for_agents_taxonomy_file_generated` and `markdown_for_agents_taxonomy_file_deleted`.
* Add optional downloadable OKF bundle (Settings → Markdown for Agents → "Build downloadable bundle (.zip + manifest)"): packages the export tree into a `.zip` archive with internal links rewritten to relative form and a freshly regenerated `manifest.json`, so an extracted bundle is traversable offline and change-trackable. Also displays an ARD discovery catalog (`ai-catalog.json`) for manual deployment to `/.well-known/ai-catalog.json` — the plugin never serves this path itself. Rebuilt synchronously after bulk generation and on a debounced WP-Cron schedule after individual saves; also available via `wp markdown-agents bundle`. Off by default. New filter `markdown_for_agents_ai_catalog`.
* Fix: uninstall now removes the actual `.zip` bundle (it previously targeted a stale `.tar.gz` path), and also cleans up the stats table, DB-version option, pending-regeneration transient and scheduled bundle rebuild.
* Fix: table `<caption>` text is no longer dropped from converted Markdown tables, and Gutenberg code-block extraction no longer raises a deprecation notice on PHP 8.5.
* Internal clean-up: single coordinator for manifest-then-bundle rebuilds across CLI, admin and cron; removed dead code left from earlier designs (including the unused `frontmatter_format` option); expanded test coverage for table/code-block conversion.

= 1.5.1 =
* Add `markdown_for_agents_cache_headers` filter so the cache-related headers on Markdown responses can be customised (e.g. to allow CDN caching where `Vary` is honoured). Defaults are unchanged and remain cache-bypassing.

= 1.5.0 =
* Add new 'skipped' grouping on generating MD files to show those that have been skipped for good reason (password or draft etc) rather than failed.
* Add new 'Agent Class' graph display on Agent Stats page which mimics Known Agents classifications to help understand traffic patterns
* Better documentation for caching and generation logic

= 1.4.5 =
* Fix: Issues where memcache could cause problems on CLI invoked rebuilds on large sites. Also resolves minor issues with <script> and <style> outputs generated by post filters appearing in MD output, while allowing for same in <code> blocks where needed.

= 1.4.4 =
* Fix: full-page caches (LiteSpeed, Varnish, nginx fastcgi_cache) could store the Markdown response under a page URL when an AI agent or `?output_format=md` request hit it first, then replay the `.md` body to subsequent HTML browser requests. Markdown responses now send `Cache-Control: private, no-store`, `X-LiteSpeed-Cache-Control: no-cache`, `X-Accel-Expires: 0`, and `Vary: Accept, User-Agent` unconditionally.

= 1.4.3 =
* Update to fix deleting posts on status change outside of auto-update flow

= 1.4.2 =
* Fixed issue with private/draft posts being created as MD files and added checkbox to post edit pages to exclude posts from MD generation. Also fixes small issue in unusual taxonomy slugs prodducing incorrect URLs in Topics secion of MD body. Adds Strauss namespacing to html-to-markdown/Composer includes to avoid collisions.

= 1.4.1 =
* Removed `llms.txt` index generation. The `LlmsTxtGenerator` class, its `--with-llmstxt` WP-CLI flag on `wp markdown-agents generate`, and the corresponding unit tests have been dropped.

= 1.4.0 =
* Add notices and copy around generating and regenerating content on install and updates to Settings
* Add transient to store and note when content needs regenerating

= 1.3.0 =
* Optional hierarchy frontmatter fields (`parent`, `ancestors`, `children` IDs) for hierarchical post types (pages, etc.).
* Optional author display name in frontmatter.
* Optional root-relative paths for featured images (survives domain migrations).
* Optional `## Topics` section appended to the Markdown body with linked taxonomy terms.
* Export preview — "Preview Markdown" button in the post meta box renders generated Markdown inline without writing to disk.
* New WP-CLI command: `wp markdown-agents prune-stats [--days=<n>] [--yes]` — removes access stats older than N days.
* Manifest hash now covers taxonomy term slugs — incremental export correctly detects posts whose terms changed.

= 1.2.0 =
* Taxonomy archive support — generates Markdown index files for all public taxonomy terms (categories, tags, custom taxonomies), served via content negotiation.
* Taxonomy archives auto-regenerate when any post in the term is saved or deleted.
* AJAX bulk generation for taxonomy archives on the Settings page with live progress counter.
* New WP-CLI command: `wp markdown-agents generate-taxonomies [--taxonomy=<slug>] [--dry-run]`.
* `<link rel="alternate" type="text/markdown">` tag now emitted on taxonomy archive pages.
* New filter: `markdown_for_agents_serve_taxonomies` to enable/disable taxonomy archive serving globally.
* New filter: `markdown_for_agents_taxonomy_frontmatter` to modify taxonomy archive frontmatter before serialisation.
* Bulk generation buttons converted to AJAX with live counter — no more page timeouts on large sites.

= 1.1.0 =
* Per-post-type field configuration for frontmatter and content fields.
* ACF support with dot notation for nested group fields.
* Content fields option — use ACF/meta fields as body content instead of post_content.
* ACF relationship fields automatically normalised to post titles.
* Added manifest.json generation with content hashes and change tracking.
* New `--with-manifest` flag for `wp markdown-agents generate`.
* Manifest is generated per post-type folder for independent change tracking.
* Incremental export via `--incremental` — skips unchanged documents.
* Delta file (`changes.json`) generated for RAG system integration.
* Access statistics — logs AI agent requests; dedicated stats admin page.
* UA detection — configurable User-Agent strings force Markdown serving.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.8.1 =
You do not need to regenerate. Markdown now starts with the post title as a heading and keeps blocks apart; existing files pick this up when they are next generated. Also fixes early serving errors and several WP-CLI commands.

= 1.8.0 =
Regenerate after updating: the link and image fixes change files already exported, and the plugin shows a notice until you do. Also adds automatic clean-up of old statistics (365 days by default) and a hook for MfA Signals on Agent Stats.

= 1.7.4 =
Makes bulk generation faster and lighter on large sites, and stops generation fetching embeds. You do not need to regenerate. Regenerate only if you want embed URLs to appear as links in files that already exist.

= 1.7.3 =
You must regenerate all Markdown files after upgrading: go to Settings → Markdown for Agents and click Generate everything. Links, frontmatter and child page paths have changed. Regenerating also removes files left at old paths.

= 1.4.4 =
Fixes a cache-poisoning issue where full-page caches (e.g. LiteSpeed) could serve the Markdown variant to regular browsers. Recommended upgrade if you run any reverse-proxy or page cache. Purge your cache after upgrading.

= 1.4.3 =
* Update to fix deleting posts on status change outside of auto-update flow

= 1.4.2 =
* Fixed issue with private/draft posts being created as MD files and added checkbox to post edit pages to exclude posts from MD generation. Also fixes small issue in unusual taxonomy slugs prodducing incorrect URLs in Topics secion of MD body. Adds Strauss namespacing to html-to-markdown/Composer includes to avoid collisions.

= 1.4.1 =
Removes `llms.txt` index generation, including the `--with-llmstxt` WP-CLI flag. If you relied on this output, stay on 1.3.x or generate `llms.txt` externally.

= 1.3.0 =
New optional frontmatter fields (hierarchy, author, relative image paths), a Topics body section, inline Markdown preview, and the prune-stats WP-CLI command. All features are opt-in via Settings. No breaking changes or database migrations required.

= 1.2.0 =
Adds taxonomy archive support and AJAX bulk generation. No breaking changes. Taxonomy archive files will be generated on the next post save or via Settings → Generate All Taxonomy Archives.

= 1.1.0 =
Per-post-type field configuration, ACF support, and manifest-based change tracking.

= 1.0.0 =
Initial release.
