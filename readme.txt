=== SBG AI Layer ===
Contributors: tdainat01
Tags: ai, seo, schema, llm, discovery
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.1.12
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

SBG AI Layer adds AI discovery endpoints and machine-readable structured outputs to help modern crawlers understand your WordPress site.

== Description ==

SBG AI Layer gives your WordPress site a lightweight AI discovery layer using machine-readable endpoints and structured outputs.

The free version focuses on foundational discovery and indexing support so AI systems, search tools, and language models can better interpret your site.

Features include:

- AI discovery endpoint
- LLM index output
- llms.txt support
- AI sitemap output
- Entities output
- Knowledge graph output
- Lightweight admin interface

The plugin works on its own and does not require an external service in the free version.

SBG AI Layer Pro is available separately for sites that need advanced AI enrichment, remote analysis, automation, and expanded optimization features.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/sbg-ai-layer` directory, or install the plugin through the WordPress plugin repository.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Visit Settings > SBG AI Layer.
4. Review the generated endpoint URLs and save permalinks once if needed.

== Frequently Asked Questions ==

= Does the free version require an external service? =

No. The free version works independently and provides the core discovery endpoints and structured outputs locally.

= What does Pro add? =

The Pro version adds advanced AI enrichment, remote analysis, expanded artifact generation, and automation features.

= Will this slow down my site? =

The free version is designed to stay lightweight and avoids heavy remote processing.

== Screenshots ==

1. Admin settings page
2. AI discovery endpoint
3. Structured output examples

== Changelog ==
= 2.1.12 =
* Restore cache rebuilding on legacy MyISAM options tables using verified conditional publication while retaining InnoDB transaction protection.
* Improve rebuild error logging and administrator guidance.
* Preserve existing caches when candidate preparation or publication is rejected.

= 2.1.11 =
* Keep expensive cache rebuilds out of public discovery requests and return a temporary unavailable response when the cache is missing.
* Handle scheduled cache rebuild errors gracefully and retry without interrupting other WordPress scheduled tasks.
* Exclude password-protected posts from public discovery indexes and sitemaps.
* Handle unexpected filter values safely to prevent type errors.
* Serve knowledge graph output with the correct JSON-LD content type.
* Expand regression tests for endpoint reliability, protected content, and scheduled rebuilds.

= 2.1.10 =
* Fix a fatal error during WordPress rewrite-rule option loading when the stored value is not an array.
* Preserve existing sitemap rewrite priority and native sitemap routing.

= 2.1.9 =
* Automatically schedule a cache rebuild after installation or unattended plugin updates when the cached plugin version is outdated.
* Serve AI sitemaps through cached WordPress endpoints without writing physical sitemap files.
* Fix sitemap rewrite precedence when WordPress or SEO plugins register competing sitemap routes.
* Improve sitemap cache integrity, rebuild locking, and failure responses to prevent empty or malformed sitemap publication.
* Add regression coverage for dynamic-only delivery, cache failures, and concurrent rebuilds.

= 2.1.8 =
* Rebuild the AI sitemap cache when its cached XML is missing or empty, preventing empty sitemap responses from partially populated caches.
* Add a regression test for AI sitemap endpoint cache recovery.

= 2.1.7 =
* Detect and verify the active XML sitemap before including its address in llms.txt.
* Fall back to the native WordPress sitemap when an SEO plugin sitemap is unavailable.
* Omit invalid sitemap references while preserving the SBG AI sitemap and discovery endpoints.

= 2.1.6 =
* Removed Divi shortcode markup from cached public content excerpts while preserving readable enclosed text.
* Preserved ordinary non-Divi content and unrecognized bracketed prose during excerpt normalization.

= 2.1.5 =
* Improved activation reliability on larger sites by deferring cache rebuild work until after activation completes.
* Reduced memory usage during AI layer cache builds by querying post and page IDs in small batches instead of loading all matching content at once.
* Preserved existing endpoint behavior, admin settings, rewrite rules, cache output, and Pro extension hooks.

= 2.1.4 =
* Fixed admin endpoints table rendering issue causing malformed markup
* Improved upgrade-to-Pro notice messaging for clarity and compliance
* Refined Upgrade to Pro admin panel copy and positioning
* Ensured consistent Pro detection behavior for notice and panel visibility
* Aligned readme copy with in-plugin upgrade funnel messaging
* Minor admin UI polish and wording improvements

= 2.1.3 =
* Refined Free admin experience
* Added and polished Pro upgrade funnel
* Improved marketplace-facing copy

= 2.0.4 =
* Initial stable release
