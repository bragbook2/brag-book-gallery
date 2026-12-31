<?php
/**
 * Self-check: the Sync page lists the syncs, a staged sync writes one row for
 * its cases with the right counts, and Delete All Data empties the log. No
 * framework — run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-sync-history.php
 */

namespace BRAGBookGallery\Includes\Admin\Core {
	abstract class Settings_Base {}
}

namespace BRAGBookGallery\Includes\Admin\UI\Traits {
	trait Trait_Ajax_Handler {}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'MINUTE_IN_SECONDS', 60 );

	// WordPress keeps PHP on UTC; the log holds site-local times.
	date_default_timezone_set( 'UTC' );

	$GLOBALS['options'] = [];

	function __( string $text ): string {
		return $text;
	}
	function _n( string $single, string $plural, int $count ): string {
		return 1 === $count ? $single : $plural;
	}
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function esc_attr( string $text ): string {
		return esc_html( $text );
	}
	function esc_html_e( string $text ): void {
		echo esc_html( $text );
	}
	function esc_html__( string $text ): string {
		return esc_html( $text );
	}
	function number_format_i18n( $number ): string {
		return number_format( (float) $number );
	}
	function mysql2date( string $format, string $date ): string {
		return gmdate( $format, strtotime( $date ) );
	}
	function get_option( string $name, $default = false ) {
		return $GLOBALS['options'][ $name ] ?? [ 'date_format' => 'Y-m-d', 'time_format' => 'H:i' ][ $name ] ?? $default;
	}
	function update_option( string $name, $value ): void {
		$GLOBALS['options'][ $name ] = $value;
	}
	function delete_option( string $name ): void {
		unset( $GLOBALS['options'][ $name ] );
	}
	function wp_upload_dir(): array {
		return [ 'basedir' => __DIR__ . '/no-such-dir' ];
	}
	function wp_cache_flush(): void {}

	$root = dirname( __DIR__, 2 ) . '/includes/';
	require $root . 'admin/sync/class-sync-history-manager.php';
	require $root . 'sync/class-sync-ajax-handler.php';
	require $root . 'admin/pages/class-sync-page.php';

	// The list.
	$render = static function ( array $records ): string {
		ob_start();
		( new \BRAGBookGallery\Includes\Admin\Sync\Sync_History_Manager() )->render( $records );
		return preg_replace( '/\s+/', ' ', ob_get_clean() );
	};
	$record = static fn( array $data ): object => (object) ( $data + [
		'sync_type'       => 'stage_3',
		'sync_status'     => 'completed',
		'sync_source'     => 'manual',
		'items_processed' => '1234',
		'items_failed'    => '2',
		'error_messages'  => '',
		'started_at'      => '2026-12-30 23:50:00',
		'completed_at'    => '2026-12-30 23:51:05',
	] );

	assert( str_contains( $render( [] ), 'No syncs yet.' ) );

	$html = $render( [ $record( [] ) ] );
	foreach ( [ '2026-12-30 23:50', 'Cases', 'Completed', 'Manual', '1,234', '>2<', '1 min 5 sec' ] as $text ) {
		assert( str_contains( $html, $text ), "the list shows {$text}" );
	}

	$html = $render( [ $record( [ 'sync_type' => 'full', 'sync_status' => 'failed', 'sync_source' => 'rest_api', 'error_messages' => 'Bad <b>token</b>' ] ) ] );
	assert( str_contains( $html, 'Full sync' ) && str_contains( $html, 'Failed' ) && str_contains( $html, 'BRAGBook app' ) );
	assert( str_contains( $html, 'Bad &lt;b&gt;token&lt;/b&gt;' ), 'error text is escaped' );

	$html = $render( [ $record( [ 'sync_status' => 'started', 'completed_at' => null ] ) ] );
	assert( str_contains( $html, 'Not finished' ) && ! str_contains( $html, ' sec' ) );

	// Tables made before the source column existed.
	$old = $record( [] );
	unset( $old->sync_source );
	assert( str_contains( $render( [ $old ] ), 'Completed' ) );

	// One log row for all the batches of the cases stage.
	$database = new class() {
		public array $rows = [];
		public function log_sync_operation( string $type, string $status ): int {
			$this->rows[] = [ $type, $status, 0, 0 ];
			return count( $this->rows );
		}
		public function update_sync_log( int $id, string $status, int $processed, int $failed ): bool {
			$this->rows[ $id - 1 ] = [ $this->rows[ $id - 1 ][0], $status, $processed, $failed ];
			return true;
		}
	};
	$handler = \BRAGBookGallery\Includes\Sync\Sync_Ajax_Handler::class;
	$log_id  = new ReflectionMethod( $handler, 'get_stage_3_log_id' );
	$log     = new ReflectionMethod( $handler, 'log_stage_3_batch' );
	$batch   = static function ( int $created, int $updated, int $failed, bool $continue ) use ( $log_id, $log, $database ): void {
		$log->invoke( null, $database, $log_id->invoke( null, $database ), [
			'created_posts'  => $created,
			'updated_posts'  => $updated,
			'failed_cases'   => $failed,
			'needs_continue' => $continue,
		] );
		// What Chunked_Data_Sync does with its resume state.
		$continue ? update_option( 'brag_book_stage3_state', [ 'x' ] ) : delete_option( 'brag_book_stage3_state' );
	};
	$batch( 3, 7, 0, true );
	assert( [ [ 'stage_3', 'started', 10, 0 ] ] === $database->rows );
	$batch( 5, 14, 1, false );
	assert( [ [ 'stage_3', 'completed', 19, 1 ] ] === $database->rows, 'the last batch completes the same row' );
	$batch( 0, 10, 0, true );
	assert( 2 === count( $database->rows ), 'the next sync gets its own row' );

	// Stopped: the state is gone, so a new sync starts a new row.
	delete_option( 'brag_book_stage3_state' );
	$batch( 0, 4, 0, false );
	assert( [ 'stage_3', 'started', 10, 0 ] === $database->rows[1] && 3 === count( $database->rows ) );

	// Delete All Data.
	$GLOBALS['wpdb'] = new class() {
		public string $prefix  = 'wp_';
		public string $options = 'wp_options';
		public array $emptied  = [];
		public function prepare( string $query, string $arg ): string {
			return str_replace( [ '%s', '%i' ], $arg, $query );
		}
		public function get_var( string $query ): ?string {
			return str_ends_with( $query, 'brag_book_sync_log' ) ? null : substr( strrchr( $query, ' ' ), 1 );
		}
		public function query( string $query ): void {
			if ( str_starts_with( $query, 'TRUNCATE TABLE ' ) ) {
				$this->emptied[] = trim( substr( $query, 15 ), '`' );
			}
		}
	};
	$page = ( new ReflectionClass( \BRAGBookGallery\Includes\Admin\Pages\Sync_Page::class ) )->newInstanceWithoutConstructor();
	( new ReflectionMethod( $page, 'delete_sync_residue' ) )->invoke( $page );
	assert( [ 'wp_brag_sync_registry', 'wp_brag_sync_log' ] === $GLOBALS['wpdb']->emptied, 'both live tables are emptied, the missing old one is left alone' );

	echo "OK\n";
}
