<?php

declare(strict_types=1);

// The plugin has no screens of its own: the only texts an administrator sees are its name and description in the
// plugin list and the message of an update it refused to install. They are written in English in the plugin and
// shipped with a Finnish translation, which WordPress applies for a user whose language is Finnish.

const PLUGIN_ROOT = __DIR__ . '/..';
const TEXT_DOMAIN = 'circleone-accept-markdown';

function pluginHeader( string $field ): string {
	preg_match( '/^ \* ' . preg_quote( $field, '/' ) . ':\s+(.+)$/m', (string) file_get_contents( PLUGIN_ROOT . '/' . TEXT_DOMAIN . '.php' ), $match );

	return trim( $match[1] ?? '' );
}

/** @return array<string, string> msgid => msgstr of a compiled .mo file */
function moEntries( string $file ): array {
	$data   = (string) file_get_contents( $file );
	$header = unpack( 'Vmagic/Vrevision/Vcount/Voriginals/Vtranslations', $data );
	$read   = static function ( int $table, int $index ) use ( $data ): string {
		$entry = unpack( 'Vlength/Voffset', $data, $table + 8 * $index );

		return substr( $data, $entry['offset'], $entry['length'] );
	};

	$entries = array();
	for ( $i = 0; $i < $header['count']; $i++ ) {
		$entries[ $read( $header['originals'], $i ) ] = $read( $header['translations'], $i );
	}
	unset( $entries[''] );

	return $entries;
}

/** @return array<string, string> msgid => msgstr of a .po file, single-line entries */
function poEntries( string $file ): array {
	preg_match_all( '/^msgid "(.+)"\nmsgstr "(.*)"$/m', (string) file_get_contents( $file ), $matches, PREG_SET_ORDER );

	$entries = array();
	foreach ( $matches as $match ) {
		$entries[ stripcslashes( $match[1] ) ] = stripcslashes( $match[2] );
	}

	return $entries;
}

it(
	'tells WordPress where the translations are',
	function (): void {
		expect( pluginHeader( 'Text Domain' ) )->toBe( TEXT_DOMAIN )
		->and( pluginHeader( 'Domain Path' ) )->toBe( '/languages' );
	}
);

it(
	'shows its name and description in Finnish to a Finnish administrator',
	function (): void {
		$finnish = moEntries( PLUGIN_ROOT . '/languages/' . TEXT_DOMAIN . '-fi.mo' );

		expect( $finnish[ pluginHeader( 'Plugin Name' ) ] ?? '' )->toBe( 'CircleOne Markdown-vastaukset' )
		->and( $finnish[ pluginHeader( 'Description' ) ] ?? '' )->toStartWith( 'Vastaa julkisen artikkelin tai sivun pyyntöön Markdownina' );
	}
);

it(
	'translates every message of the plugin into Finnish',
	function (): void {
		preg_match_all( "/__\\( '((?:[^'\\\\]|\\\\.)+)', '" . TEXT_DOMAIN . "' \\)/", (string) file_get_contents( PLUGIN_ROOT . '/' . TEXT_DOMAIN . '.php' ), $matches );
		$finnish = poEntries( PLUGIN_ROOT . '/languages/' . TEXT_DOMAIN . '-fi.po' );

		expect( $matches[1] )->not->toBeEmpty();
		foreach ( $matches[1] as $text ) {
			expect( $finnish[ stripslashes( $text ) ] ?? '' )->not->toBe( '', $text );
		}
	}
);

it(
	'keeps the compiled translation and the template in step with the .po file',
	function (): void {
		$po = poEntries( PLUGIN_ROOT . '/languages/' . TEXT_DOMAIN . '-fi.po' );
		$mo = moEntries( PLUGIN_ROOT . '/languages/' . TEXT_DOMAIN . '-fi.mo' );
		ksort( $po );
		ksort( $mo );

		expect( $mo )->toBe( $po );

		$template = (string) file_get_contents( PLUGIN_ROOT . '/languages/' . TEXT_DOMAIN . '.pot' );
		foreach ( array_keys( $po ) as $text ) {
			expect( $template )->toContain( 'msgid "' . addcslashes( $text, '"\\' ) . '"' );
		}
	}
);

it(
	'ships the translations in the plugin zip',
	function (): void {
		expect( (string) file_get_contents( PLUGIN_ROOT . '/.github/workflows/release.yml' ) )->toMatch( '/cp -R [^\n]*\blanguages\b[^\n]* build\/circleone-accept-markdown\//' );
	}
);
