<?php

declare(strict_types=1);

// The WordPress functions the plugin's updater calls, for UpdaterTest.php, which loads the plugin file in the test
// process. They behave like WordPress where the updater depends on it; HTTP answers come from $GLOBALS['am_test_http'],
// downloads from $GLOBALS['am_test_downloads'], and every request is listed in $GLOBALS['am_test_requests'].

const ABSPATH         = '/nonexistent/';
const HOUR_IN_SECONDS = 3600;

$GLOBALS['am_test_hooks']      = array(); // hook => list of array{callback, accepted_args}
$GLOBALS['am_test_transients'] = array();
$GLOBALS['am_test_http']       = array(); // url => response that wp_remote_get() returns
$GLOBALS['am_test_downloads']  = array(); // url => body that download_url() saves
$GLOBALS['am_test_requests']   = array(); // every url asked for, in order

final class WP_Error {

	public function __construct( private string $code = '', private string $message = '' ) {
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['am_test_hooks'][ $hook ][] = array( $callback, $accepted_args );

	return true;
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}

function get_site_transient( string $name ): mixed {
	return $GLOBALS['am_test_transients'][ $name ] ?? false;
}

function set_site_transient( string $name, mixed $value, int $expiration = 0 ): bool {
	$GLOBALS['am_test_transients'][ $name ] = $value;

	return true;
}

function wp_remote_get( string $url, array $args = array() ): array|WP_Error {
	$GLOBALS['am_test_requests'][] = $url;

	return $GLOBALS['am_test_http'][ $url ] ?? new WP_Error( 'http_request_failed', 'No answer' );
}

function wp_remote_retrieve_response_code( mixed $response ): int|string {
	return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
}

function wp_remote_retrieve_body( mixed $response ): string {
	return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
}

/** Like WordPress: the body of the address in a temporary file, or a WP_Error. */
function download_url( string $url, int $timeout = 300 ): string|WP_Error {
	$GLOBALS['am_test_requests'][] = $url;
	if ( preg_match( '#^https?://#i', $url ) !== 1 ) {
		return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' ); // as wp_safe_remote_get()
	}
	if ( ! isset( $GLOBALS['am_test_downloads'][ $url ] ) ) {
		return new WP_Error( 'http_404', 'Not Found' );
	}
	$file = sys_get_temp_dir() . '/am-download-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
	file_put_contents( $file, $GLOBALS['am_test_downloads'][ $url ] );

	return $file;
}

function wp_delete_file( string $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

function plugin_basename( string $file ): string {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function get_file_data( string $file, array $headers ): array {
	$top  = (string) file_get_contents( $file, false, null, 0, 8192 );
	$data = array();
	foreach ( $headers as $key => $header ) {
		$data[ $key ] = preg_match( '/^[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $top, $match ) === 1 ? trim( $match[1] ) : '';
	}

	return $data;
}

function get_bloginfo( string $show = '' ): string {
	return $show === 'version' ? '7.2' : '';
}
