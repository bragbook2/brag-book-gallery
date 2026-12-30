<?php
/**
 * Self-check: a failed public nonce sends a fresh one back, and no other
 * nonce does. No framework — run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-fresh-nonce.php
 */

namespace BRAGBookGallery\Includes\Resources {
	// Shadow the built-ins: the CLI does not record headers.
	function header( string $line ): void {
		$GLOBALS['test_headers'][] = $line;
	}
	function headers_sent(): bool {
		return false;
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WPINC', 'wp-includes' );

	$GLOBALS['test_headers']    = [];
	$GLOBALS['test_doing_ajax'] = true;

	function wp_doing_ajax(): bool {
		return $GLOBALS['test_doing_ajax'];
	}
	function wp_create_nonce( string $action ): string {
		return 'fresh-' . $action;
	}

	require dirname( __DIR__, 2 ) . '/includes/resources/class-asset-manager.php';

	$send = static function ( $action, bool $doing_ajax = true ): array {
		$GLOBALS['test_headers']    = [];
		$GLOBALS['test_doing_ajax'] = $doing_ajax;
		\BRAGBookGallery\Includes\Resources\Asset_Manager::send_fresh_nonce( 'stale', $action );
		return $GLOBALS['test_headers'];
	};

	assert( [ 'X-BRAGBook-Nonce: fresh-brag_book_gallery_nonce' ] === $send( 'brag_book_gallery_nonce' ) );
	assert( [] === $send( 'brag_book_gallery_admin' ), 'admin nonces are never renewed' );
	assert( [] === $send( 'brag_book_gallery_sync' ), 'sync nonces are never renewed' );
	assert( [] === $send( -1 ), 'the default action is an int' );
	assert( [] === $send( 'brag_book_gallery_nonce', false ), 'only AJAX replies carry it' );

	echo "OK\n";
}
