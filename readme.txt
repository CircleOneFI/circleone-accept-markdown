=== CircleOne Accept Markdown ===
Contributors: teemujonkkari
Tags: markdown, ai, llm, content negotiation, api
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.9.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Serves a public post as Markdown when the request's Accept header prefers text/markdown. Everything else gets the normal HTML page.

== Description ==

CircleOne Accept Markdown is built for AI agents, LLM tooling and scripts that want a post's content without parsing a theme's HTML.

    $ curl -H 'Accept: text/markdown' https://example.com/hello-world/
    # Hello world!

    Welcome to WordPress. This is your first post.

It is deliberately small: one PHP file, no settings, no tables, no new URLs and no admin screens.

The plugin is distributed on GitHub, not in the WordPress.org plugin directory. Updates still arrive through the normal WordPress updater: the plugin checks the latest GitHub release twice a day and offers it on the Plugins screen.

**What gets served**

A post is served as Markdown only when all of these hold:

* The request is a front-end GET or HEAD for a single post, page or opted-in custom post type. Admin, REST, AJAX, cron, XML-RPC, feeds, previews, embeds and trackbacks are left alone, and so is any response whose status another plugin already changed.
* The post is published, on a publicly viewable post type, and has no password. Drafts, pending, scheduled, private and password-protected posts are never served, even to signed-in users.
* The `Accept` header prefers `text/markdown` over `text/html` (q-values per RFC 9110; a tie goes to Markdown when `text/markdown` is named exactly). A browser header, `*/*`, no header or `application/json` all get HTML. The plugin never answers 406.

**Rendering**

The content comes from the same `the_content` chain, in the main loop, that a signed-out visitor's HTML page uses, so content gates from membership and paywall plugins apply to the Markdown as well. After that the plugin only removes things: script, style, iframe, form, svg and similar elements with everything inside them, then a pass through the WordPress post kses rules, then conversion to Markdown. WordPress comments are never queried or rendered.

Output is `# <title>`, a blank line, then the body.

**Security model**

The guiding rule: the Markdown never exposes anything the public HTML page does not already expose.

* Rendering happens as a signed-out visitor, so dynamic blocks never list private posts.
* The handler runs last on `template_redirect`, so login walls and maintenance modes from other plugins run first.
* Markdown responses carry `X-Content-Type-Options: nosniff`, a restrictive `Content-Security-Policy` and `X-Robots-Tag: noindex`. Every front-end response carries `Vary: Accept`, so the HTTP cache keeps the two representations apart and caches Markdown like it caches HTML.

**For developers**

Posts and pages are served straight away. Custom post types opt in with the post type support feature `accept-markdown`:

    register_post_type('book', [
        'public' => true,
        'supports' => ['title', 'editor', 'accept-markdown'],
    ]);

Opt any type out, including posts and pages:

    add_action('init', fn () => remove_post_type_support('page', 'accept-markdown'));

Two filters: `accept_markdown/allowed` decides per post (it cannot bypass the hard checks) and `accept_markdown/output` changes the final Markdown string.

Full documentation, the specification and the test suite are on [GitHub](https://github.com/CircleOneFI/circleone-accept-markdown).

== Installation ==

1. Download `circleone-accept-markdown.zip` from the latest GitHub release and upload it under Plugins > Add Plugin > Upload Plugin.
2. Activate the plugin. There is nothing to configure.
3. Check it works:

    curl -s -D - -H 'Accept: text/markdown' https://example.com/any-published-post/

The response should have `Content-Type: text/markdown` and start with `# ` and the post title.

Updates appear on the Plugins screen like any other plugin's, fetched from GitHub releases.

== Frequently Asked Questions ==

= Where do updates come from? =

From [GitHub releases](https://github.com/CircleOneFI/circleone-accept-markdown/releases), not WordPress.org. The plugin header's `Update URI` tells WordPress to ask the plugin instead of the directory, and the plugin fetches the latest release from the GitHub API, cached for 12 hours (one hour after a failed call). Only a release zip from this repository is ever offered.

= Does this change my site for normal visitors? =

No. Browsers send an `Accept` header that prefers HTML, so they get the usual page. The only change to normal responses is the `Vary: Accept` header.

= Can it leak private, draft or password-protected content? =

No. Only published posts on publicly viewable post types without a password are served, and the checks run before any filter or post type support is consulted. Rendering happens as a signed-out visitor and goes through the same `the_content` chain as the public page, so membership plugins' restrictions apply too.

= Why does my share-buttons plugin's text appear in the Markdown? =

Because the plugin renders through the real `the_content` chain, the same one that lets membership plugins restrict content. Everything it adds already appears on the public page. Trim it with the `accept_markdown/output` filter.

= Will my cache serve Markdown to browsers? =

Not with a standards-compliant HTTP cache: every response carries `Vary: Accept`, so the cache stores Markdown and HTML separately and serves each to the clients that asked for it. Seravo's Nginx cache does this without configuration. WordPress page-cache plugins key on the URL alone, so the plugin defines `DONOTCACHEPAGE` to keep Markdown out of them. The plugin supports only caches that honour `Vary`. A CDN or proxy that stores HTML and ignores it (Cloudflare with a cache-everything rule, for example) will serve Markdown to visitors; configure it to bypass or key on `Accept`, or do not use the plugin behind it.

= Is there a `.md` URL or a query parameter? =

No. The only trigger is the `Accept` header. There are no new URLs or rewrite rules.

== Changelog ==

= 0.9.1 =
* An update is offered with a "circleone-signed:" address that only this plugin's own signature check can download. If the plugin is not loaded when the update is installed (deactivated, not network active on a site of a network, wp --skip-plugins), the update fails instead of being installed unchecked.

= 0.9.0 =
* Updates are installed only when their zip carries the maintainer's signature for that release, checked over the downloaded file before WordPress installs it. A release without a signature is not offered, and the zip of an older release attached to a newer one is refused.

= 0.8.1 =
* WordPress's Updates page and the "View details" window now show which WordPress and PHP the plugin requires and which WordPress it is tested with.

= 0.8.0 =
* Markdown responses carry a `Content-Language` header with the same language tag as the HTML page's `lang` attribute, for example `fi` or `en-US`.

= 0.7.3 =
* Security: Markdown link syntax written as text in a post title, directly inside a div or in a figure is now escaped, so an Author can no longer put a live link, a javascript: one included, into the Markdown.
* Security: removing scripts, styles and other non-content elements stops after 32 nesting levels and removes the rest, so a deeply nested post can no longer make each Markdown request slow.

= 0.7.2 =
* Finnish translation of the plugin's name and description. A user whose language is Finnish sees "CircleOne Markdown-vastaukset" and a Finnish description in the plugin list. Others see the English ones.

= 0.7.1 =
* The plugin is now called CircleOne Accept Markdown and its description is in English, like the rest of its documentation. Version 0.7.0 was CircleOne Markdown-vastaukset. Nothing else changes: the folder, the main file and the filters keep their names.

= 0.7.0 =
* Renamed to CircleOne Markdown-vastaukset. The plugin folder and main file are now circleone-accept-markdown and the repository is CircleOneFI/circleone-accept-markdown, so a site that has 0.6.0 or older installs this version as a new plugin: deactivate the old plugin, install and activate this one, then delete the old one. The filters `accept_markdown/allowed` and `accept_markdown/output` and the post type support feature `accept-markdown` keep their names.
* License changed from MIT to GPL-2.0-or-later. Versions up to 0.6.0 stay under MIT.
* Security: the bundled converter league/html-to-markdown is updated from 5.1.4 to 5.2.6. Versions up to 5.2.2 could take quadratic time on certain inputs, which let a crafted post cost noticeable CPU.
* Requires WordPress 7.2.
* The release zip is now named circleone-accept-markdown.zip, without the version number.

= 0.6.0 =
* An exact `text/markdown` entry now wins a q-value tie with `text/html`, so `Accept: text/markdown, text/html` (with or without `*/*`), the header common agents send, gets Markdown. `*/*`, `text/*` and browser headers still get HTML, because only an exact `text/markdown` entry counts.
* The Accept header is unslashed and sanitized before parsing, and the code follows the WordPress coding standards (PHPCS with WPCS).

= 0.5.0 =
* Removed the accept_markdown/cacheable filter and the no-store opt-out. The plugin supports only HTTP caches that honour Vary, Seravo's Nginx among them; a cache that ignores Vary usually ignores Cache-Control too, so the opt-out could not promise anything. Sites that added the filter can remove it.

= 0.4.1 =
* Security: a draft sharing a published post's slug, with an earlier date, could replace the published post's Markdown body (reported by an external audit). The singular query must now hold exactly the eligible post, otherwise the URL gets the HTML page and no Markdown alternate link, and only the eligible post's ID is ever converted.
* Non-content elements (script, style, iframe, svg and the like) are removed in linear time; many unclosed openers no longer make rendering slow.
* Stray output printed while rendering is discarded, and all headers are decided before any is sent. Responses whose status another plugin already changed, and trackback URLs, are left alone.
* The updater tolerates malformed release metadata and retries a failed check after one hour instead of twelve.
* Documentation: one cache policy, the cacheable opt-out as an installation step for caches that ignore Vary, and the limits of template-layer gates.

= 0.4.0 =
* Eligible posts advertise the Markdown representation with a Link header and a <link rel="alternate"> tag in the head, so agents can discover it from a HEAD request or the page.
* Security: the main query is run again signed out before rendering, so membership gates that decide at query time see the same signed-out visitor as the content filters.
* The HTTP test suite runs in CI against a disposable WordPress in Docker on PHP 8.4 and 8.5.

= 0.3.1 =
* Adjacent links with nothing between them (phone, email, "read more" in layout cards) are separated by a space.

= 0.3.0 =
* Markdown responses are cached by the HTTP cache in front of the site like the HTML page, keyed by Vary: Accept. Verified on Seravo.
* New filter accept_markdown/cacheable: return false behind a cache that ignores Vary to send no-store instead.

= 0.2.1 =
* Author and plugin URI in the plugin header, so the Plugins screen shows them.

= 0.2.0 =
* Updates arrive through the WordPress updater from GitHub releases (Update URI header), with a working "View details" window.
* Security: the Markdown handler runs last on template_redirect, so login walls and maintenance modes from other plugins run first.
* Security: content is rendered through the real the_content chain in the main loop, so membership and paywall restrictions apply to the Markdown. Shortcodes and third-party content filters now run as on the page.
* License changed to MIT.
* Added readme.txt.

= 0.1.0 =
* Initial release.
