<?php
/**
 * Sync AJAX Handler
 *
 * Handles AJAX requests for data sync
 *
 * @package    BRAGBookGallery
 * @subpackage Includes\Sync
 * @since      3.3.0
 */

declare( strict_types=1 );

namespace BRAGBookGallery\Includes\Sync;

// Exit if accessed directly.
if ( ! defined( 'WPINC' ) ) {
	die( 'Restricted Access' );
}

/**
 * Sync AJAX Handler Class
 *
 * @since 3.3.0
 */
class Sync_Ajax_Handler {

	/**
	 * Option with the log row ID of the running Stage 3.
	 *
	 * @since 4.9.9
	 */
	public const STAGE_3_LOG_OPTION = 'brag_book_gallery_stage3_log_id';

	/**
	 * Initialize AJAX handlers
	 *
	 * @since 3.3.0
	 */
	public static function init(): void {
		// Register AJAX actions for Data_Sync compatibility
		add_action( 'wp_ajax_brag_book_optimized_sync_start', [ self::class, 'handle_sync_start' ] );
		add_action( 'wp_ajax_brag_book_optimized_sync_chunk', [
			self::class,
			'handle_sync_start'
		] ); // Use same handler as start
		add_action( 'wp_ajax_brag_book_optimized_sync_status', [ self::class, 'handle_sync_status' ] );
		add_action( 'wp_ajax_brag_book_optimized_sync_cancel', [ self::class, 'handle_sync_cancel' ] );
		add_action( 'wp_ajax_brag_book_optimized_sync_log', [ self::class, 'handle_get_log' ] );
		add_action( 'wp_ajax_brag_book_optimized_sync_clear_log', [ self::class, 'handle_clear_log' ] );

		// Stage-based sync endpoints
		add_action( 'wp_ajax_brag_book_sync_stage_1', [ self::class, 'handle_stage_1' ] );
		add_action( 'wp_ajax_brag_book_sync_stage_2', [ self::class, 'handle_stage_2' ] );
		add_action( 'wp_ajax_brag_book_sync_stage_3', [ self::class, 'handle_stage_3' ] );
		add_action( 'wp_ajax_brag_book_sync_stage_4', [ self::class, 'handle_stage_4' ] );
		add_action( 'wp_ajax_brag_book_sync_check_files', [ self::class, 'handle_check_files' ] );
		add_action( 'wp_ajax_brag_book_sync_get_manifest_preview', [ self::class, 'handle_get_manifest_preview' ] );
		add_action( 'wp_ajax_brag_book_sync_get_progress', [ self::class, 'handle_get_progress' ] );
		add_action( 'wp_ajax_brag_book_sync_delete_file', [ self::class, 'handle_delete_file' ] );
		add_action( 'wp_ajax_brag_book_sync_clear_stage3_status', [ self::class, 'handle_clear_stage3_status' ] );

		// Orphan detection and deletion endpoints
		add_action( 'wp_ajax_brag_book_sync_detect_orphans', [ self::class, 'handle_detect_orphans' ] );
		add_action( 'wp_ajax_brag_book_sync_delete_orphans', [ self::class, 'handle_delete_orphans' ] );

		// Legacy endpoints for backward compatibility
		add_action( 'wp_ajax_brag_book_sync_data', [ self::class, 'handle_sync_start' ] );

		// Background sync execution — called via non-blocking loopback from the
		// REST trigger endpoint. Registered as nopriv because the loopback has
		// no user session; authentication is handled by the one-time token.
		add_action( 'wp_ajax_nopriv_brag_book_gallery_background_sync_execute', [ self::class, 'handle_background_sync_execute' ] );
		add_action( 'wp_ajax_brag_book_gallery_background_sync_execute', [ self::class, 'handle_background_sync_execute' ] );

		// Stage 3 batch processor — each batch is a short-lived loopback request
		// so no single PHP process runs longer than one batch (~10 cases, <15 s).
		add_action( 'wp_ajax_nopriv_brag_book_gallery_process_sync_batch', [ self::class, 'handle_process_sync_batch' ] );
		add_action( 'wp_ajax_brag_book_gallery_process_sync_batch', [ self::class, 'handle_process_sync_batch' ] );
	}

	/**
	 * Handle sync start request
	 *
	 * @since 3.3.0
	 */
	public static function handle_sync_start(): void {
		brag_book_log( 'Data_Sync: handle_sync_start called' );

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			brag_book_log( 'Data_Sync: Insufficient permissions' );
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			brag_book_log( 'Data_Sync: Invalid nonce' );
			wp_send_json_error( 'Invalid nonce' );
		}

		// Get database instance for logging
		$setup = \BRAGBookGallery\Includes\Core\Setup::get_instance();
		$database = $setup->get_service( 'database' );

		// Create initial log entry
		$log_id = null;
		if ( $database ) {
			brag_book_log( 'Data_Sync: Database service available, attempting to log sync operation' );
			$log_id = $database->log_sync_operation( 'full', 'started', 0, 0, '', 'manual' );
			if ( $log_id ) {
				brag_book_log( 'Data_Sync: Sync log created with ID: ' . $log_id );
			} else {
				brag_book_log( 'Data_Sync: Failed to create sync log entry' );
			}
		} else {
			brag_book_log( 'Data_Sync: Database service not available!' );
		}

		try {
			brag_book_log( 'Data_Sync: Creating Data_Sync instance' );
			// Initialize sync
			$sync = new Data_Sync();
			brag_book_log( 'Data_Sync: Calling run_two_stage_sync' );

			// Run the full sync with cases
			$result = $sync->run_two_stage_sync( true );
			brag_book_log( 'Data_Sync: run_two_stage_sync completed' );

			// Update log entry with success
			if ( $database && $log_id ) {
				$items_processed = 0;
				$items_failed = 0;

				// Try to extract counts from result
				if ( is_array( $result ) ) {
					$items_processed = ( $result['cases_created'] ?? 0 ) + ( $result['cases_updated'] ?? 0 );
					$items_failed = $result['cases_failed'] ?? 0;
				}

				$database->update_sync_log( $log_id, 'completed', $items_processed, $items_failed, '' );
			}

			// Update last sync time and status
			update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
			update_option( 'brag_book_gallery_last_sync_status', 'success' );

			// Send success response
			wp_send_json_success( $result );

		} catch ( \Exception $e ) {
			brag_book_log( 'Data_Sync start error: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );

			// Update log entry with failure
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, $e->getMessage() );
			}

			// Update last sync status
			update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			wp_send_json_error( $e->getMessage() );
		} catch ( \Error $e ) {
			brag_book_log( 'Data_Sync fatal error: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );

			// Update log entry with failure
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, 'Fatal error: ' . $e->getMessage() );
			}

			// Update last sync status
			update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			wp_send_json_error( 'Fatal error: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle sync chunk processing
	 *
	 * @since 3.3.0
	 */
	public static function handle_sync_chunk(): void {
		// Data_Sync doesn't use chunking - it processes everything in one go
		// This method is kept for compatibility but redirects to handle_sync_start
		self::handle_sync_start();
	}

	/**
	 * Handle sync status request
	 *
	 * @since 3.3.0
	 */
	public static function handle_sync_status(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Get current progress from transient
		$progress = get_transient( 'brag_book_gallery_sync_progress' );

		if ( ! $progress ) {
			wp_send_json_success( [
				'active'  => false,
				'message' => 'No active sync'
			] );
		}

		// Format progress for frontend
		$response = [
			'active'             => true,
			'stage'              => $progress['stage'] ?? 'unknown',
			'current_step'       => $progress['message'] ?? '',
			'overall_percentage' => $progress['progress'] ?? 0,
			'procedure_progress' => [
				'percentage' => $progress['item_progress'] ?? 0
			],
			'recent_cases'       => $progress['recent_cases'] ?? [],
			'errors'             => $progress['errors'] ?? [],
			'warnings'           => $progress['warnings'] ?? []
		];

		wp_send_json_success( $response );
	}

	/**
	 * Handle sync cancel request
	 *
	 * @since 3.3.0
	 */
	public static function handle_sync_cancel(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		// Set stop flag for Data_Sync
		update_option( 'brag_book_gallery_sync_stop_flag', true );

		// Clear progress transient
		delete_transient( 'brag_book_gallery_sync_progress' );

		wp_send_json_success( 'Sync stop requested' );
	}

	/**
	 * Handle AJAX request to get log contents
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_get_log(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// For Data_Sync, we'll return recent logs from the database
		global $wpdb;
		$lines     = isset( $_POST['lines'] ) ? (int) $_POST['lines'] : 50;
		$log_table = $wpdb->prefix . 'brag_book_sync_log';

		// Get recent log entries
		$logs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$log_table} ORDER BY created_at DESC LIMIT %d",
				$lines
			)
		);

		// Format logs for display
		$log_contents = '';
		if ( $logs ) {
			foreach ( array_reverse( $logs ) as $log ) {
				$log_contents .= sprintf(
					"[%s] %s - %s: %s\n",
					$log->created_at,
					$log->operation,
					$log->status,
					$log->details ?? ''
				);
			}
		} else {
			$log_contents = 'No log entries found.';
		}

		wp_send_json_success( [
			'log'     => $log_contents,
			'log_url' => admin_url( 'admin.php?page=brag-book-gallery-sync' )
		] );
	}

	/**
	 * Handle AJAX request to clear log
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_clear_log(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		// Clear Data_Sync log table
		global $wpdb;
		$log_table = $wpdb->prefix . 'brag_book_sync_log';
		$wpdb->query( "TRUNCATE TABLE {$log_table}" );

		wp_send_json_success( 'Log cleared' );
	}

	/**
	 * Handle Stage 1 sync request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_stage_1(): void {
		brag_book_log( 'AJAX: handle_stage_1 called' );

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			brag_book_log( 'AJAX: Stage 1 - Insufficient permissions' );
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			brag_book_log( 'AJAX: Stage 1 - Invalid nonce' );
			wp_send_json_error( 'Invalid nonce' );
		}

		// Release the PHP session lock so concurrent page loads and status-polls
		// are not blocked while this handler runs.
		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		// Record sync start time for execution_time_ms reporting at Stage 3 completion.
		// Uses wp_options (not transients) for reliability on hosts with persistent object caches (e.g. WP Engine).
		update_option( 'brag_book_gallery_staged_sync_start', time(), false );

		// Clear any stale job from a previous sync.
		$sync_api = new Sync_Api();
		$sync_api->clear_current_job();

		// Get database instance for logging
		$setup = \BRAGBookGallery\Includes\Core\Setup::get_instance();
		$database = $setup->get_service( 'database' );

		// Ensure log tables exist before writing
		if ( $database ) {
			$database->check_database_version();
		}

		// Create initial log entry
		$log_id = null;
		if ( $database ) {
			$log_id = $database->log_sync_operation( 'stage_1', 'started', 0, 0, '', 'manual' );
		}

		try {
			brag_book_log( 'AJAX: Creating Chunked_Data_Sync instance' );
			// Use new Chunked_Data_Sync
			$sync = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();

			brag_book_log( 'AJAX: Calling execute_stage_1' );
			$result = $sync->execute_stage_1();

			brag_book_log( 'AJAX: Stage 1 result: ' . wp_json_encode( $result ) );

			if ( $result['success'] ) {
				// Update log entry
				if ( $database && $log_id ) {
					$items_processed = ( $result['procedures_created'] ?? 0 ) + ( $result['procedures_updated'] ?? 0 );
					$database->update_sync_log( $log_id, 'completed', $items_processed, 0, '' );
				}

				// Update last sync time
				update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
				update_option( 'brag_book_gallery_last_sync_status', 'success' );

				// Send the stage 1 result to the browser immediately, then register the
				// sync and report IN_PROGRESS to the BRAGBook API. Those two calls block
				// for up to 30 s each, so we defer them until after the response is sent.
				header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
				echo wp_json_encode( [ 'success' => true, 'data' => $result ] );
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				} else {
					flush();
				}

				// Browser has received stage 1 data. Now register with BRAGBook API.
				$registration_result = $sync_api->register_sync( Sync_Api::SYNC_TYPE_MANUAL );
				if ( ! is_wp_error( $registration_result ) && isset( $registration_result['job_id'] ) ) {
					// Non-blocking: the response is not needed, and blocking here keeps
					// a PHP-FPM worker occupied for up to 30 s, starving stage 3.
					$sync_api->report_sync(
						Sync_Api::STATUS_IN_PROGRESS,
						[ 'message' => 'Starting staged sync - Stage 1: Fetching procedures' ],
						false
					);
				}
				exit;
			} else {
				// Update log entry
				if ( $database && $log_id ) {
					$database->update_sync_log( $log_id, 'failed', 0, 0, $result['message'] ?? 'Unknown error' );
				}

				update_option( 'brag_book_gallery_last_sync_status', 'error' );

				wp_send_json_error( $result );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'AJAX: Stage 1 sync exception: ' . $e->getMessage() );
			brag_book_log( 'AJAX: Stack trace: ' . $e->getTraceAsString() );

			// Update log entry
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, $e->getMessage() );
			}

			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			wp_send_json_error( [
				'message' => $e->getMessage(),
				'stage'   => 1,
				'file'    => $e->getFile(),
				'line'    => $e->getLine(),
			] );
		} catch ( \Error $e ) {
			brag_book_log( 'AJAX: Stage 1 sync fatal error: ' . $e->getMessage() );
			brag_book_log( 'AJAX: Stack trace: ' . $e->getTraceAsString() );

			// Update log entry
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, 'Fatal error: ' . $e->getMessage() );
			}

			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			wp_send_json_error( [
				'message' => 'Fatal error: ' . $e->getMessage(),
				'stage'   => 1,
				'file'    => $e->getFile(),
				'line'    => $e->getLine(),
			] );
		}
	}

	/**
	 * Handle Stage 2 sync request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_stage_2(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		// Release the PHP session lock immediately so concurrent status-poll AJAX requests
		// are not blocked waiting for this long-running handler to finish.
		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		// Get database instance for logging
		$setup = \BRAGBookGallery\Includes\Core\Setup::get_instance();
		$database = $setup->get_service( 'database' );

		// Create initial log entry
		$log_id = null;
		if ( $database ) {
			$log_id = $database->log_sync_operation( 'stage_2', 'started', 0, 0, '', 'manual' );
		}

		try {
			// Use new Chunked_Data_Sync
			$tablet = ! empty( $_POST['tablet'] ) && '1' === $_POST['tablet'];
			$sync   = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			$result = $sync->execute_stage_2( $tablet );

			if ( $result['success'] ) {
				// Update log entry
				if ( $database && $log_id ) {
					$items_processed = ( $result['procedure_count'] ?? 0 );
					$database->update_sync_log( $log_id, 'completed', $items_processed, 0, '' );
				}

				// Update last sync time
				update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
				update_option( 'brag_book_gallery_last_sync_status', 'success' );

				wp_send_json_success( $result );
			} else {
				// Update log entry
				if ( $database && $log_id ) {
					$database->update_sync_log( $log_id, 'failed', 0, 0, $result['message'] ?? 'Unknown error' );
				}

				update_option( 'brag_book_gallery_last_sync_status', 'error' );

				wp_send_json_error( $result );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'Stage 2 sync error: ' . $e->getMessage() );

			// Update log entry
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, $e->getMessage() );
			}

			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			wp_send_json_error( [
				'message' => $e->getMessage(),
				'stage'   => 2,
			] );
		}
	}

	/**
	 * Get the log row of the running Stage 3
	 *
	 * The browser runs Stage 3 in many small batches. While the saved state says
	 * that there is more to do, they share one row.
	 *
	 * @since 4.9.9
	 *
	 * @param object $database Database service.
	 * @return int|false Log row ID, false when it could not be written.
	 */
	private static function get_stage_3_log_id( object $database ): int|false {
		$log_id = (int) get_option( self::STAGE_3_LOG_OPTION, 0 );

		if ( $log_id > 0 && get_option( 'brag_book_stage3_state' ) ) {
			return $log_id;
		}

		$log_id = $database->log_sync_operation( 'stage_3', 'started', 0, 0, '', 'manual' );
		update_option( self::STAGE_3_LOG_OPTION, (int) $log_id, false );

		return $log_id;
	}

	/**
	 * Write the totals so far to the log row of Stage 3
	 *
	 * @since 4.9.9
	 *
	 * @param object $database Database service.
	 * @param int    $log_id   Log row ID.
	 * @param array  $result   Result of Chunked_Data_Sync::execute_stage_3().
	 * @return void
	 */
	private static function log_stage_3_batch( object $database, int $log_id, array $result ): void {
		$database->update_sync_log(
			$log_id,
			( $result['needs_continue'] ?? false ) ? 'started' : 'completed',
			$result['created_posts'] + $result['updated_posts'],
			$result['failed_cases'],
			''
		);
	}

	/**
	 * Handle Stage 3 sync request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_stage_3(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		// Release the PHP session lock immediately so concurrent status-poll AJAX requests
		// are not blocked waiting for this long-running handler to finish.
		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		// Get database instance for logging
		$setup = \BRAGBookGallery\Includes\Core\Setup::get_instance();
		$database = $setup->get_service( 'database' );

		// Create initial log entry
		$log_id = null;
		if ( $database ) {
			$log_id = self::get_stage_3_log_id( $database );
		}

		try {
			brag_book_log( 'AJAX: Starting Stage 3 handler' );

			// Use new Chunked_Data_Sync
			$sync = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			brag_book_log( 'AJAX: Chunked_Data_Sync instance created for Stage 3' );

			$result = $sync->execute_stage_3();
			brag_book_log( 'AJAX: Stage 3 execution completed' );

			if ( $result['success'] ) {
				// Update log entry
				if ( $database && $log_id ) {
					self::log_stage_3_batch( $database, $log_id, $result );
				}

				// Update last sync time
				update_option( 'brag_book_gallery_last_sync_time', current_time( 'mysql' ) );
				update_option( 'brag_book_gallery_last_sync_status', 'success' );

				// Report to BRAG book API when sync is complete (not continuing)
				$needs_continue = $result['needs_continue'] ?? false;
				if ( ! $needs_continue ) {
					// Save sync session ID for orphan detection
					update_option( 'brag_book_last_sync_session', $sync->get_sync_session_id(), false );

					$sync_api     = new Sync_Api();
					$cases_synced = ( $result['processed_cases'] ?? 0 );
					$failed_cases = ( $result['failed_cases'] ?? 0 );

					// Calculate execution time from Stage 1 start (stored as option for WP Engine compatibility)
					$sync_start        = get_option( 'brag_book_gallery_staged_sync_start' );
					$execution_time_ms = $sync_start ? ( time() - (int) $sync_start ) * 1000 : null;
					delete_option( 'brag_book_gallery_staged_sync_start' );

					// Determine status based on results
					$status  = ( $failed_cases > 0 ) ? Sync_Api::STATUS_PARTIAL : Sync_Api::STATUS_SUCCESS;
					$message = sprintf(
						'Staged sync completed: %d cases processed (%d created, %d updated, %d failed)',
						$cases_synced,
						$result['created_posts'] ?? 0,
						$result['updated_posts'] ?? 0,
						$failed_cases
					);

					$sync_api->report_sync(
						$status,
						[
							'cases_synced'      => $cases_synced,
							'cases_created'     => $result['created_posts'] ?? 0,
							'cases_updated'     => $result['updated_posts'] ?? 0,
							'execution_time_ms' => $execution_time_ms,
							'message'           => $message,
							'error_log'         => ! empty( $result['errors'] ) ? implode( "\n", $result['errors'] ) : '',
						]
					);
					brag_book_log( 'AJAX: Stage 3 - Reported ' . $status . ' to BRAG book API' );
				}

				wp_send_json_success( $result );
			} else {
				// Update log entry
				if ( $database && $log_id ) {
					$database->update_sync_log( $log_id, 'failed', 0, 0, $result['message'] ?? 'Unknown error' );
				}

				update_option( 'brag_book_gallery_last_sync_status', 'error' );

				// Report failure to BRAG book API
				$sync_api = new Sync_Api();
				$sync_api->report_sync(
					Sync_Api::STATUS_FAILED,
					[ 'message' => 'Stage 3 failed: ' . ( $result['message'] ?? 'Unknown error' ) ]
				);
				brag_book_log( 'AJAX: Stage 3 - Reported FAILED to BRAG book API' );

				wp_send_json_error( $result );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'Stage 3 sync Exception: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );

			// Update log entry
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, $e->getMessage() );
			}

			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			// Report failure to BRAG book API
			$sync_api = new Sync_Api();
			$sync_api->report_sync(
				Sync_Api::STATUS_FAILED,
				[
					'message'   => 'Stage 3 exception: ' . $e->getMessage(),
					'error_log' => $e->getTraceAsString(),
				]
			);

			wp_send_json_error( [
				'message' => $e->getMessage(),
				'stage'   => 3,
			] );
		} catch ( \Error $e ) {
			brag_book_log( 'Stage 3 sync Fatal Error: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );

			// Update log entry
			if ( $database && $log_id ) {
				$database->update_sync_log( $log_id, 'failed', 0, 0, 'Fatal error: ' . $e->getMessage() );
			}

			update_option( 'brag_book_gallery_last_sync_status', 'error' );

			// Report failure to BRAG book API
			$sync_api = new Sync_Api();
			$sync_api->report_sync(
				Sync_Api::STATUS_FAILED,
				[
					'message'   => 'Stage 3 fatal error: ' . $e->getMessage(),
					'error_log' => $e->getTraceAsString(),
				]
			);

			wp_send_json_error( [
				'message' => 'Fatal error: ' . $e->getMessage(),
				'stage'   => 3,
			] );
		}
	}

	/**
	 * Handle Stage 4: report provider and practice counts.
	 *
	 * Providers and practices are created during Stage 3 (per case). Stage 4 is a
	 * summary step, shown only when both features are enabled, that reports how
	 * many providers and practices the sync registry holds.
	 *
	 * @return void
	 * @since 4.6.0
	 */
	public static function handle_stage_4(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		if ( ! get_option( 'brag_book_gallery_enable_providers', false )
			|| ! get_option( 'brag_book_gallery_enable_practices', false ) ) {
			wp_send_json_error( 'Providers and Practices must both be enabled.' );
		}

		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		// Fetch each provider's practices from /v2/practices and create them.
		$sync   = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
		$result = $sync->execute_stage_4();

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result['message'] ?? 'Stage 4 failed' );
		}

		wp_send_json_success(
			[
				'providers_created' => $result['providers_processed'] ?? 0,
				'practices_created' => $result['practices_created'] ?? 0,
				'message'           => $result['message'] ?? '',
			]
		);
	}

	/**
	 * Handle check files request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_check_files(): void {
		brag_book_log( 'AJAX: handle_check_files called' );

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			brag_book_log( 'AJAX: Check files - Insufficient permissions' );
			wp_send_json_error( 'Insufficient permissions' );
		}

		try {
			brag_book_log( 'AJAX: About to create Chunked_Data_Sync instance' );

			// Check if class exists
			if ( ! class_exists( '\BRAGBookGallery\Includes\Sync\Chunked_Data_Sync' ) ) {
				brag_book_log( 'AJAX: Chunked_Data_Sync class does not exist!' );

				// Try to manually include the file
				$file_path = plugin_dir_path( dirname( __DIR__ ) ) . 'sync/class-chunked-data-sync.php';
				brag_book_log( 'AJAX: Attempting to include file: ' . $file_path );

				if ( file_exists( $file_path ) ) {
					require_once $file_path;
					brag_book_log( 'AJAX: File included manually' );
				} else {
					brag_book_log( 'AJAX: File not found at: ' . $file_path );
					wp_send_json_error( 'Chunked_Data_Sync class file not found' );
				}
			}

			$sync = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			brag_book_log( 'AJAX: Chunked_Data_Sync instance created' );

			$file_status = $sync->get_file_status();
			brag_book_log( 'AJAX: File status retrieved' );

			wp_send_json_success( $file_status );

		} catch ( \Exception $e ) {
			brag_book_log( 'Check files Exception: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );
			wp_send_json_error( $e->getMessage() );
		} catch ( \Error $e ) {
			brag_book_log( 'Check files Fatal Error: ' . $e->getMessage() );
			brag_book_log( 'Stack trace: ' . $e->getTraceAsString() );
			wp_send_json_error( 'Fatal error: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle get manifest preview request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_get_manifest_preview(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		try {
			$sync    = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			$preview = $sync->get_manifest_preview();
			wp_send_json_success( $preview );

		} catch ( \Exception $e ) {
			brag_book_log( 'Get manifest preview error: ' . $e->getMessage() );
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Handle get progress request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_get_progress(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		try {
			$sync     = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			$progress = $sync->get_stage_progress();

			if ( $progress === false ) {
				wp_send_json_success( [
					'active'  => false,
					'message' => 'No active sync'
				] );
			} else {
				wp_send_json_success( array_merge(
					[ 'active' => true ],
					$progress
				) );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'Get progress error: ' . $e->getMessage() );
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Handle delete file request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_delete_file(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		// Get the file type to delete
		$file = isset( $_POST['file'] ) ? sanitize_text_field( $_POST['file'] ) : '';

		if ( empty( $file ) ) {
			wp_send_json_error( 'No file specified' );
		}

		try {
			$sync       = new \BRAGBookGallery\Includes\Sync\Chunked_Data_Sync();
			$upload_dir = wp_upload_dir();
			// Use the correct sync directory path
			$sync_dir = $upload_dir['basedir'] . '/brag-book-gallery-sync/';

			// Get today's date string for file naming
			$date_string = current_time( 'Y-m-d' );

			$deleted_files = [];
			$errors        = [];

			switch ( $file ) {
				case 'sync_data':
					// Delete sync data JSON file (with date suffix)
					$sync_data_file = $sync_dir . 'sync-data-' . $date_string . '.json';
					if ( file_exists( $sync_data_file ) ) {
						if ( wp_delete_file( $sync_data_file ) ) {
							$deleted_files[] = 'sync-data-' . $date_string . '.json';
						} else {
							$errors[] = 'Failed to delete sync-data-' . $date_string . '.json';
						}
					} else {
						// Try to delete any sync-data files regardless of date
						$sync_data_files = glob( $sync_dir . 'sync-data-*.json' );
						if ( ! empty( $sync_data_files ) ) {
							foreach ( $sync_data_files as $sf ) {
								if ( wp_delete_file( $sf ) ) {
									$deleted_files[] = basename( $sf );
								} else {
									$errors[] = 'Failed to delete ' . basename( $sf );
								}
							}
						}
					}
					break;

				case 'manifest':
					// Delete manifest JSON file (with date suffix)
					$manifest_file = $sync_dir . 'manifest-' . $date_string . '.json';
					if ( file_exists( $manifest_file ) ) {
						if ( wp_delete_file( $manifest_file ) ) {
							$deleted_files[] = 'manifest-' . $date_string . '.json';
						} else {
							$errors[] = 'Failed to delete manifest-' . $date_string . '.json';
						}
					} else {
						// Try to delete any manifest files regardless of date
						$manifest_files = glob( $sync_dir . 'manifest-*.json' );
						if ( ! empty( $manifest_files ) ) {
							foreach ( $manifest_files as $mf ) {
								if ( wp_delete_file( $mf ) ) {
									$deleted_files[] = basename( $mf );
								} else {
									$errors[] = 'Failed to delete ' . basename( $mf );
								}
							}
						}
					}
					break;

				case 'all':
					// Delete all sync-related JSON files
					if ( is_dir( $sync_dir ) ) {
						// Delete all sync-data files
						$sync_data_files = glob( $sync_dir . 'sync-data-*.json' );
						if ( ! empty( $sync_data_files ) ) {
							foreach ( $sync_data_files as $sf ) {
								if ( wp_delete_file( $sf ) ) {
									$deleted_files[] = basename( $sf );
								} else {
									$errors[] = 'Failed to delete ' . basename( $sf );
								}
							}
						}

						// Delete all manifest files
						$manifest_files = glob( $sync_dir . 'manifest-*.json' );
						if ( ! empty( $manifest_files ) ) {
							foreach ( $manifest_files as $mf ) {
								if ( wp_delete_file( $mf ) ) {
									$deleted_files[] = basename( $mf );
								} else {
									$errors[] = 'Failed to delete ' . basename( $mf );
								}
							}
						}

						// Also check for cases JSON files
						$case_files = glob( $sync_dir . 'cases_*.json' );
						if ( ! empty( $case_files ) ) {
							foreach ( $case_files as $case_file ) {
								if ( wp_delete_file( $case_file ) ) {
									$deleted_files[] = basename( $case_file );
								} else {
									$errors[] = 'Failed to delete ' . basename( $case_file );
								}
							}
						}
					}
					break;

				default:
					wp_send_json_error( 'Invalid file type' );

					return;
			}

			// Clear related transients
			delete_transient( 'brag_book_gallery_sync_progress' );
			delete_transient( 'brag_book_gallery_manifest_preview' );

			// Prepare response
			if ( ! empty( $errors ) ) {
				wp_send_json_error( [
					'message' => 'Some files could not be deleted',
					'deleted' => $deleted_files,
					'errors'  => $errors
				] );
			} else if ( ! empty( $deleted_files ) ) {
				wp_send_json_success( [
					'message' => 'Files deleted successfully',
					'deleted' => $deleted_files
				] );
			} else {
				wp_send_json_success( [
					'message' => 'No files to delete',
					'deleted' => []
				] );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'Delete file error: ' . $e->getMessage() );
			wp_send_json_error( 'Error deleting files: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle clear Stage 3 status request
	 *
	 * @return void
	 * @since 3.3.0
	 */
	public static function handle_clear_stage3_status(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		try {
			// Delete the Stage 3 status option
			$deleted = delete_option( 'brag_book_stage3_last_run' );

			if ( $deleted ) {
				wp_send_json_success( [
					'message' => 'Stage 3 status cleared successfully'
				] );
			} else {
				wp_send_json_success( [
					'message' => 'No Stage 3 status to clear'
				] );
			}

		} catch ( \Exception $e ) {
			brag_book_log( 'Clear Stage 3 status error: ' . $e->getMessage() );
			wp_send_json_error( 'Error clearing Stage 3 status: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle orphan detection request
	 *
	 * Detects orphaned WordPress items that are no longer present in the API
	 * based on the last completed sync session.
	 *
	 * @since 4.3.3
	 * @return void
	 */
	public static function handle_detect_orphans(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		try {
			// Load sync data to get current API procedure IDs
			$sync = new Chunked_Data_Sync();

			if ( ! $sync->sync_data_exists() ) {
				wp_send_json_success( [
					'orphans' => [],
					'report'  => [ 'total' => 0, 'by_type' => [] ],
					'message' => 'No sync data found. Run a full sync first.',
				] );
				return;
			}

			$sync_data           = $sync->load_sync_data();
			$valid_procedure_ids = Orphan_Manager::extract_procedure_ids_from_sync_data( $sync_data );

			// Load manifest for case IDs (if exists)
			$valid_case_map = [];
			if ( $sync->manifest_exists() ) {
				$valid_case_map = $sync->load_manifest();
			}

			$setup    = \BRAGBookGallery\Includes\Core\Setup::get_instance();
			$database = $setup->get_service( 'database' );

			if ( ! $database ) {
				wp_send_json_error( 'Database service not available' );
				return;
			}

			$orphan_manager = new Orphan_Manager( $database );
			$orphans        = $orphan_manager->detect_orphans( $valid_procedure_ids, $valid_case_map );

			if ( empty( $orphans ) ) {
				wp_send_json_success( [
					'orphans' => [],
					'deleted' => 0,
					'report'  => [ 'total' => 0, 'by_type' => [] ],
					'message' => 'No orphaned items found',
				] );
				return;
			}

			// Auto-delete orphans immediately
			$delete_result = $orphan_manager->delete_orphaned_items( $orphans );
			$report        = $orphan_manager->generate_orphan_report( $orphans );

			// Build deletion reasons for display
			$reasons = [];
			foreach ( $delete_result['items'] as $item ) {
				$reasons[] = sprintf(
					'Deleted %s "%s" (API ID: %d, WP ID: %d) — no longer exists in the API',
					$item['item_type'],
					$item['name'],
					$item['api_id'],
					$item['wordpress_id']
				);
			}

			wp_send_json_success( [
				'orphans' => $orphans,
				'deleted' => $delete_result['deleted'],
				'errors'  => $delete_result['errors'],
				'reasons' => $reasons,
				'report'  => $report,
				'message' => sprintf(
					'Removed %d orphaned items that no longer exist in the API%s',
					$delete_result['deleted'],
					! empty( $delete_result['errors'] ) ? sprintf( ' (%d errors)', count( $delete_result['errors'] ) ) : ''
				),
			] );

		} catch ( \Exception $e ) {
			brag_book_log( 'Orphan detection error: ' . $e->getMessage() );
			wp_send_json_error( 'Error detecting orphans: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle orphan deletion request
	 *
	 * Deletes orphaned WordPress items and their sync registry entries.
	 *
	 * @since 4.3.3
	 * @return void
	 */
	public static function handle_delete_orphans(): void {
		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Insufficient permissions' );
		}

		// Verify nonce
		if ( ! check_ajax_referer( 'brag_book_gallery_sync', 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce' );
		}

		try {
			// Get orphan data from POST - expects JSON array of orphan objects
			$orphans_json = sanitize_text_field( wp_unslash( $_POST['orphans'] ?? '[]' ) );
			$orphans      = json_decode( $orphans_json, true );

			if ( ! is_array( $orphans ) || empty( $orphans ) ) {
				wp_send_json_error( 'No orphans provided for deletion' );
				return;
			}

			$setup    = \BRAGBookGallery\Includes\Core\Setup::get_instance();
			$database = $setup->get_service( 'database' );

			if ( ! $database ) {
				wp_send_json_error( 'Database service not available' );
				return;
			}

			$orphan_manager = new Orphan_Manager( $database );
			$result         = $orphan_manager->delete_orphaned_items( $orphans );

			wp_send_json_success( [
				'deleted' => $result['deleted'],
				'errors'  => $result['errors'],
				'items'   => $result['items'],
				'message' => sprintf(
					'Deleted %d orphaned items%s',
					$result['deleted'],
					! empty( $result['errors'] ) ? sprintf( ' (%d errors)', count( $result['errors'] ) ) : ''
				),
			] );

		} catch ( \Exception $e ) {
			brag_book_log( 'Orphan deletion error: ' . $e->getMessage() );
			wp_send_json_error( 'Error deleting orphans: ' . $e->getMessage() );
		}
	}

	/**
	 * Handle background sync execution via loopback HTTP request
	 *
	 * Called by the non-blocking loopback fired from handle_rest_trigger_sync().
	 * Authenticates via a single-use token (no user session available in a
	 * server-to-server loopback). Deletes the token immediately on use to
	 * prevent replay attacks, then executes the full sync via the registered
	 * WordPress action hook.
	 *
	 * @since 4.3.3
	 * @return void
	 */
	public static function handle_background_sync_execute(): void {
		$provided_token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
		$stored         = get_option( 'brag_book_gallery_bg_sync_token', null );

		// Validate: token must exist, not be expired, and match exactly.
		if (
			! $stored ||
			! is_array( $stored ) ||
			time() > ( $stored['expires'] ?? 0 ) ||
			! hash_equals( (string) ( $stored['token'] ?? '' ), $provided_token )
		) {
			brag_book_log( 'BRAG book Gallery: Background sync execute — invalid or expired token.' );
			wp_die( '', '', 403 );
		}

		// Delete the token immediately so it cannot be replayed.
		delete_option( 'brag_book_gallery_bg_sync_token' );

		brag_book_log( 'BRAG book Gallery: Background sync execute — token valid, starting sync.' );

		// Allow the sync to run to completion even if the HTTP client disconnects,
		// and give it up to 5 minutes of execution time.
		ignore_user_abort( true );
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		// Release the PHP session lock immediately so concurrent admin AJAX requests
		// (e.g. status polls) are not blocked for the duration of the sync.
		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		// Close the FastCGI connection so nginx considers this request complete.
		// The PHP-FPM worker continues running the sync in the background.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			header( 'Connection: close' );
			header( 'Content-Length: 0' );
			flush();
		}

		do_action( 'brag_book_gallery_rest_sync' );

		wp_die( '', '', 200 );
	}

	/**
	 * Handle a single Stage 3 batch request.
	 *
	 * Called via non-blocking admin-ajax loopback (nopriv) or by a logged-in
	 * request. Validates the batch token stored in options, closes the HTTP
	 * connection early, then executes the batch directly.
	 *
	 * @since 4.4.3
	 * @return void
	 */
	public static function handle_process_sync_batch(): void {
		$provided_token = sanitize_text_field( wp_unslash( $_POST['batch_token'] ?? '' ) );
		$stored_token   = get_option( 'brag_book_gallery_sync_batch_token', '' );

		if ( ! $stored_token || ! hash_equals( (string) $stored_token, $provided_token ) ) {
			brag_book_log( 'BRAG book Gallery: Process-batch request — invalid or stale token.' );
			wp_die( '', '', 403 );
		}

		ignore_user_abort( true );
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		if ( session_status() === PHP_SESSION_ACTIVE ) {
			session_write_close();
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			header( 'Connection: close' );
			header( 'Content-Length: 0' );
			flush();
		}

		try {
			self::execute_sync_batch( $provided_token );
		} catch ( \Throwable $e ) {
			brag_book_log( 'BRAG book Gallery: Fatal error in batch handler: ' . $e->getMessage() );
		}

		wp_die( '', '', 200 );
	}

	/**
	 * Execute one Stage 3 batch and dispatch the next (or finalize).
	 *
	 * Validates the token to prevent stale loopbacks from processing a batch
	 * that has already been handled by a later dispatch.
	 *
	 * @since 4.4.3
	 *
	 * @param string $batch_token Token issued when this batch was dispatched.
	 * @return void
	 */
	public static function execute_sync_batch( string $batch_token ): void {
		$stored_token = get_option( 'brag_book_gallery_sync_batch_token', '' );

		if ( ! $stored_token || ! hash_equals( (string) $stored_token, $batch_token ) ) {
			brag_book_log( 'BRAG book Gallery: Batch token mismatch — skipping (already processed or sync was cancelled).' );
			return;
		}

		$sync_context = get_option( 'brag_book_gallery_sync_context', [] );

		if ( get_option( 'brag_book_gallery_sync_stop_flag', false ) ) {
			brag_book_log( 'BRAG book Gallery: Stop flag set — aborting batch chain.' );
			self::finalize_sync( false, $sync_context, 0, 0, 0, 0, 'Sync cancelled by user.' );
			return;
		}

		try {
			$sync          = new Chunked_Data_Sync();
			$stage3_result = $sync->execute_stage_3();

			if ( ! $stage3_result['success'] ) {
				self::finalize_sync(
					false,
					$sync_context,
					0, 0, 0, 0,
					$stage3_result['message'] ?? 'Stage 3 batch failed.'
				);
				return;
			}

			$processed = (int) ( $stage3_result['processed_cases'] ?? 0 );
			$total     = (int) ( $stage3_result['total_cases'] ?? 0 );
			$created   = (int) ( $stage3_result['created_posts'] ?? 0 );
			$updated   = (int) ( $stage3_result['updated_posts'] ?? 0 );
			$failed    = (int) ( $stage3_result['failed_cases'] ?? 0 );

			if ( $stage3_result['needs_continue'] ?? false ) {
				self::fire_next_batch( $sync_context, $processed, $total );
			} else {
				self::finalize_sync( true, $sync_context, $created, $updated, $failed, $processed );
			}
		} catch ( \Exception $e ) {
			brag_book_log( 'BRAG book Gallery: Uncaught exception in batch execution: ' . $e->getMessage() );
			self::finalize_sync( false, $sync_context, 0, 0, 0, 0, $e->getMessage() );
		}
	}

	/**
	 * Generate a fresh batch token, persist context, and dispatch the next
	 * loopback request.
	 *
	 * Called by execute_sync_batch() when needs_continue is true, and by
	 * Sync_Page::execute_full_sync() to kick off the very first batch.
	 *
	 * @since 4.4.3
	 *
	 * @param array $sync_context Keys: log_id, sync_source, sync_started.
	 * @param int   $processed    Cases processed so far (progress display).
	 * @param int   $total        Total cases in the sync (progress display).
	 * @return void
	 */
	public static function fire_next_batch( array $sync_context, int $processed, int $total ): void {
		$batch_token = wp_generate_password( 32, false );

		update_option( 'brag_book_gallery_sync_batch_token', $batch_token, false );
		update_option( 'brag_book_gallery_sync_context', $sync_context, false );

		$percentage = ( $total > 0 )
			? min( 99, (int) round( 66 + ( $processed / $total ) * 33 ) )
			: 66;

		set_transient(
			'brag_book_stage_progress',
			[
				'current'    => $processed,
				'total'      => $total,
				'percentage' => $percentage,
				'message'    => $total > 0
					? "Stage 3: Processing cases ({$processed}/{$total})..."
					: 'Stage 3: Processing cases...',
				'timestamp'  => time(),
			],
			300
		);

		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => [
					'action'      => 'brag_book_gallery_process_sync_batch',
					'batch_token' => $batch_token,
				],
			]
		);

		brag_book_log( 'BRAG book Gallery: Batch dispatched — ' . $processed . '/' . $total . ' processed so far.' );
	}

	/**
	 * Finalize the sync after all Stage 3 batches complete (or on failure).
	 *
	 * Updates the database log, plugin sync settings, the active-sync status
	 * option, and reports the result to the BRAGBook API. Cleans up the
	 * batch-chain options so a subsequent sync starts cleanly.
	 *
	 * @since 4.4.3
	 *
	 * @param bool   $success      Whether the sync completed successfully.
	 * @param array  $sync_context Context persisted across the batch chain.
	 * @param int    $created      Posts created.
	 * @param int    $updated      Posts updated.
	 * @param int    $failed       Cases that failed.
	 * @param int    $processed    Total cases processed.
	 * @param string $error        Error message; empty string on success.
	 * @return void
	 */
	public static function finalize_sync(
		bool $success,
		array $sync_context,
		int $created,
		int $updated,
		int $failed,
		int $processed,
		string $error = ''
	): void {
		$log_id       = $sync_context['log_id'] ?? null;
		$sync_source  = (string) ( $sync_context['sync_source'] ?? 'rest_api' );
		$sync_started = (int) ( $sync_context['sync_started'] ?? time() );

		$setup    = \BRAGBookGallery\Includes\Core\Setup::get_instance();
		$database = $setup->get_service( 'database' );
		$sync_api = new Sync_Api();

		if ( $success ) {
			$db_status   = 'completed';
			$sync_status = 'success';
		} elseif ( $error ) {
			$db_status   = 'failed';
			$sync_status = 'error';
		} else {
			$db_status   = 'partial';
			$sync_status = 'partial';
		}

		if ( $database && $log_id ) {
			$database->update_sync_log( $log_id, $db_status, $processed, $failed, $error );
		}

		$settings                   = get_option( 'brag_book_gallery_sync_settings', [] );
		$settings['last_sync_time'] = current_time( 'mysql' );
		$settings['sync_status']    = $sync_status;
		update_option( 'brag_book_gallery_sync_settings', $settings );

		update_option( 'brag_book_gallery_last_sync_time', $settings['last_sync_time'] );
		update_option( 'brag_book_gallery_last_sync_status', $sync_status );
		update_option( 'brag_book_gallery_last_sync_source', $sync_source );

		$active_sync_prev = get_option( 'brag_book_gallery_active_sync', [] );
		update_option(
			'brag_book_gallery_active_sync',
			[
				'source'       => $sync_source,
				'started_at'   => is_array( $active_sync_prev ) ? ( $active_sync_prev['started_at'] ?? current_time( 'mysql' ) ) : current_time( 'mysql' ),
				'completed_at' => current_time( 'mysql' ),
				'status'       => $db_status,
				'message'      => $success
					? sprintf( 'Sync completed via %s: %d cases synced.', $sync_source, $created + $updated )
					: ( $error ?: 'Sync completed with partial results.' ),
				'cases_synced' => $created + $updated,
			]
		);

		$report_status  = $success ? Sync_Api::STATUS_SUCCESS : Sync_Api::STATUS_PARTIAL;
		$status_message = sprintf(
			'%s sync completed: %d processed (%d created, %d updated, %d failed)',
			ucfirst( $sync_source ),
			$processed,
			$created,
			$updated,
			$failed
		);

		$sync_api->report_sync(
			$report_status,
			[
				'cases_synced'      => $created + $updated,
				'cases_created'     => $created,
				'cases_updated'     => $updated,
				'execution_time_ms' => ( time() - $sync_started ) * 1000,
				'message'           => $status_message,
				'error_log'         => $failed > 0 ? "Failed cases: {$failed}" : '',
			]
		);

		delete_option( 'brag_book_gallery_sync_batch_token' );
		delete_option( 'brag_book_gallery_sync_context' );
		delete_option( 'brag_book_gallery_sync_stop_flag' );

		brag_book_log( sprintf(
			'BRAG book Gallery: Sync finalized (%s) — %d processed, %d created, %d updated, %d failed.',
			$db_status,
			$processed,
			$created,
			$updated,
			$failed
		) );
	}
}
