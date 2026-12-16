# Markdown for Agents and Statistics

> Serve pre-generated Markdown files to AI agents via HTTP content negotiation.

[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-blue)](https://www.php.net/)
[![WordPress 6.3+](https://img.shields.io/badge/WordPress-6.3%2B-blue)](https://wordpress.org/)
[![License: GPL v3](https://img.shields.io/badge/License-GPL%20v3-blue.svg)](https://www.gnu.org/licenses/gpl-3.0)

A WordPress plugin for [The Chancery Lane Project](https://chancerylane.uk) that converts post content to Markdown and serves it to AI agents and LLM tools via standard HTTP content negotiation.

---

## How it works

1. Posts and taxonomy archive pages are converted to Markdown and saved as static files on disk inside `wp-content/uploads/`.
2. When a request arrives with `Accept: text/markdown`, the `?output_format=md` query parameter, or a known AI User-Agent, WordPress serves the pre-generated `.md` file directly - no page render required.
3. A `<link rel="alternate" type="text/markdown">` tag is injected into each page's `<head>` so agents can discover Markdown versions automatically.

---

## Features

- **Content negotiation** - serves Markdown on `Accept: text/markdown`, `?output_format=md`, or known AI User-Agent strings
- **Taxonomy archive support** - category, tag, and custom taxonomy archives served as Markdown post listings
- **Auto-generation** - files regenerated on post save; taxonomy archives regenerated when any post in the term changes
- **Bulk generation** - generate all files from the admin settings page as a background WP-Cron job (start it and close the tab; the page polls for progress) or synchronously via WP-CLI
- **Per-post-type field configuration** - choose which meta/ACF fields appear in frontmatter or body
- **ACF support** - dot-notation for nested group fields (e.g. `group.subfield`); relationship fields normalised to post titles
- **Manifest + incremental export** - content-hash manifest, refreshed automatically before every bundle rebuild or on demand via `--with-manifest`/`--incremental`; `changes.json` delta for RAG sync
- **OKF directory indexes** - `index.md` listings at the export root and in every post-type and taxonomy directory ([Open Knowledge Format](https://github.com/GoogleCloudPlatform/knowledge-catalog) §6), kept current automatically
- **OKF-compliant frontmatter and links** - `timestamp` and flat cross-taxonomy `tags` frontmatter keys, and internal links rewritten to point at the Markdown versions of pages (`?output_format=md`), always on
- **Access statistics** - logs AI agent requests with a filterable stats page (default: last 7 days) showing a headline summary (recorded requests, most requested page, leading agent and operator), operator cards that filter the report, intent breakdowns, and per-agent, per-page (posts and taxonomy term archives) and per-access-method records with date range filtering and pagination. Daily totals are kept for 365 days by default and pruned once a day (Settings → Agent Detection → Statistics: 30, 90, 180 or 365 days, or keep everything)
- **WP-CLI commands** - `generate`, `status`, `delete`, `generate-taxonomies`, `generate-indexes`
- **Filterable** - numerous WordPress filters to customise output, frontmatter, and serving behaviour
- **Fully unit-tested** - PHPUnit 9.6 test suite

---

## Requirements

- PHP 8.1+
- WordPress 6.3+

---

## Installation

### From source

```bash
git clone https://github.com/chancery-lane-project/wp-mfa-plugin.git markdown-for-agents
cd markdown-for-agents
composer install        # populates vendor-prefixed/ via Strauss
composer install --no-dev   # then strip dev deps for release
```

The first `composer install` runs [Strauss](https://github.com/BrianHenryIE/strauss) automatically to namespace-prefix `league/html-to-markdown` into `vendor-prefixed/`, isolating the plugin from any other plugin shipping the same library. The second pass with `--no-dev` removes Strauss and its build-time dependencies; `vendor/league/html-to-markdown/` is reinstalled at this point but is stripped from the SVN deploy via `.distignore` so only the prefixed copy ships.

Upload to `wp-content/plugins/markdown-for-agents/` and activate through the WordPress Plugins screen.

### WordPress.org

Search for **Markdown for Agents and Statistics** in the WordPress plugin directory, or install directly from **Plugins → Add New**.

---

## Configuration

Navigate to **Settings → Markdown for Agents**.

| Setting | Description |
|---|---|
| Export directory | Subdirectory inside `wp-content/uploads/` where `.md` files are stored |
| Post types | Which post types to generate Markdown for |
| Auto-generate | Regenerate files automatically on post save |
| User-Agent detection | Force Markdown serving for specific AI User-Agent strings |
| Field configuration | Per-post-type frontmatter and content field mappings |
| Build downloadable bundle | Maintains a `.zip` of the export tree with relative internal links, generates `manifest.json`, and displays an ARD discovery catalog panel (`ai-catalog.json`, for manual deployment to `/.well-known/`) (off by default; no other toggle required) |

Bulk generation (the "Generate everything" / per-post-type / taxonomy buttons) runs in the background via WP-Cron, so it needs WP-Cron working on the site. If `DISABLE_WP_CRON` is set and a system cron calls `wp-cron.php` instead, that cron must run as the same user as the web server, or the files it writes will fail permission checks.

When every post generates without error, a bulk run (and a full `wp markdown-agents generate`) ends by deleting `.md` files in the generated post types' directories that the run did not rewrite. These are files at paths no current post uses: from before a slug or parent change, from before 1.7.3 for child pages, or for posts deleted or made ineligible while auto-generate was off. The run compares each file's modification time with a time it records on the export filesystem before writing the first post. If any post fails, nothing is deleted, because a failed post's previous file must stay. A type's `index.md`, `manifest.json` and taxonomy archives are never deleted. `--incremental` runs skip unchanged posts, so they do not delete files. Posts moved with the legacy `markdown_for_agents_export_path` filter into another post type's directory are deleted when only that other type is regenerated; use `markdown_for_agents_post_relative_path` instead.

If WP-Cron is not working, a run sits at `running` with little or no progress rather than failing outright, since there is no page load to trigger the next batch. Check whether `DISABLE_WP_CRON` is set with no system cron behind it, and whether a firewall or HTTP auth blocks the loopback request WordPress makes to its own `wp-cron.php`.

There is no cancel button, but deactivating the plugin stops a run in progress: it clears the job record and unschedules its background events. Reactivating leaves already-generated files untouched. This is blunt — it also stops Markdown serving while deactivated.

---

## Caching

Markdown is served on the same URL as the HTML page, chosen by content negotiation. That only works if the page cache in front of WordPress either lets agent-shaped requests through or keys its cache on them. The plugin sends the right signals on both sides:

- **Markdown responses** carry `Cache-Control: private, no-store`, `X-LiteSpeed-Cache-Control: no-cache` and `Vary: Accept, User-Agent`, so caches that respect these headers do not store the negotiated Markdown variant. An overriding cache rule can defeat them.
- **HTML responses** with a Markdown alternate carry `Vary: Accept` and a `Link: <…?output_format=md>; rel="alternate"; type="text/markdown"` header.

What the plugin cannot control is a cache that answers before WordPress runs. Most full-page caches do not key on the `Accept` header, so a warm HTML entry is served to `Accept: text/markdown` requests as if they were browsers. The advertised `?output_format=md` alternate is the preferred route when every cache preserves that query parameter or bypasses it. It does not bypass firewall or bot blocking. UA-only requests also need bypass on a warm HTML URL; HTML varying on Accept alone does not separate them from browsers.

See the [CDN and cache guide](docs/cdn-caching.md) for the Cloudflare checklist, a bypass-expression generator using the installed agent list, nginx/Varnish/managed-host guidance, and verification in both request orders. Cloudflare bypass must follow cache-everything; the measured free-plan limitation for unlisted Accept-only clients remains explicit. The LiteSpeed configuration below is a worked example.

Both sets of headers are filterable (`markdown_for_agents_cache_headers`, `markdown_for_agents_html_headers`). Relax caching only per access method after checking every cache key; keying on Accept alone does not make UA-only Markdown safe to cache. Direct uploads are a separate static path: they bypass these PHP headers and the plugin counters. See the [static-export and statistics limits](docs/cdn-caching.md#direct-uploads-are-a-separate-path).

### LiteSpeed Cache

LiteSpeed Cache does not vary its cache on `Accept` and, by default, does not treat `output_format` as a cache-busting query string. Without configuration it can serve a cached HTML page to an agent negotiating for Markdown, or cache the static `.md` files and keep serving them after a post has been regenerated. Configuration reported by a user running the plugin behind LiteSpeed (see [issue #22](https://github.com/chancery-lane-project/wp-mfa-plugin/issues/22)):

**LiteSpeed Cache → Cache → Excludes**

| Setting | Value |
|---|---|
| Do Not Cache URIs | `/wp-content/uploads/wp-mfa-exports/` (use your configured export directory) |
| Do Not Cache Query Strings | `output_format` |
| Do Not Cache User Agents | Every configured agent substring, one per line (not just GPTBot/ClaudeBot) |

LiteSpeed supports [partial UA matches, one per line](https://docs.litespeedtech.com/lscache/lscwp/cache/#do-not-cache-user-agents). Copy the complete list from the plugin settings, or print the saved list with WP-CLI:

```bash
wp eval '$o = \Tclp\WpMarkdownForAgents\Core\Options::get(); echo implode("\n", $o["ua_agent_strings"]) . "\n";'
```

Regenerate the exclusions when that list changes. The UA setting handles UA-only requests after HTML has been cached. On multisite, check Network Admin for the setting.

**`.htaccess`**, to cover the `Accept` header route, which those settings do not reach:

```apache
<IfModule LiteSpeed>
RewriteEngine On

# Don't cache Markdown negotiated via the Accept header
RewriteCond %{HTTP_ACCEPT} text/markdown [NC]
RewriteRule .* - [E=Cache-Control:no-cache]

# Don't cache Markdown requested via the query parameter
RewriteCond %{QUERY_STRING} (^|&)output_format=(md|markdown)(&|$) [NC]
RewriteRule .* - [E=Cache-Control:no-cache]
</IfModule>
```

These rules bypass requests with Markdown triggers while ordinary browser requests can remain cached. A matching UA is a serving hint, not authenticated bot identity. Do not add `User-Agent` to the cache key as a way of separating agents; that fragments the cache for every visitor.

---

## Early serving (experimental)

Experimental and off by default: most sites don't need it, and it may change or be removed in a later release. Every Markdown response is sent `no-store`, so every one reaches WordPress, and by `template_redirect` WordPress has loaded every plugin and the theme. Copying `mu-plugins/markdown-for-agents-early.php` into `wp-content/mu-plugins/` lets the plugin answer Markdown requests before those load, with the same triggers, headers and statistics. On one Pressable site that cut a Markdown request from 250 ms of CPU to 13 ms; other sites have not been measured. Early requests skip regular plugins and the theme, so maintenance mode, access rules and response headers they add do not apply. It stands aside automatically while anything hooks a serving filter it can't apply, while a regular plugin or the theme hooks one of the two response filters it does apply or moves the uploads directory, and after a plugin or theme change until a full page load has checked again. It leaves any URL it can't match, and any URL with a query string other than `output_format`, to WordPress. Responses carry `X-Markdown-Source: markdown-for-agents-early`. Read [docs/early-serving.md](docs/early-serving.md) for what it skips and how to check it before switching it on.

## File structure

```
wp-content/uploads/{export_dir}/
  index.md                     ← OKF root index (declares okf_version)
  {post-type}/
    index.md                   ← directory listing (title + excerpt per post)
    {slug}.md                  ← singular post file
    {parent-slug}/{slug}.md    ← child page of a hierarchical type (e.g. page/about/team.md)
    manifest.json              ← content hashes + change tracking
    changes.json               ← delta since last export (for RAG sync)
  taxonomy/
    index.md                   ← taxonomy directory listing
    {taxonomy}/
      index.md                 ← term listing for this taxonomy
      {term-slug}.md           ← taxonomy archive file
```

---

## Markdown format

### Singular post

```markdown
---
title: "Post Title"
date: 2025-01-15T00:00:00Z
modified: 2025-03-10T00:00:00Z
permalink: "https://example.com/post-slug/"
type: post
status: publish
excerpt: ""
wpid: 42
featured_image: "https://example.com/wp-content/uploads/image.jpg"
# ... taxonomy terms and any configured custom fields
---

# Post Title

Post content converted to Markdown.
```

The body starts with the title as a level 1 heading, so a reader that drops the frontmatter still gets it. Headings in the post content follow under it.

### Taxonomy archive

```markdown
---
title: "Climate Law"
type: taxonomy_archive
taxonomy: category
slug: climate-law
term_id: 42
permalink: "https://example.com/category/climate-law/"
post_count: 23
modified: "2026-12-14T10:30:00Z"
description: "Posts about climate law and policy."
---

# Climate Law

Posts in this archive: 23

- [Post Title One](https://example.com/post-title-one/) - Excerpt text here.
- [Post Title Two](https://example.com/post-title-two/)
```

`modified` is the newest `modified` date among the listed posts, so it changes whenever one of them does. It is left out when the archive lists no posts.

### Latest Posts dates

Core's **Latest Posts** block puts each post's date straight after its title with no space between them. In the export, and only there, the date is wrapped in brackets after a space, so a list with **Display post date** on exports as:

```markdown
- [Climate literacy is a core legal competency](https://example.org/news/…/?output_format=md) (October 19, 2026)
```

The date uses the site's date format. The export is static, so the list is as current as the page's last regeneration.

---

## OKF (Open Knowledge Format)

The export tree follows [OKF v0.1](https://github.com/GoogleCloudPlatform/knowledge-catalog) conventions so agents can discover and traverse the corpus. OKF-compliant frontmatter and link rewriting are always on — there is no toggle.

**Always on:**

- `index.md` directory listings (see file structure above) are generated at the export root and in every post-type and taxonomy directory, and regenerated automatically when files change. During a bulk generation job they are rebuilt once, after the last batch, rather than at the end of every background tick. The root index declares `okf_version: "0.1"`.
- Frontmatter gains `timestamp` (mirrors `modified`) and `tags` — a flat, deduplicated list of term names across **all** taxonomies. `tags` replaces the previous post_tag-only value; per-taxonomy keys (`categories`, custom slugs) are unchanged. New `markdown_for_agents_flat_tags` filter.
- Internal links in post bodies, Topics sections and taxonomy archive listings are rewritten to the target's canonical URL with `?output_format=md` (e.g. `https://site/other-slug/?output_format=md`). Root-relative links (`/other-slug/`) and links to a post's former slug are resolved too. These URLs are served by the plugin with `Content-Type: text/markdown` and recorded in the statistics, and fall back to the HTML page if the plugin is deactivated. Links do not point at the static `.md` files in uploads because their Content-Type depends on the web server: nginx hosts without a `.md` MIME mapping (including WordPress.com/wpcloud) serve them as `application/octet-stream`, and Apache honours the export directory's `.htaccess`, which denies direct access (`Require all denied`, with `Deny from all` for Apache 2.2).
- Pagination links (`?paged=2`, `?query-1-page=2`, `/page/2/`) stay HTML, because only the first page of a listing is exported. Content is rendered as if requested at the post's own permalink, so pagination built during an editor save no longer points into `wp-admin`.
- Exports written before 1.7.3 still contain upload-URL links until regenerated (`wp markdown-agents generate`). The bundle relativises both forms.

**Limitations:**

- Links inside fenced code blocks are rewritten like any other link.
- A post relocated via the legacy `markdown_for_agents_export_path` filter is not seen by the link resolver, manifests or index listings, so they point at the default path (OKF §5.3 tolerates broken links). Use `markdown_for_agents_post_relative_path` instead, which all of them honour.
- A post or term slugged `index` keeps its existing export file — the directory listing for that location is skipped, and such a corpus cannot be fully OKF §9-conformant (reserved filenames, §3.1). Posts slugged `log` similarly shadow the reserved `log.md` name.
- Each followed link is a PHP request, where a static file was not. Responses are `private, no-store` by default; see `markdown_for_agents_cache_headers` to let a cache that keys on the query string store them.
- The `index.md` directory listings have no page URL, so their links stay relative file paths and depend on the web server's Content-Type for `.md`.
- Rewritten links are domain-absolute; a corpus copied to another domain needs regeneration. The `.zip` bundle (below) rewrites links to relative form instead, so an extracted bundle is traversable offline regardless of domain.

### Bundle (.zip)

**Behind the "Build downloadable bundle" toggle (off by default; no other toggle required):** the plugin packages the entire export tree into a single zip archive (deflated entries) at `wp-content/uploads/{site-name}-okf.zip`, where `{site-name}` is the site's title (`sanitize_file_name(get_bloginfo('name'))`), falling back to `{export_dir}` if the site name sanitizes to an empty string. Every bundle rebuild also (re)generates `manifest.json` and, on the settings page, displays the ARD discovery catalog panel described below — both are automatic whenever this toggle is on.

- **Contents:** everything under the export tree except `changes.json` (a sync delta, not content) — all `.md` files (posts, taxonomy archives, indexes) and `manifest.json`.
- **Links:** internal links inside bundled `.md` files are rewritten from `?output_format=md` page URLs (matched to files through each file's frontmatter `permalink`, so relocated posts map correctly) and pre-1.7.3 absolute upload URLs to paths relative to each linking file (OKF §5.2, e.g. `](../post/other-slug.md)`), so the extracted bundle can be traversed offline without knowing the source domain. Relative form is used rather than root-absolute (`](/post/…)`) because many consumers treat a leading `/` as an external link and drop it.
- **Location and stability:** the archive is built at a temporary path and atomically renamed into place, so the public URL is always stable and a concurrent download never sees a partial file.
- **Rebuild policy:** the bundle is rebuilt as the final background stage of a bulk generation job (the admin "Generate everything" button), or synchronously at the end of `wp markdown-agents generate` / `generate-taxonomies` on the command line. A single post save instead marks the bundle stale and schedules a debounced WP-Cron event five minutes out, collapsing a burst of edits into one rebuild. That delay assumes the default WP-Cron behaviour of firing on the next page load; on sites with `DISABLE_WP_CRON` set, the rebuild instead fires on the next system-cron hit to `wp-cron.php`. You can also force a rebuild with `wp markdown-agents bundle`.
- **Statistics caveat:** bundle downloads are served directly by the web server as a static file and never touch PHP, so they do not appear in the plugin's access statistics.

### ARD discovery (/.well-known/ai-catalog.json)

**Automatic whenever the "Build downloadable bundle" toggle is on** — there is no separate ARD toggle.

The plugin *generates* an [ARD](https://github.com/agent-readable/agent-readable-directory) catalog document (`ai-catalog.json`) and displays it as read-only JSON on the settings page, but it never serves it itself: no routes or rewrite rules are registered for `/.well-known/`. To publish it, copy the JSON into a `/.well-known/ai-catalog.json` file at your web root yourself (or symlink to a file you manage). The catalog content is deliberately stable across bundle rebuilds — it omits the ARD-optional `updatedAt` and `version` fields — so a one-time copy stays valid; you don't need to re-copy it after every rebuild.

The catalog entry's `type` and `mediaType` use `application/okf-bundle+zip`, a de-facto media type value (registration is pending upstream, tracked in [knowledge-catalog#111](https://github.com/GoogleCloudPlatform/knowledge-catalog/issues/111)).

---

## WP-CLI

```bash
# Generate all post files
wp markdown-agents generate

# Generate incrementally (skips unchanged)
wp markdown-agents generate --incremental

# Generate with manifest + changes.json
wp markdown-agents generate --with-manifest

# Generate a single post type
wp markdown-agents generate --post-type=post

# Pause half a second after each post, to spread the load on a busy server
wp markdown-agents generate --sleep=0.5

# Start again from the first post instead of resuming an interrupted run
wp markdown-agents generate --force

# Log every post's generation time
wp markdown-agents generate --debug=markdown-agents

# Dry run
wp markdown-agents generate --dry-run
```

A full `generate` shows a progress bar with the number of posts in each post type, and ends each type with its average time per post and its five slowest post IDs. If a post fails, its ID and the error are shown and the run carries on. The run saves its position every 10 posts: if it is stopped, running the same command again within a day, with the same plugin version, carries on from there (`--force` starts again). A finished post type clears its "regenerate" notice in wp-admin, as the background job does.

```bash

# Generate taxonomy archives
wp markdown-agents generate-taxonomies

# Generate taxonomy archives for one taxonomy
wp markdown-agents generate-taxonomies --taxonomy=category

# Dry run taxonomy generation
wp markdown-agents generate-taxonomies --dry-run

# Rebuild all index.md directory listings
wp markdown-agents generate-indexes

# Preview which indexes would be written
wp markdown-agents generate-indexes --dry-run

# Show status
wp markdown-agents status

# Delete all generated files
wp markdown-agents delete --all --yes

# Build the OKF bundle (.zip) — requires the bundle toggle enabled
wp markdown-agents bundle

# Only rebuild the bundle if it is stale
wp markdown-agents bundle --if-stale
```

---

## Filters

| Filter | Signature | Description |
|---|---|---|
| `markdown_for_agents_serve_enabled` | `(bool $enabled, WP_Post $post)` | Enable/disable serving for a specific post |
| `markdown_for_agents_is_eligible` | `(bool $eligible, WP_Post $post)` | Return false to stop an otherwise eligible post being exported. Only runs for published, non-password-protected, non-excluded posts of an enabled type, so it can narrow the export but not widen it. Files already written are not removed: regenerate after changing it |
| `markdown_for_agents_post_relative_path` | `(string $path, WP_Post $post)` | Change a post's export path, relative to the export base (default `{post-type}/{slug}.md`, or `{post-type}/{parent-slug}/{slug}.md` for child pages). Honoured by generation, serving, manifests, index listings and link rewriting. The result must stay inside `{post-type}/` and end in `.md`, otherwise the default is used. See [Multilingual sites](#multilingual-sites) |
| `markdown_for_agents_export_path` | `(string $path, WP_Post $post)` | Legacy: change a post's absolute export path. Only generation and serving honour it; prefer `markdown_for_agents_post_relative_path` |
| `markdown_for_agents_serve_post_types` | `(array $types)` | Modify the list of serveable post types |
| `markdown_for_agents_serve_taxonomies` | `(bool $enabled)` | Enable/disable serving for taxonomy archives |
| `markdown_for_agents_frontmatter` | `(array $fm, WP_Post $post)` | Modify frontmatter before serialisation |
| `markdown_for_agents_taxonomy_frontmatter` | `(array $fm, WP_Term $term)` | Modify taxonomy archive frontmatter |
| `markdown_for_agents_pre_convert` | `(string $html, WP_Post $post)` | Filter HTML before Markdown conversion |
| `markdown_for_agents_post_convert` | `(string $markdown, WP_Post $post)` | Filter Markdown after conversion |
| `markdown_for_agents_content_signal` | `(string $signal)` | Modify the `Content-Signal` header value |
| `markdown_for_agents_canonical_url` | `(string $url, WP_Post\|WP_Term $item)` | Change the page URL sent as `Link: <…>; rel="canonical"` with Markdown served through WordPress, or return `''` to omit it |
| `markdown_for_agents_cache_headers` | `(array $headers, string $filepath, string $access_method)` | Override the cache-related headers on the Markdown response; `$access_method` is `query-param`, `accept-header` or `ua` |
| `markdown_for_agents_html_headers` | `(array $headers, string $url)` | Modify or omit the `Link` and `Vary: Accept` headers added to HTML responses that have a Markdown alternate |
| `markdown_for_agents_flat_tags` | `(array $tags, WP_Post $post)` | Modify the flat cross-taxonomy tags list |
| `markdown_for_agents_index_content` | `(string $content, string $relative_path)` | Modify an `index.md` body before it is written |
| `markdown_for_agents_ai_catalog` | `(array $catalog)` | Modify the ARD catalog document before display |
| `markdown_for_agents_converter_options` | `(array $options)` | Override the HTML→Markdown converter options |
| `markdown_for_agents_autoembed` | `(bool $autoembed, WP_Post $post)` | Whether core's oEmbed auto-discovery (`WP_Embed::autoembed`) runs while a post is rendered for export. Default false: an embed URL on its own line (including block-editor embeds) stays a plain URL in the Markdown instead of costing an HTTP request and turning into an `<iframe>` that converts to nothing. Return true where embeds carry text worth exporting, such as tweet or post embeds. Explicit `[embed]` shortcodes and other `the_content` filters are unaffected |
| `markdown_for_agents_agent_categories` | `(array $map)` | Modify the intent-category → UA-substring map used to classify agents in stats |
| `markdown_for_agents_agent_operators` | `(array $map)` | Modify the operator map used for the stats operator cards. Shape: `[ 'key' => [ 'label' => 'Name', 'agents' => [ 'UA-substring', … ] ] ]`, matched case-insensitively against stored agent labels, first match wins. Labels without a reviewed entry are reported as Unattributed. Treat it as append-only: removing an entry moves that agent's history to Unattributed |
| `markdown_for_agents_tick_budget` | `(int $seconds, string $context)` | Wall-clock seconds one bulk-generation background tick may spend; checked only between batches, never mid-batch, so a single very slow item can still overrun it. `$context` is `cron` for a normal scheduled tick or `nudge` for the short inline catch-up run triggered from an admin request. Defaults to 30s (or 60% of `max_execution_time` when that is lower) for `cron`, 5s for `nudge` |
| `markdown_for_agents_tick_interval` | `(int $seconds)` | Pause between bulk-generation background ticks. Each tick works for up to its budget (see `markdown_for_agents_tick_budget`), then the next starts after this pause. Raise it if a running job slows a small server down, e.g. budget 10 and interval 20 keeps the job busy for about a third of the time. Default 1, capped at 300 |

### Multilingual sites

The plugin does not detect multilingual plugins. On sites where translations share a slug (WPML and Polylang both allow `/de/same-page/` and `/en/same-page/`), every translation maps to the same file and the last one generated wins. Give each translation its own file with `markdown_for_agents_post_relative_path`. The default language keeps its existing path, so nothing moves for it.

WPML:

```php
add_filter( 'markdown_for_agents_post_relative_path', function ( string $path, WP_Post $post ): string {
	$details = apply_filters( 'wpml_post_language_details', null, $post->ID );
	$lang    = is_array( $details ) ? (string) ( $details['language_code'] ?? '' ) : '';

	if ( '' === $lang || apply_filters( 'wpml_default_language', null ) === $lang ) {
		return $path;
	}

	return substr( $path, 0, -3 ) . '.' . sanitize_file_name( $lang ) . '.md'; // page/same-page.de.md
}, 10, 2 );
```

Polylang: the same, with `$lang = (string) pll_get_post_language( $post->ID );` and `pll_default_language()` for the default.

To export only the default language, add a `markdown_for_agents_is_eligible` filter that returns false for other languages. Agents requesting a translation then get the HTML page. Keep the path filter as well: without it a translation still shares the default language's path, so trashing or renaming the translation deletes the default language's file.

Run a full regeneration after adding either filter.

---

## Actions

| Action | Description |
|---|---|
| `markdown_for_agents_file_generated` | Fired after a `.md` file is written |
| `markdown_for_agents_file_deleted` | Fired after a `.md` file is deleted |
| `markdown_for_agents_taxonomy_file_generated` | Fired after a taxonomy archive `.md` file is written |
| `markdown_for_agents_taxonomy_file_deleted` | Fired after a taxonomy archive `.md` file is deleted |
| `markdown_for_agents_unresolved_link` | `(string $url, string $reason)` — fired when a same-host link in post content could not be mapped to an exported document, so it stays an HTML permalink. `$reason` is `not_found` or `ineligible`. Root-relative links are reported in absolute form. Hook to audit export coverage |
| `markdown_for_agents_stats_sections` | `(array $range)` — fired on the Agents → Stats screen after the summary tables and before the daily records, so a companion plugin can add its own sections for the same dates. `$range` is `['start' => ?string, 'end' => ?string, 'label' => string]`: `Y-m-d` dates in UTC, `null` for an open bound (both `null` for All time), and the range as the screen shows it. The page, agent, operator and access method filters are not passed. Output is printed as-is, so escape it. Only users with `manage_options` see the screen |

---

## Development

```bash
composer install
composer test          # run PHPUnit
composer phpcs         # run WordPress Coding Standards
```

Tests use PHPUnit 9.6 with namespace-scoped function mocks (no extensions required). Composer resolves development dependencies for PHP 8.1 (`config.platform` in `composer.json`), so the suite runs on any PHP version the plugin supports.

---

## Licence

GPL-3.0-or-later. See [LICENSE](LICENSE) for details.

### Custom frontmatter key collisions

Dotted frontmatter paths normally use their final segment as the YAML key:
`clause_fields.clause_summary` becomes `clause_summary`. If configured paths
share a final segment, each dotted path uses its full path instead, for example
`group1.label` and `group2.label`. Dotted paths that conflict with automatic
metadata such as `title` or `tags` also retain their full paths. These are literal
YAML keys containing dots, not nested YAML objects. This applies at any depth.
Keys are chosen from the configuration, including fields empty on a given post,
so posts with the same configuration use the same keys. Distinct, non-conflicting
short keys and explicit plain field names retain their existing behaviour.
If a full path itself matches an automatic key, it is prefixed with `custom.`
until unused. Regenerate exports after upgrading; consumers of previously
colliding keys should use the full-path keys.
