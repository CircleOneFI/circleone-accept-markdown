<?php

/**
 * Plugin Name:       CircleOne Accept Markdown
 * Plugin URI:        https://github.com/CircleOneFI/circleone-accept-markdown
 * Description:       Serves a public post or page as Markdown when the request's Accept header prefers text/markdown. For AI agents and language models.
 * Version:           0.9.0
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Author:            CircleOne
 * Author URI:        https://circleone.fi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       circleone-accept-markdown
 * Domain Path:       /languages
 * Update URI:        https://github.com/CircleOneFI/circleone-accept-markdown
 *
 * Copyright (C) 2026 CircleOne / Teemu Jönkkäri
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

declare(strict_types=1);

namespace AcceptMarkdown;

use AcceptMarkdown\Vendor\League\HTMLToMarkdown\Converter\TableConverter;
use AcceptMarkdown\Vendor\League\HTMLToMarkdown\Converter\TextConverter;
use AcceptMarkdown\Vendor\League\HTMLToMarkdown\Element;
use AcceptMarkdown\Vendor\League\HTMLToMarkdown\ElementInterface;
use AcceptMarkdown\Vendor\League\HTMLToMarkdown\HtmlConverter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/vendor_prefixed/vendor/autoload.php';

const NON_CONTENT = 'script|style|iframe|noscript|template|form|object|embed|svg';
const MAX_NESTING = 32;
const REPO        = 'CircleOneFI/circleone-accept-markdown';
const SLUG        = 'circleone-accept-markdown';
// Public keys whose signature a release zip needs, as OpenSSH writes them. To change the key, release a version that
// trusts both keys, signed with the old one, before signing with the new one only.
const RELEASE_KEYS = array(
	'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAJdvS8vndm+1nOfeRjEmQUPFGXb5//9VUZcnss4vGji',
);
// The namespace of a release signature (ssh-keygen -Y sign -n) is this and the tag, "circleone-accept-markdown-release-
// v0.9.0". The slug is in it because the CircleOne plugins share a key, so a signature for another plugin, for another
// release (an older zip under a newer tag) or for anything else is refused.
const SIGNATURE_NAMESPACE = SLUG . '-release';
// An offered package is "circleone-signed:<zip URL>", and only verifyDownload() fetches it. Where this plugin is not
// loaded when the update is installed (deactivated after the check, a site of a network where it is not network
// active, wp --skip-plugins), WordPress's download_url() refuses the address, so the update fails instead of being
// installed unchecked. The prefix is the same in every CircleOne plugin.
const SIGNED_PACKAGE = 'circleone-signed:';
// The Markdown characters the converter escapes in text: backslash, emphasis and link brackets.
const MARKDOWN_SPECIAL = '/[\\\\*_\[\]]/';

/**
 * Specificity (2 exact, 1 type/*, 0 *\/*, -1 no match) and q-value of the most specific Accept entry matching
 * $type, per RFC 9110.
 *
 * @param list<string> $entries lowercased Accept entries
 * @return array{int, float}
 */
function quality( array $entries, string $type ): array {
	$major      = strstr( $type, '/', true );
	[$best, $q] = array( -1, 0.0 );

	foreach ( $entries as $entry ) {
		$params      = array_map( trim( ... ), explode( ';', $entry ) );
		$specificity = match ( array_shift( $params ) ) {
			$type => 2,
			"$major/*" => 1,
			'*/*' => 0,
			default => -1,
		};
		$qParam = array_find( $params, fn ( string $param ): bool => preg_match( '/^q\s*=/', $param ) === 1 );
		$entryQ = $qParam === null ? 1.0 : max( 0.0, min( 1.0, (float) trim( substr( $qParam, strpos( $qParam, '=' ) + 1 ) ) ) );

		if ( $specificity > $best || ( $specificity === $best && $best >= 0 && $entryQ > $q ) ) {
			[$best, $q] = array( $specificity, $entryQ );
		}
	}

	return array( $best, $q );
}

function wantsMarkdown(): bool {
	// WordPress adds slashes to $_SERVER too (wp_magic_quotes()).
	$accept  = strtolower( sanitize_text_field( wp_unslash( (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' ) ) ) );
	$entries = explode( ',', $accept );
	if ( $accept === '' || strlen( $accept ) > 4096 || count( $entries ) > 32 ) {
		return false;
	}
	[$specificity, $markdown] = quality( $entries, 'text/markdown' );
	[, $html]                 = quality( $entries, 'text/html' );

	// Naming text/markdown is itself the preference (agents send `text/markdown, text/html`; browsers never name it),
	// so an exact match wins a tie. A wildcard does not, or `*/*` alone would get Markdown.
	return $markdown > 0 && ( $markdown > $html || ( $specificity === 2 && $markdown === $html ) );
}

/**
 * The queried post if it is public and allowed, else null. The hard checks run before support and the filter. The main
 * query must hold exactly one post: core checks the status of the first post only and a draft may share a published
 * post's slug, so a URL with a second post gets neither Markdown nor the alternate link until the collision is gone.
 */
function eligiblePost(): ?WP_Post {
	if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true )
		|| is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_is_serving_rest_request() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
		|| is_feed() || is_preview() || is_embed() || is_trackback() || ! is_singular() || $GLOBALS['wp_query']->post_count !== 1
		|| http_response_code() !== 200 ) {
		return null;
	}

	$post = get_queried_object();
	if ( ! $post instanceof WP_Post || $post->post_status !== 'publish' || ! is_post_type_viewable( $post->post_type ) || $post->post_password !== '' ) {
		return null;
	}

	return apply_filters( 'accept_markdown/allowed', post_type_supports( $post->post_type, 'accept-markdown' ), $post ) ? $post : null;
}

/**
 * The content through the real the_content chain in the main loop, exactly as the signed-out HTML page gets it, so
 * every access gate a plugin hooks on the query or the_content applies, inside nested blocks too. Only the eligible
 * post is converted, whatever else the loop holds. Only comments are switched off: comment blocks render empty and
 * comment queries return nothing. Both are restored and the loop is rewound afterwards, so the HTML fallback is
 * unaffected.
 */
function renderContent( WP_Post $post ): string {
	global $wp_query;
	$noComments = fn ( mixed $result, \WP_Comment_Query $query ): array|int => $query->query_vars['count'] ? 0 : array();
	add_filter( 'comments_pre_query', $noComments, PHP_INT_MAX, 2 );

	$commentBlocks = array_filter( \WP_Block_Type_Registry::get_instance()->get_all_registered(), fn ( \WP_Block_Type $type ): bool => str_contains( $type->name, 'comment' ) );
	$callbacks     = array_map( fn ( \WP_Block_Type $type ): mixed => $type->render_callback, $commentBlocks );
	array_walk( $commentBlocks, fn ( \WP_Block_Type $type ) => $type->render_callback = '__return_empty_string' );

	try {
		$html = '';
		while ( have_posts() ) {
			the_post();
			if ( get_the_ID() === $post->ID ) {
				$html = apply_filters( 'the_content', get_the_content() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied on purpose
			}
		}

		return $html;
	} finally {
		remove_filter( 'comments_pre_query', $noComments, PHP_INT_MAX );
		array_walk( $commentBlocks, fn ( \WP_Block_Type $type, string $name ) => $type->render_callback = $callbacks[ $name ] );
		$wp_query->rewind_posts();
		$wp_query->in_the_loop = false;
		wp_reset_postdata();
	}
}

function render( WP_Post $post ): string {
	$html = renderContent( $post );

	// Remove non-content elements with everything inside them: closed ones innermost first (one pass per nesting
	// level), then everything from the first unclosed opener to the end in a single pass, so malformed markup fails
	// closed without a pass per opener. This runs before kses because kses deletes disallowed tags but keeps the text
	// between them. Each pass reads the whole document, so nesting deeper than MAX_NESTING is not unwrapped level by
	// level: the single pass removes everything from its outermost opener to the end, which fails closed too.
	$passes = 0;
	do {
		$html = preg_replace( '#<(' . NON_CONTENT . ')\b[^>]*>(?:(?!<\1\b).)*?</\1\s*>#is', '', $html, -1, $count );
	} while ( $count > 0 && ++$passes < MAX_NESTING );
	$html = preg_replace( '#<(?:' . NON_CONTENT . ')\b.*$#is', '', $html );
	$html = wp_kses_post( $html );

	// Flatten <pre> so syntax-highlighter markup doesn't leak into the code fence.
	$html = preg_replace_callback(
		'#<pre\b[^>]*>(.*?)</pre>#is',
		fn ( array $m ): string => '<pre><code>'
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() would trim the code block's leading and trailing whitespace
		. htmlspecialchars( html_entity_decode( strip_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		. '</code></pre>',
		$html
	);

	// Adjacent links with nothing between them are kept apart by CSS on the page; give them a space here.
	$html = preg_replace( '#</a>(?=<a\b)#i', '</a> ', $html );

	// The converter has no <figure> handling, so an image would run into the next block.
	$html = preg_replace( array( '#<(/?)figure\b#i', '#<figcaption\b#i', '#</figcaption>#i' ), array( '<$1div', '<br><br><p', '</p>' ), $html );

	$converter = new HtmlConverter(
		array(
			'header_style' => 'atx',
			'strip_tags'   => true,
			'remove_nodes' => str_replace( '|', ' ', NON_CONTENT ),
			'hard_break'   => true,
		)
	);
	$converter->getEnvironment()->addConverter( new TableConverter() );
	// The converter leaves text directly inside a <div> unescaped, for when it keeps the div as HTML. With strip_tags
	// it never does, so such text would turn into Markdown, a javascript: link included. Escape it as all other text is
	// escaped, before the converter's own steps, which already handle "|", "#", "<" and backticks for it.
	$converter->getEnvironment()->addConverter(
		new class() extends TextConverter {
			public function convert( ElementInterface $element ): string {
				if ( $element instanceof Element && $element->getParent()?->getTagName() === 'div' ) {
					$node            = ( fn (): \DOMNode => $this->node )->call( $element );
					$node->nodeValue = preg_replace( MARKDOWN_SPECIAL, '\\\\$0', (string) $node->nodeValue );
				}

				return parent::convert( $element );
			}
		}
	);

	// Escaped like text in the body, so a title cannot make a link or other Markdown.
	$title = preg_replace( MARKDOWN_SPECIAL, '\\\\$0', wp_strip_all_tags( html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true ) );

	return '# ' . $title . "\n\n" . preg_replace( "/\n(?:[ \t]*\n){2,}/", "\n\n", trim( $converter->convert( $html ) ) ) . "\n";
}

add_action(
	'init',
	function (): void {
		add_post_type_support( 'post', 'accept-markdown' );
		add_post_type_support( 'page', 'accept-markdown' );
	},
	1
);

/**
 * The latest GitHub release as version, package URL and notes, cached for 12 hours; empty, and cached for one hour,
 * when the call failed or nothing usable came back.
 * Only the tag name and the notes are taken from the API: the package URL is built from the tag under this
 * repository and must be one of the release's assets, so nothing outside the repository can be offered as an update.
 * The release must also carry the maintainer's signature of the zip (<package>.sig, bin/sign-release.sh), which
 * verifyDownload() checks before WordPress installs the zip.
 *
 * @return array{version: string, package: string, notes: string}|array{}
 */
function latestRelease(): array {
	$release = get_site_transient( 'accept_markdown_release' );
	if ( is_array( $release ) ) {
		return $release;
	}

	$response = wp_remote_get(
		'https://api.github.com/repos/' . REPO . '/releases/latest',
		array(
			'timeout' => 5,
			'headers' => array( 'Accept' => 'application/vnd.github+json' ),
		)
	);
	$body     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$version  = ltrim( (string) ( $body['tag_name'] ?? '' ), 'v' );
	$package  = 'https://github.com/' . REPO . "/releases/download/v$version/" . SLUG . '.zip';
	$assets   = is_array( $body['assets'] ?? null ) ? $body['assets'] : array();
	$urls     = array_column( $assets, 'browser_download_url' );
	$release  = preg_match( '/^\d+\.\d+\.\d+\z/', $version ) === 1 && in_array( $package, $urls, true ) && in_array( $package . '.sig', $urls, true )
		? array(
			'version' => $version,
			'package' => SIGNED_PACKAGE . $package,
			'notes'   => (string) ( $body['body'] ?? '' ),
		)
		: array();
	// A failed or unusable call is retried sooner than a good one is re-checked.
	set_site_transient( 'accept_markdown_release', $release, ( $release === array() ? 1 : 12 ) * HOUR_IN_SECONDS );

	return $release;
}

/**
 * Which WordPress and PHP the plugin requires and which WordPress it is tested with, for the Updates page and the
 * "View details" window; a value that is not known is left out. These are the installed version's values: a GitHub
 * release does not carry them.
 * The "Tested up to" line of readme.txt names a release series ("7.2"), and WordPress compares it with the running
 * version as it is, so on 7.2.1 the plugin would count as untested. As on WordPress.org, a patch release of the
 * tested series is answered with the running version.
 *
 * @return array<string, string>
 */
function compatibility(): array {
	$readme  = __DIR__ . '/readme.txt';
	$tested  = is_readable( $readme ) ? get_file_data( $readme, array( 'tested' => 'Tested up to' ) )['tested'] : '';
	$running = (string) preg_replace( '/-.*$/', '', get_bloginfo( 'version' ) );
	$header  = get_file_data(
		__FILE__,
		array(
			'requires'     => 'Requires at least',
			'requires_php' => 'Requires PHP',
		)
	);

	return array_filter(
		array(
			...$header,
			'tested' => $tested !== '' && str_starts_with( $running, $tested . '.' ) ? $running : $tested,
		),
		'strlen'
	);
}

/**
 * WordPress downloads an update through the upgrader_pre_download filter first. Every site installs the zip as the
 * site and anyone who may write to the repository could make a release, so a package of this plugin, or any package
 * from this repository's releases, is installed only when it is the zip of a release of this repository and the
 * signature next to it (<package>.sig) is a trusted key's over the downloaded bytes for that release. A refused zip is
 * deleted. Other packages are left to WordPress.
 *
 * @param mixed                $reply     false, or what an earlier filter answered
 * @param array<string, mixed> $hookExtra which plugin is being updated, when WordPress knows it
 * @param list<string>         $keys      trusted public keys; only tests pass other keys than RELEASE_KEYS
 */
function verifyDownload( mixed $reply, string $package, mixed $upgrader = null, array $hookExtra = array(), array $keys = RELEASE_KEYS ): mixed {
	// The offer's prefix; a plain URL, from an offer cached by an older version, is checked the same way.
	if ( str_starts_with( $package, SIGNED_PACKAGE ) ) {
		$package = substr( $package, strlen( SIGNED_PACKAGE ) );
	}
	$releases = 'https://github.com/' . REPO . '/releases/download/';
	$ours     = ( $hookExtra['plugin'] ?? null ) === plugin_basename( __FILE__ );
	if ( $reply !== false || ( ! $ours && strncasecmp( $package, $releases, strlen( $releases ) ) !== 0 ) ) {
		return $reply;
	}

	$refused = new \WP_Error( 'accept_markdown_package_signature', __( 'The update was not installed because its signature is missing or does not match.', 'circleone-accept-markdown' ) );
	if ( preg_match( '#^' . preg_quote( $releases, '#' ) . '(v\d+\.\d+\.\d+)/' . SLUG . '\.zip\z#', $package, $match ) !== 1 ) {
		return $refused;
	}

	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$file = download_url( $package );
	if ( is_wp_error( $file ) ) {
		return $file;
	}
	$response  = wp_remote_get( $package . '.sig', array( 'timeout' => 10 ) );
	$signature = ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200 ? (string) wp_remote_retrieve_body( $response ) : '';
	if ( ! verifySignature( $file, $signature, $keys, $match[1] ) ) {
		wp_delete_file( $file );

		return $refused;
	}

	return $file;
}

/**
 * Whether $signature, as `ssh-keygen -Y sign` writes it (OpenSSH PROTOCOL.sshsig), is a signature of one of $keys
 * over the file, made for the release $tag (SIGNATURE_NAMESPACE). Only Ed25519 keys and SHA-256 or SHA-512 hashes are
 * accepted, anything malformed is refused, and without sodium nothing verifies.
 *
 * @param string       $signature the armored signature
 * @param list<string> $keys      trusted public keys, "ssh-ed25519 AAAA..."
 * @param string       $tag       the release tag the file was downloaded from, "v0.9.0"
 */
function verifySignature( string $file, string $signature, array $keys, string $tag ): bool {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the armored signature is base64
	$blob = base64_decode( (string) preg_replace( '/-----(BEGIN|END) SSH SIGNATURE-----|\s+/', '', $signature ), true );
	if ( $blob === false || strncmp( $blob, "SSHSIG\0\0\0\1", 10 ) !== 0 ) {
		return false;
	}
	$at        = 10;
	$public    = sshString( $blob, $at );
	$namespace = sshString( $blob, $at );
	$reserved  = sshString( $blob, $at );
	$algorithm = sshString( $blob, $at );
	$sigBlob   = sshString( $blob, $at );
	if ( $sigBlob === null || strlen( $blob ) !== $at || $namespace !== SIGNATURE_NAMESPACE . '-' . $tag || ! in_array( $algorithm, array( 'sha256', 'sha512' ), true ) ) {
		return false;
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- an OpenSSH public key is base64
	$trusted = array_map( fn ( string $key ): string => (string) base64_decode( explode( ' ', trim( $key ) )[1] ?? '', true ), $keys );
	if ( ! in_array( $public, $trusted, true ) ) {
		return false;
	}
	$keyAt = 0;
	$sigAt = 0;
	$kind  = sshString( $public, $keyAt );
	$key   = sshString( $public, $keyAt );
	$sigOf = sshString( $sigBlob, $sigAt );
	$sig   = sshString( $sigBlob, $sigAt );
	$hash  = hash_file( $algorithm, $file, true );
	if ( $kind !== 'ssh-ed25519' || $sigOf !== 'ssh-ed25519' || strlen( (string) $key ) !== 32 || strlen( (string) $sig ) !== 64 || $hash === false || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return false;
	}
	$signed = 'SSHSIG' . toSshString( $namespace ) . toSshString( (string) $reserved ) . toSshString( $algorithm ) . toSshString( $hash );
	try {
		return sodium_crypto_sign_verify_detached( (string) $sig, $signed, (string) $key );
	} catch ( \SodiumException ) {
		return false;
	}
}

/** The SSH wire "string" at $at (a 32-bit length and the bytes), moving $at past it, or null when the blob is too short. */
function sshString( string $blob, int &$at ): ?string {
	if ( strlen( $blob ) < $at + 4 ) {
		return null;
	}
	$length = unpack( 'N', $blob, $at )[1];
	if ( strlen( $blob ) < $at + 4 + $length ) {
		return null;
	}
	$value = substr( $blob, $at + 4, $length );
	$at   += 4 + $length;

	return $value;
}

function toSshString( string $value ): string {
	return pack( 'N', strlen( $value ) ) . $value;
}

// Updates from GitHub releases, through the normal WordPress updater. The Update URI header makes WordPress ask this
// filter instead of WordPress.org; WordPress compares the version itself.
add_filter(
	'update_plugins_github.com',
	function ( array|false $update, array $plugin ): array|false {
		if ( $plugin['UpdateURI'] !== 'https://github.com/' . REPO || ( $release = latestRelease() ) === array() ) {
			return $update;
		}

		return array(
			'slug'    => SLUG,
			'version' => $release['version'],
			'url'     => 'https://github.com/' . REPO . '/releases/tag/v' . $release['version'],
			'package' => $release['package'],
			...compatibility(),
		);
	},
	10,
	2
);

// The "View details" window on the Plugins screen, which would otherwise ask WordPress.org about this slug.
add_filter(
	'plugins_api',
	function ( mixed $result, string $action, object $args ): mixed {
		if ( $action !== 'plugin_information' || ( $args->slug ?? null ) !== SLUG || ( $release = latestRelease() ) === array() ) {
			return $result;
		}
		$header = get_file_data(
			__FILE__,
			array(
				'name'        => 'Plugin Name',
				'description' => 'Description',
			)
		);

		return (object) array(
			'name'          => $header['name'],
			'slug'          => SLUG,
			'version'       => $release['version'],
			'homepage'      => 'https://github.com/' . REPO,
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => wpautop( esc_html( $header['description'] ) ),
				'changelog'   => '<h4>' . esc_html( $release['version'] ) . '</h4>' . wpautop( esc_html( $release['notes'] ) ),
			),
			...compatibility(),
		);
	},
	10,
	3
);

// Installs an update only with the maintainer's signature for its release.
add_filter( 'upgrader_pre_download', __NAMESPACE__ . '\verifyDownload', 10, 4 );

// Same URL serves two representations. HTTP caches key on Accept; WordPress page-cache plugins cannot, so they must
// not store Markdown under the page URL.
add_action(
	'plugins_loaded',
	function (): void {
		if ( wantsMarkdown() && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page cache plugins read
		}
	}
);

add_action( 'send_headers', fn () => header( 'Vary: Accept', false ) );

// The same alternate in the HTML head, next to the JSON and RSS ones WordPress already prints there.
add_action(
	'wp_head',
	function (): void {
		if ( $post = eligiblePost() ) {
			printf( '<link rel="alternate" type="text/markdown" href="%s" />' . "\n", esc_url( get_permalink( $post ) ) );
		}
	}
);

// Last, so other plugins' and the theme's access gates (login walls, maintenance modes) redirect or exit first.
add_action(
	'template_redirect',
	function (): void {
		// Something already printed output, so no header of ours can be sent: leave the response alone.
		if ( headers_sent() ) {
			return;
		}

		$post = eligiblePost();
		if ( $post ) {
			// Tell clients that look for alternates (HEAD included) that this URL also serves Markdown.
			header( sprintf( 'Link: <%s>; rel="alternate"; type="text/markdown"', get_permalink( $post ) ), false );
		}
		if ( ! $post || ! wantsMarkdown() ) {
			return;
		}

		// Render as a signed-out visitor, so dynamic blocks never list private posts. The main query already ran as the
		// visitor, so run it again signed out: gates that decide at query time then see the same visitor as the rest of
		// the render. The re-run must again hold exactly the eligible post, otherwise serve the HTML page.
		global $wp_query;
		wp_set_current_user( 0 );
		$wp_query->get_posts();
		if ( $wp_query->post_count !== 1 || $wp_query->posts[0]->ID !== $post->ID ) {
			return;
		}

		// Decide everything before sending a header, and discard anything printed meanwhile, so a careless filter can
		// neither break the headers nor leak into the body. Any exception means the normal HTML page instead.
		ob_start();
		try {
			$markdown = (string) apply_filters( 'accept_markdown/output', render( $post ), $post );
		} catch ( \Throwable ) {
			return;
		} finally {
			ob_end_clean();
		}

		// No Cache-Control of its own: the HTTP cache stores Markdown like the HTML page, as a Vary: Accept variant.
		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=' . get_option( 'blog_charset' ) );
		// The language tag WordPress prints as the HTML page's lang attribute, so both representations state the same one.
		header( 'Content-Language: ' . get_bloginfo( 'language' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'X-Robots-Tag: noindex' );

		$is_head = isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] === 'HEAD';
		if ( ! $is_head ) {
			echo $markdown; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a text/markdown body sent with nosniff and a sandbox CSP; escaping would corrupt the Markdown
		}
		exit;
	},
	PHP_INT_MAX
);
