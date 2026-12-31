<?php
/**
 * Self-check: the Database Info tab lists each plugin table as Created (with
 * its row count) or Missing. No framework — run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-debug-database-tables.php
 */

define( 'ABSPATH', __DIR__ . '/' );

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function __( string $text ): string {
	return $text;
}
function _n( string $single, string $plural, int $count ): string {
	return 1 === $count ? $single : $plural;
}
function esc_html__( string $text ): string {
	return esc_html( $text );
}
function esc_html_e( string $text ): void {
	echo esc_html( $text );
}
function number_format_i18n( $number ): string {
	return number_format( $number );
}
function wp_count_posts(): object {
	return (object) [];
}

$GLOBALS['wpdb'] = new class() {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	public array $tables   = [];

	public function prepare( string $query, ...$args ): string {
		return str_replace( [ '%s', '%i' ], $args[0], $query );
	}
	public function get_results(): array {
		return [];
	}
	public function get_var( string $query ) {
		$is_count = str_starts_with( $query, 'SELECT COUNT(*)' );
		foreach ( $this->tables as $table => $rows ) {
			if ( str_ends_with( $query, ' ' . $table ) ) {
				return $is_count ? (string) $rows : $table;
			}
		}
		assert( ! $is_count, 'a missing table must not be counted' );
		return null;
	}
};

require dirname( __DIR__, 2 ) . '/includes/admin/debug/class-debug-database-info.php';

$render = static function ( array $tables ): string {
	$GLOBALS['wpdb']->tables = $tables;
	ob_start();
	( new \BRAGBookGallery\Includes\Admin\Debug\Debug_Database_Info() )->render();
	return ob_get_clean();
};

$html = $render( [
	'wp_brag_sync_registry' => 1234,
	'wp_brag_sync_log'      => 0,
	'wp_brag_book_sync_log' => 1,
] );
foreach ( [ 'wp_brag_sync_registry', 'wp_brag_sync_log', 'wp_brag_book_sync_log' ] as $table ) {
	assert( str_contains( $html, "<code>{$table}</code>" ), "{$table} is listed" );
}
assert( str_contains( $html, 'Created (1,234 rows)' ) );
assert( str_contains( $html, 'Created (0 rows)' ), 'an empty table still exists' );
assert( str_contains( $html, 'Created (1 row)' ) );
assert( ! str_contains( $html, 'Missing' ) );

$html = $render( [ 'wp_brag_sync_registry' => 5 ] );
assert( 1 === substr_count( $html, 'Created (' ) );
assert( 2 === substr_count( $html, 'Missing' ) );

echo "OK\n";
