<?php

declare(strict_types=1);

// The updater runs only in WordPress's update check and in the download of an update, which the HTTP suite cannot
// reach. These tests load the plugin file in the test process with the WordPress functions the updater calls
// (tests/wordpress-stubs.php) and need no site.
//
// The signatures in tests/fixtures/signature were made with `ssh-keygen -Y sign` and throwaway keys whose private
// halves were deleted: release.sig over circleone-accept-markdown.zip for v0.2.0 with the key in release.pub,
// other-release.sig for v0.3.0, other-key.sig with another key, and wrong-namespace.sig for another plugin
// (circleone-datahub-release-v0.2.0) with the same key.

use function AcceptMarkdown\verifyDownload;
use function AcceptMarkdown\verifySignature;

define( 'UPDATER_PLUGIN', dirname( __DIR__ ) . '/circleone-accept-markdown.php' );
require_once __DIR__ . '/wordpress-stubs.php';
require_once UPDATER_PLUGIN;

const UPDATER_RELEASE = 'https://github.com/CircleOneFI/circleone-accept-markdown/releases/download/';
const UPDATER_PACKAGE = UPDATER_RELEASE . 'v0.2.0/circleone-accept-markdown.zip';
const UPDATER_OFFERED = 'circleone-signed:' . UPDATER_PACKAGE;

function signatureFixture( string $name ): string {
	return (string) file_get_contents( __DIR__ . '/fixtures/signature/' . $name );
}

/** @return list<string> the trusted keys of the tests: the throwaway release key */
function testKeys(): array {
	return array( trim( signatureFixture( 'release.pub' ) ) );
}

/** The callback the plugin registered on $hook. */
function hooked( string $hook ): callable {
	return $GLOBALS['am_test_hooks'][ $hook ][0][0];
}

/** The GitHub API's latest release v0.2.0 with the zip and its signature attached, changed by $release. */
function githubRelease( array $release = array() ): array {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			$release + array(
				'tag_name' => 'v0.2.0',
				'body'     => 'Notes',
				'assets'   => array(
					array(
						'name'                 => 'circleone-accept-markdown.zip',
						'browser_download_url' => UPDATER_PACKAGE,
					),
					array(
						'name'                 => 'circleone-accept-markdown.zip.sig',
						'browser_download_url' => UPDATER_PACKAGE . '.sig',
					),
				),
			)
		),
	);
}

/** What WordPress's update check gets for the plugin when GitHub answers $response. */
function updateCheck( array $response ): array|false {
	$GLOBALS['am_test_transients'] = array();
	$GLOBALS['am_test_http']       = array( 'https://api.github.com/repos/CircleOneFI/circleone-accept-markdown/releases/latest' => $response );

	return hooked( 'update_plugins_github.com' )( false, array( 'UpdateURI' => 'https://github.com/CircleOneFI/circleone-accept-markdown' ) );
}

/** WordPress downloads the package of an update through upgrader_pre_download first. */
function updateDownload( string $package, ?string $signature, array $hookExtra = array() ): mixed {
	$GLOBALS['am_test_requests']  = array();
	$url                          = (string) preg_replace( '#^circleone-signed:#', '', $package );
	$GLOBALS['am_test_downloads'] = array( $url => signatureFixture( 'circleone-accept-markdown.zip' ) );
	$GLOBALS['am_test_http']      = array(
		$url . '.sig' => array(
			'response' => array( 'code' => $signature === null ? 404 : 200 ),
			'body'     => $signature ?? 'Not Found',
		),
	);

	return verifyDownload( false, $package, null, $hookExtra, testKeys() );
}

/** @return list<string> the temporary files the download stub has left */
function downloadsLeft(): array {
	return glob( sys_get_temp_dir() . '/am-download-*' ) ?: array();
}

it(
	'offers a release that carries the zip and its signature',
	function (): void {
		expect( updateCheck( githubRelease() ) )->toMatchArray(
			array(
				'slug'    => 'circleone-accept-markdown',
				'version' => '0.2.0',
				'package' => UPDATER_OFFERED,
			)
		);
	}
);

it(
	'offers a package that only its own download filter can fetch',
	function (): void {
		$package = updateCheck( githubRelease() )['package'];
		// A deactivated plugin, a site of a network where it is not network active, wp --skip-plugins: WordPress then
		// downloads the package itself, and download_url() takes only web addresses.
		$GLOBALS['am_test_downloads'] = array( UPDATER_PACKAGE => signatureFixture( 'circleone-accept-markdown.zip' ) );

		expect( download_url( $package ) )->toBeInstanceOf( WP_Error::class )
		->and( file_exists( $package ) )->toBeFalse( 'nor is it a local file' );
	}
);

it(
	'does not offer a release without the signature, or with the signature of another release',
	function (): void {
		$zip = array(
			'name'                 => 'circleone-accept-markdown.zip',
			'browser_download_url' => UPDATER_PACKAGE,
		);

		expect( updateCheck( githubRelease( array( 'assets' => array( $zip ) ) ) ) )->toBeFalse()
		->and(
			updateCheck(
				githubRelease(
					array(
						'assets' => array(
							$zip,
							array(
								'name'                 => 'circleone-accept-markdown.zip.sig',
								'browser_download_url' => UPDATER_RELEASE . 'v0.1.0/circleone-accept-markdown.zip.sig',
							),
						),
					)
				)
			)
		)->toBeFalse();
	}
);

it(
	'accepts a signature of a trusted key over these bytes for this release and nothing else',
	function (): void {
		$file = __DIR__ . '/fixtures/signature/circleone-accept-markdown.zip';
		$keys = testKeys();

		expect( verifySignature( $file, signatureFixture( 'release.sig' ), $keys, 'v0.2.0' ) )->toBeTrue()
		->and( verifySignature( $file, signatureFixture( 'release.sig' ), $keys, 'v0.3.0' ) )->toBeFalse( 'the zip of v0.2.0 attached to another release' )
		->and( verifySignature( $file, signatureFixture( 'other-release.sig' ), $keys, 'v0.2.0' ) )->toBeFalse( 'signed for another release' )
		->and( verifySignature( $file, signatureFixture( 'other-key.sig' ), $keys, 'v0.2.0' ) )->toBeFalse( 'another key' )
		->and( verifySignature( $file, signatureFixture( 'wrong-namespace.sig' ), $keys, 'v0.2.0' ) )->toBeFalse( 'signed for another plugin' )
		->and( verifySignature( $file, '', $keys, 'v0.2.0' ) )->toBeFalse( 'no signature' )
		->and( verifySignature( $file, "-----BEGIN SSH SIGNATURE-----\nU1NIU0lH\n-----END SSH SIGNATURE-----", $keys, 'v0.2.0' ) )->toBeFalse( 'a broken signature' )
		->and( verifySignature( $file, signatureFixture( 'release.sig' ), array(), 'v0.2.0' ) )->toBeFalse( 'no trusted key' );

		$changed = (string) tempnam( sys_get_temp_dir(), 'am-changed-' );
		file_put_contents( $changed, signatureFixture( 'circleone-accept-markdown.zip' ) . 'x' );
		try {
			expect( verifySignature( $changed, signatureFixture( 'release.sig' ), $keys, 'v0.2.0' ) )->toBeFalse( 'changed bytes' );
		} finally {
			unlink( $changed );
		}
	}
);

it(
	'trusts an Ed25519 release key',
	function (): void {
		expect( AcceptMarkdown\RELEASE_KEYS )->not->toBeEmpty();
		foreach ( AcceptMarkdown\RELEASE_KEYS as $key ) {
			$blob = base64_decode( explode( ' ', $key )[1] ?? '', true );

			expect( $key )->toStartWith( 'ssh-ed25519 ' )
			->and( is_string( $blob ) ? strlen( $blob ) : 0 )->toBe( 51 )
			->and( $blob )->toStartWith( "\0\0\0\x0bssh-ed25519\0\0\0\x20" );
		}
	}
);

it(
	'checks every download of an update',
	function (): void {
		expect( $GLOBALS['am_test_hooks']['upgrader_pre_download'] ?? array() )->toBe( array( array( 'AcceptMarkdown\verifyDownload', 4 ) ) );
	}
);

it(
	'installs a downloaded zip that carries the signature for its release',
	function ( string $package ): void {
		$file = updateDownload( $package, signatureFixture( 'release.sig' ) );

		try {
			expect( is_string( $file ) ? file_get_contents( $file ) : $file )->toBe( signatureFixture( 'circleone-accept-markdown.zip' ) )
			->and( $GLOBALS['am_test_requests'] )->toBe( array( UPDATER_PACKAGE, UPDATER_PACKAGE . '.sig' ) );
		} finally {
			is_string( $file ) && unlink( $file );
		}
	}
)->with(
	array(
		'the offered package'                    => UPDATER_OFFERED,
		'a plain URL from an older cached offer' => UPDATER_PACKAGE,
	)
);

it(
	'refuses and deletes a downloaded zip without the signature for its release',
	function ( ?string $signature ): void {
		$before = downloadsLeft();
		$result = updateDownload( UPDATER_OFFERED, $signature === null ? null : signatureFixture( $signature ) );

		expect( $result )->toBeInstanceOf( WP_Error::class )
		->and( $result->get_error_code() )->toBe( 'accept_markdown_package_signature' )
		->and( downloadsLeft() )->toBe( $before );
	}
)->with(
	array(
		'other-key.sig',
		'other-release.sig',
		'wrong-namespace.sig',
		'no signature' => null,
	)
);

it(
	'refuses the signed zip of one release under the address of another',
	function (): void {
		$before = downloadsLeft();

		expect( updateDownload( 'circleone-signed:' . UPDATER_RELEASE . 'v0.9.0/circleone-accept-markdown.zip', signatureFixture( 'release.sig' ) ) )->toBeInstanceOf( WP_Error::class )
		->and( downloadsLeft() )->toBe( $before );
	}
);

it(
	'refuses a package of this plugin from anywhere but its releases without downloading it',
	function ( string $package, array $hookExtra ): void {
		expect( updateDownload( $package, signatureFixture( 'release.sig' ), $hookExtra ) )->toBeInstanceOf( WP_Error::class )
		->and( $GLOBALS['am_test_requests'] )->toBe( array() );
	}
)->with(
	array(
		'another host'          => array( 'https://example.test/circleone-accept-markdown.zip', array( 'plugin' => plugin_basename( UPDATER_PLUGIN ) ) ),
		'a branch archive'      => array( 'https://github.com/CircleOneFI/circleone-accept-markdown/archive/refs/heads/main.zip', array( 'plugin' => plugin_basename( UPDATER_PLUGIN ) ) ),
		'another file'          => array( UPDATER_RELEASE . 'v0.2.0/sbom-spdx.json', array() ),
		'a deeper path'         => array( UPDATER_RELEASE . 'v0.2.0/x/circleone-accept-markdown.zip', array() ),
		'a tag that is no tag'  => array( UPDATER_RELEASE . 'main/circleone-accept-markdown.zip', array() ),
		'a query after the zip' => array( UPDATER_PACKAGE . '?x=1', array() ),
		'another host, signed'  => array( 'circleone-signed:https://example.test/circleone-accept-markdown.zip', array( 'plugin' => plugin_basename( UPDATER_PLUGIN ) ) ),
	)
);

it(
	'leaves the packages of other plugins to WordPress',
	function (): void {
		expect( updateDownload( 'https://downloads.wordpress.org/plugin/akismet.zip', null, array( 'plugin' => 'akismet/akismet.php' ) ) )->toBeFalse()
		->and( updateDownload( 'https://github.com/CircleOneFI/circleone-datahub/releases/download/v0.2.0/circleone-datahub.zip', null ) )->toBeFalse()
		->and( $GLOBALS['am_test_requests'] )->toBe( array() );
	}
);
