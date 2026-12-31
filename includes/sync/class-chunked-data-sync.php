<?php
/**
 * Chunked Data Sync Class
 *
 * Handles stage-based synchronization of data from the BRAG book API.
 * Stage 1: Fetch sidebar data and process procedures
 * Stage 2: Build case ID manifest
 * Stage 3: Process cases (future)
 *
 * @package    BRAGBookGallery
 * @subpackage Includes\Sync
 * @since      3.3.0
 */

declare( strict_types=1 );

namespace BRAGBookGallery\Includes\Sync;

use BRAGBookGallery\Includes\Core\Setup;
use BRAGBookGallery\Includes\Core\Trait_Api;
use BRAGBookGallery\Includes\Data\Database;
use BRAGBookGallery\Includes\Extend\Post_Types;
use BRAGBookGallery\Includes\Extend\Taxonomies;
use Exception;

// Exit if accessed directly.
if ( ! defined( 'WPINC' ) ) {
	die( 'Restricted Access' );
}

/**
 * Chunked Data Sync Class
 *
 * @since 3.3.0
 */
class Chunked_Data_Sync {
	use Trait_Api;

	/**
	 * Sync session ID
	 *
	 * @var string
	 */
	private string $sync_session_id;

	/**
	 * Database instance for sync registry operations
	 *
	 * @since 4.3.3
	 * @var Database|null
	 */
	private ?Database $database = null;

	/**
	 * Sync data directory path
	 *
	 * @var string
	 */
	private string $sync_dir;

	/**
	 * Today's date string (YYYY-MM-DD)
	 *
	 * @var string
	 */
	private string $date_string;

	/**
	 * Cached API token
	 *
	 * @var string
	 */
	private string $api_token = '';

	/**
	 * Cached website property ID
	 *
	 * @var int
	 */
	private int $property_id = 0;

	/**
	 * Cached Endpoints instance
	 *
	 * @var \BRAGBookGallery\Includes\REST\Endpoints|null
	 */
	private ?\BRAGBookGallery\Includes\REST\Endpoints $endpoints_instance = null;

	/**
	 * Provider IDs whose practices have already been fetched this run
	 *
	 * @var array<int, bool>
	 */
	private array $practices_synced_for_providers = array();

	/**
	 * Matches procedures of this sync to their existing terms.
	 *
	 * @since 4.9.9
	 * @var Procedure_Term_Sync
	 */
	private Procedure_Term_Sync $term_sync;

	/**
	 * Constructor
	 */
	public function __construct() {
		// Check for existing session in Stage 3 state (batched persistence)
		$state = get_option( 'brag_book_stage3_state', null );
		if ( $state && ! empty( $state['sync_session_id'] ) ) {
			$this->sync_session_id = $state['sync_session_id'];
		} else {
			$this->sync_session_id = uniqid( 'chunked_sync_', true );
		}

		$this->date_string = gmdate( 'Y-m-d' );
		$this->init_sync_directory();

		// Initialize database dependency
		try {
			$setup = Setup::get_instance();
			$db    = $setup->get_service( 'database' );
			if ( $db instanceof Database ) {
				$this->database = $db;
			}
		} catch ( \Exception $e ) {
			$this->debug_log( 'Chunked Sync: Could not initialize database for registry: ' . $e->getMessage() );
		}

		// Cache API token and property ID to avoid repeated DB reads per-call
		$tokens              = get_option( 'brag_book_gallery_api_token', [] );
		$this->api_token     = is_array( $tokens ) ? ( $tokens[0] ?? '' ) : (string) $tokens;
		$ids                 = get_option( 'brag_book_gallery_website_property_id', [] );
		$this->property_id   = is_array( $ids ) ? absint( $ids[0] ?? 0 ) : absint( $ids );
		$this->endpoints_instance = new \BRAGBookGallery\Includes\REST\Endpoints();
	}

	/**
	 * Get the current sync session ID
	 *
	 * @since 4.3.3
	 * @return string
	 */
	public function get_sync_session_id(): string {
		return $this->sync_session_id;
	}

	/**
	 * Get API token for registry operations
	 *
	 * @since 4.3.3
	 * @return string
	 */
	private function get_api_token(): string {
		return $this->api_token;
	}

	/**
	 * Get website property ID for registry operations
	 *
	 * @since 4.3.3
	 * @return int
	 */
	private function get_property_id(): int {
		return $this->property_id;
	}

	/**
	 * Initialize sync directory
	 *
	 * @return void
	 */
	private function init_sync_directory(): void {
		$upload_dir     = wp_upload_dir();
		$this->sync_dir = $upload_dir['basedir'] . '/brag-book-gallery-sync';

		// Create directory if it doesn't exist
		if ( ! file_exists( $this->sync_dir ) ) {
			wp_mkdir_p( $this->sync_dir );

			// Add .htaccess for security - allow JSON files but block directory listing
			$htaccess_file = $this->sync_dir . '/.htaccess';
			if ( ! file_exists( $htaccess_file ) ) {
				$htaccess_content = "Options -Indexes\n";
				$htaccess_content .= "Deny from all\n";
				file_put_contents( $htaccess_file, $htaccess_content );
			}
		}

		$this->debug_log( 'Chunked Sync: Initialized sync directory: ' . $this->sync_dir );
	}

	/**
	 * Get the newest file path for today with the given name prefix
	 *
	 * File names carry a time suffix so every sync writes a new URL and
	 * browser/CDN caches never serve a stale copy. Falls back to a fresh
	 * timestamped path when none exists yet.
	 *
	 * @param string $prefix File name prefix, e.g. "manifest".
	 *
	 * @return string
	 */
	private function get_latest_file( string $prefix ): string {
		$existing = $this->list_timestamped_files( $prefix, $this->date_string );
		if ( ! empty( $existing ) ) {
			sort( $existing );
			return end( $existing );
		}

		return $this->new_file_path( $prefix );
	}

	/**
	 * List files named "{prefix}-YYYY-MM-DD-HHMMSS.json"
	 *
	 * The strict pattern skips the differently named sync-data files written
	 * by Data_Sync in the same directory.
	 *
	 * @param string $prefix File name prefix.
	 * @param string $date   Optional YYYY-MM-DD to limit to one day.
	 *
	 * @return string[]
	 */
	private function list_timestamped_files( string $prefix, string $date = '' ): array {
		$date_glob = $date !== '' ? $date : '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]';

		return glob( $this->sync_dir . '/' . $prefix . '-' . $date_glob . '-[0-9][0-9][0-9][0-9][0-9][0-9].json' ) ?: [];
	}

	/**
	 * Human-readable date and time for a sync file, taken from its name
	 *
	 * Falls back to the plain date for old date-only names.
	 *
	 * @param string $file_path Full file path.
	 *
	 * @return string e.g. "2026-10-20 14:30:05 UTC"
	 */
	private function get_file_label( string $file_path ): string {
		if ( preg_match( '/-(\d{4}-\d{2}-\d{2})-(\d{2})(\d{2})(\d{2})\.json$/', $file_path, $m ) ) {
			return sprintf( '%s %s:%s:%s UTC', $m[1], $m[2], $m[3], $m[4] );
		}

		return $this->date_string;
	}

	/**
	 * Build a new timestamped file path
	 *
	 * @param string $prefix File name prefix.
	 *
	 * @return string
	 */
	private function new_file_path( string $prefix ): string {
		return $this->sync_dir . '/' . $prefix . '-' . $this->date_string . '-' . gmdate( 'His' ) . '.json';
	}

	/**
	 * Write data to a new timestamped file and remove superseded ones,
	 * including the old date-only names (e.g. manifest-2026-10-20.json)
	 *
	 * @param string $prefix File name prefix.
	 * @param array  $data   Data to encode.
	 *
	 * @return void
	 * @throws Exception If the write fails.
	 */
	private function save_timestamped_file( string $prefix, array $data ): void {
		$legacy        = glob( $this->sync_dir . '/' . $prefix . '-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].json' ) ?: [];
		$previous      = array_merge( $this->list_timestamped_files( $prefix ), $legacy );
		$file_path     = $this->new_file_path( $prefix );
		$bytes_written = file_put_contents( $file_path, wp_json_encode( $data ) );

		if ( $bytes_written === false ) {
			throw new Exception( 'Failed to save ' . esc_html( $prefix ) . ' to file' );
		}

		foreach ( $previous as $old_file ) {
			if ( $old_file !== $file_path ) {
				wp_delete_file( $old_file );
			}
		}
	}

	/**
	 * Get sync data file path for today
	 *
	 * @return string
	 */
	private function get_sync_data_file(): string {
		return $this->get_latest_file( 'sync-data' );
	}

	/**
	 * Get manifest file path for today
	 *
	 * @return string
	 */
	private function get_manifest_file(): string {
		return $this->get_latest_file( 'manifest' );
	}

	/**
	 * Check if sync data file exists for today
	 *
	 * @return bool
	 */
	public function sync_data_exists(): bool {
		return file_exists( $this->get_sync_data_file() );
	}

	/**
	 * Check if manifest file exists for today
	 *
	 * @return bool
	 */
	public function manifest_exists(): bool {
		return file_exists( $this->get_manifest_file() );
	}

	/**
	 * Get file status for all stages
	 *
	 * @return array
	 */
	public function get_file_status(): array {
		$upload_dir = wp_upload_dir();
		$base_url   = $upload_dir['baseurl'] . '/brag-book-gallery-sync';

		$result = array(
			'sync_data'     => array(
				'exists' => $this->sync_data_exists(),
				'path'   => $this->get_sync_data_file(),
				'date'   => $this->get_file_label( $this->get_sync_data_file() ),
			),
			'manifest'      => array(
				'exists' => $this->manifest_exists(),
				'path'   => $this->get_manifest_file(),
				'date'   => $this->get_file_label( $this->get_manifest_file() ),
			),
			'stage3_status' => $this->get_stage3_status(),
		);

		// Add URLs for existing files
		if ( $result['sync_data']['exists'] ) {
			$result['sync_data']['url'] = $base_url . '/' . basename( $this->get_sync_data_file() );
		}

		if ( $result['manifest']['exists'] ) {
			$result['manifest']['url'] = $base_url . '/' . basename( $this->get_manifest_file() );
		}

		return $result;
	}

	/**
	 * Execute Stage 1: Fetch sidebar data and process procedures
	 *
	 * @return array Result with success status and details
	 */
	public function execute_stage_1(): array {

		try {
			// Step 1: Check if sync data file exists for today.
			if ( $this->sync_data_exists() ) {
				$sidebar_data = $this->load_sync_data();
			} else {
				$sidebar_data = $this->fetch_and_save_sidebar_data();
			}

			// Step 2: Process procedures from the data.
			$result = $this->process_procedures_from_data( $sidebar_data );

			return array(
				'success'            => true,
				'stage'              => 1,
				'file_created'       => ! $this->sync_data_exists(),
				'procedures_created' => $result['created'],
				'procedures_updated' => $result['updated'],
				'total_procedures'   => $result['total'],
				'categories_synced'  => $result['categories_synced'],
				'procedures_synced'  => $result['procedures_synced'],
				'message'            => 'Stage 1 completed: Procedures processed',
			);

		} catch ( Exception $e ) {
			return array(
				'success' => false,
				'stage'   => 1,
				'error'   => $e->getMessage(),
				'message' => 'Stage 1 failed: ' . $e->getMessage(),
			);
		}
	}

	/**
	 * Fetch sidebar data from API and save to file
	 *
	 * @return array Sidebar data
	 * @throws Exception If API request fails
	 */
	private function fetch_and_save_sidebar_data(): array {

		// Get API configuration
		$api_tokens = get_option( 'brag_book_gallery_api_token', [] );

		if ( empty( $api_tokens ) || empty( $api_tokens[0] ) ) {
			throw new Exception( 'No API tokens configured' );
		}

		$valid_tokens = array_filter( $api_tokens, function ( $token ) {
			return ! empty( $token );
		} );

		if ( empty( $valid_tokens ) ) {
			throw new Exception( 'No valid API tokens found' );
		}

		// Build API request
		$api_base_url = $this->get_api_base_url();
		$endpoint     = '/api/plugin/v2/terms';
		$full_url     = $api_base_url . $endpoint;

		// Make GET request with Bearer token authentication
		$response = wp_remote_get(
			$full_url,
			array(
				'timeout'   => 30,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $valid_tokens[0],
					'Accept'        => 'application/json',
				),
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( 'API request failed: ' . esc_html( $response->get_error_message() ) );
		}

		$response_code = wp_remote_retrieve_response_code( $response );

		if ( $response_code !== 200 ) {
			throw new Exception( 'API returned error status: ' . esc_html( $response_code ) );
		}

		$response_body = wp_remote_retrieve_body( $response );
		$data          = json_decode( $response_body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new Exception( 'Invalid JSON response: ' . esc_html( json_last_error_msg() ) );
		}

		if ( ! isset( $data['data']['terms'] ) || ! is_array( $data['data']['terms'] ) ) {
			throw new Exception( 'API returned unexpected response structure (missing data.terms key)' );
		}

		// Save to file
		$this->save_timestamped_file( 'sync-data', $data );

		return $data;
	}

	/**
	 * Load sync data from file
	 *
	 * @return array Sync data
	 * @throws Exception If file cannot be read
	 */
	public function load_sync_data(): array {
		$file_path = $this->get_sync_data_file();

		if ( ! file_exists( $file_path ) ) {
			throw new Exception( 'Sync data file does not exist' );
		}

		$json_content = file_get_contents( $file_path );
		if ( $json_content === false ) {
			throw new Exception( 'Failed to read sync data file' );
		}

		$data = json_decode( $json_content, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new Exception( 'Invalid JSON in sync data file: ' . esc_html( json_last_error_msg() ) );
		}

		return $data;
	}

	/**
	 * Process procedures from sidebar data
	 *
	 * @param array $sidebar_data Sidebar API data
	 *
	 * @return array Processing results
	 */
	private function process_procedures_from_data( array $sidebar_data ): array {
		$categories_created  = 0;
		$categories_updated  = 0;
		$procedures_created  = 0;
		$procedures_updated  = 0;

		$terms = $sidebar_data['data']['terms'] ?? [];
		if ( empty( $terms ) ) {
			return [
				'created'             => 0,
				'updated'             => 0,
				'total'               => 0,
				'categories_synced'   => 0,
				'procedures_synced'   => 0,
			];
		}

		// Ensure taxonomy is registered
		if ( ! taxonomy_exists( Taxonomies::TAXONOMY_PROCEDURES ) ) {
			$this->debug_log( 'Chunked Sync: Procedures taxonomy not registered, attempting to register' );
			$taxonomies = new Taxonomies();
			$taxonomies->register_procedures_taxonomy();
		}

		$this->term_sync = new Procedure_Term_Sync( $terms );

		foreach ( $terms as $category_index => $category ) {

			// Process parent category — pass its position in the terms array as the order.
			$parent_result = $this->create_or_update_procedure( $category, null, $category_index );

			if ( $parent_result['created'] ) {
				$categories_created++;
			} else {
				$categories_updated++;
			}

			$parent_term_id = $parent_result['term_id'];

			// Process child procedures — pass each procedure's position within the
			// category's procedures array as its order.
			if ( ! empty( $category['procedures'] ) ) {
				foreach ( $category['procedures'] as $procedure_index => $procedure ) {
					$child_result = $this->create_or_update_procedure( $procedure, $parent_term_id, $procedure_index );
					if ( $child_result['created'] ) {
						$procedures_created++;
					} else {
						$procedures_updated++;
					}
				}
			}
		}

		$total_categories = $categories_created + $categories_updated;
		$total_procedures = $procedures_created + $procedures_updated;

		return [
			'created'           => $categories_created + $procedures_created,
			'updated'           => $categories_updated + $procedures_updated,
			'total'             => $total_categories + $total_procedures,
			'categories_synced' => $total_categories,
			'procedures_synced' => $total_procedures,
		];
	}

	/**
	 * Create or update a procedure term
	 *
	 * @param array    $data      Procedure data
	 * @param int|null $parent_id Parent term ID
	 * @param int      $order     Position in the API terms/procedures array (0-based)
	 *
	 * @return array Operation result
	 */
	private function create_or_update_procedure( array $data, ?int $parent_id = null, int $order = 0 ): array {
		$slug = $data['slug'] ?? sanitize_title( $data['name'] );
		$name = $data['name'];

		// Set term description to shortcode for procedure view
		$term_description = '[brag_book_gallery view="procedure"]';

		// Check if term already exists
		$existing_term = $this->term_sync->find_term( $data, $parent_id );

		if ( $existing_term ) {
			// Update existing term
			$term_id = $existing_term->term_id;
			wp_update_term( $term_id, Taxonomies::TAXONOMY_PROCEDURES, [
				'name'        => $name,
				'description' => $term_description,
				'parent'      => $parent_id ?? 0,
			] );
			$created = false;
		} else {
			// Create new term
			$inserted = wp_insert_term( $name, Taxonomies::TAXONOMY_PROCEDURES, [
				'description' => $term_description,
				'slug'        => $slug,
				'parent'      => $parent_id ?? 0,
			] );

			if ( is_wp_error( $inserted ) ) {
				throw new Exception( 'Failed to create term: ' . esc_html( $inserted->get_error_message() ) );
			}

			$term_id = $inserted['term_id'];
			$created = true;
		}

		// Update term meta
		if ( ! empty( $data['id'] ) ) {
			update_term_meta( $term_id, 'procedure_id', $data['id'] );
		}

		$nudity = isset( $data['nudity'] ) && $data['nudity'] ? 'true' : 'false';
		update_term_meta( $term_id, 'nudity', $nudity );

		if ( isset( $data['description'] ) ) {
			update_term_meta( $term_id, 'brag_book_gallery_details', wp_kses_post( $data['description'] ) );
		}

		// Handle both category totalCases and procedure caseCount
		$case_count = $data['totalCases'] ?? $data['caseCount'] ?? null;
		if ( $case_count !== null ) {
			update_term_meta( $term_id, 'total_cases', absint( $case_count ) );
		}

		// Store the display order so the sidebar, gallery, and tiles views sort
		// terms in the same order as the BRAGBook application. Applied to both
		// parent categories and child procedures using their manifest position.
		update_term_meta( $term_id, 'procedure_order', $order );

		// Register in sync registry
		if ( $this->database && ! empty( $data['id'] ) ) {
			$this->database->upsert_registry_item(
				'procedure',
				(int) $data['id'],
				$term_id,
				'term',
				$this->get_api_token(),
				$this->get_property_id(),
				$this->sync_session_id
			);
		}

		return [
			'term_id' => $term_id,
			'name'    => $name,
			'slug'    => $slug,
			'created' => $created,
		];
	}

	/**
	 * Execute Stage 2: Build case ID manifest
	 *
	 * @return array Result with success status and details
	 */
	public function execute_stage_2( bool $tablet = false ): array {
		$this->debug_log( 'Chunked Sync: Starting Stage 2 - Build case ID manifest' . ( $tablet ? ' (tablet mode)' : '' ) );

		try {
			// Check if sync data exists (required for Stage 2)
			if ( ! $this->sync_data_exists() ) {
				throw new Exception( 'Stage 1 must be completed first (sync data file not found)' );
			}

			// Check if manifest already exists for today
			if ( $this->manifest_exists() ) {
				$this->debug_log( 'Chunked Sync: Manifest file already exists for today' );
				$manifest   = $this->load_manifest();
				$case_count = $this->count_cases_in_manifest( $manifest );

				return array(
					'success'         => true,
					'stage'           => 2,
					'file_exists'     => true,
					'procedure_count' => count( $manifest ),
					'case_count'      => $case_count,
					'message'         => 'Manifest already exists for today',
				);
			}

			// Load sync data
			$sidebar_data = $this->load_sync_data();

			// Build manifest
			$manifest = $this->build_case_manifest( $sidebar_data, $tablet );

			// Save manifest
			$this->save_manifest( $manifest );

			$case_count = $this->count_cases_in_manifest( $manifest );

			// Clear progress tracking
			$this->clear_stage_progress();

			$this->debug_log( 'Chunked Sync: Stage 2 completed successfully' );

			return [
				'success'         => true,
				'stage'           => 2,
				'file_created'    => true,
				'procedure_count' => count( $manifest ),
				'case_count'      => $case_count,
				'message'         => 'Stage 2 completed: Manifest created',
			];

		} catch ( Exception $e ) {
			// Clear progress on error
			$this->clear_stage_progress();

			$this->debug_log( 'Chunked Sync: Stage 2 failed: ' . $e->getMessage() );

			return [
				'success' => false,
				'stage'   => 2,
				'error'   => $e->getMessage(),
				'message' => 'Stage 2 failed: ' . $e->getMessage(),
			];
		}
	}

	/**
	 * Build case manifest from sidebar data
	 *
	 * @param array $sidebar_data Sidebar data
	 *
	 * @return array Manifest data
	 */
	private function build_case_manifest( array $sidebar_data, bool $tablet = false ): array {
		$manifest = [];

		if ( empty( $sidebar_data['data']['terms'] ) ) {
			$this->debug_log( 'Chunked Sync: No terms found in sidebar_data' );

			return $manifest;
		}

		// Extract all procedures with their IDs and case counts
		$procedures       = $this->extract_procedures_from_sidebar( $sidebar_data );
		$total_procedures = count( $procedures );

		$this->debug_log( 'Chunked Sync: Found ' . $total_procedures . ' procedures to process for manifest' );

		// Update progress tracking
		$this->update_stage_progress( 0, $total_procedures, 'Starting manifest creation...' );

		$processed         = 0;
		$total_cases_found = 0;

		foreach ( $procedures as $procedure ) {
			if ( empty( $procedure['ids'] ) || ( $procedure['caseCount'] ?? 0 ) <= 0 ) {
				$processed ++;
				continue;
			}

			$procedure_name = $procedure['name'];
			$procedure_ids  = $procedure['ids'];
			$case_count     = $procedure['caseCount'];

			$this->debug_log( "Chunked Sync: Processing procedure '{$procedure_name}' with {$case_count} expected cases" );

			// Update progress
			$this->update_stage_progress( $processed, $total_procedures, "Processing: {$procedure_name}" );

			// Process each procedure ID
			foreach ( $procedure_ids as $procedure_id ) {
				// Skip invalid procedure IDs (0, null, empty)
				if ( empty( $procedure_id ) || $procedure_id === 0 || $procedure_id === '0' ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
					$this->debug_log( "Chunked Sync: Skipping invalid procedure ID: " . var_export( $procedure_id, true ) . " for procedure '{$procedure_name}'" );
					continue;
				}

				try {
					$case_ids = $this->fetch_all_case_ids_for_procedure( intval( $procedure_id ), $tablet );

					if ( ! empty( $case_ids ) ) {
						// Ensure case_ids is a sequential array of IDs, not an associative array
						if ( is_array( $case_ids ) ) {
							// If it's an associative array, extract just the values
							$case_ids = array_values( $case_ids );
							// Ensure all values are integers
							$case_ids = array_map( 'intval', $case_ids );
						}

						$manifest[ $procedure_id ] = $case_ids;
						$case_count_actual         = count( $case_ids );
						$total_cases_found         += $case_count_actual;
						$this->debug_log( "Chunked Sync: Added {$case_count_actual} cases for procedure ID {$procedure_id} ('{$procedure_name}')" );
					} else {
						$this->debug_log( "Chunked Sync: No cases found for procedure ID {$procedure_id} ('{$procedure_name}')" );
					}
				} catch ( Exception $e ) {
					$this->debug_log( "Chunked Sync: ERROR fetching cases for procedure ID {$procedure_id}: " . $e->getMessage() );
					// Continue with next procedure instead of failing completely
				}
			}

			$processed ++;

			// Update progress with case count
			$this->update_stage_progress( $processed, $total_procedures, "Processed: {$procedure_name} - Total cases so far: {$total_cases_found}" );
		}

		$this->debug_log( "Chunked Sync: Manifest creation complete. Total procedures: " . count( $manifest ) . ", Total cases: {$total_cases_found}" );

		return $manifest;
	}

	/**
	 * Extract procedures from sidebar data
	 *
	 * @param array $sidebar_data Sidebar data
	 *
	 * @return array Procedures with IDs and case counts
	 */
	private function extract_procedures_from_sidebar( array $sidebar_data ): array {
		$procedures = [];
		$terms      = $sidebar_data['data']['terms'] ?? [];

		foreach ( $terms as $category ) {
			if ( ! empty( $category['procedures'] ) ) {
				foreach ( $category['procedures'] as $procedure ) {
					if ( ! empty( $procedure['id'] ) && ! empty( $procedure['caseCount'] ) ) {
						$procedures[] = [
							'name'      => $procedure['name'] ?? 'Unknown',
							'ids'       => [ (int) $procedure['id'] ],
							'caseCount' => $procedure['caseCount'],
						];

						$this->debug_log( "Chunked Sync: Procedure '{$procedure['name']}' has ID: {$procedure['id']}" );
					}
				}
			}
		}

		return $procedures;
	}

	/**
	 * Fetch all case IDs for a specific procedure
	 *
	 * @param int $procedure_id Procedure ID
	 *
	 * @return array Case IDs
	 */
	private function fetch_all_case_ids_for_procedure( int $procedure_id, bool $tablet = false ): array {
		$all_case_ids = [];
		$page         = 1;
		$limit        = 50;

		$this->debug_log( "Chunked Sync: Fetching case IDs for procedure {$procedure_id}" );

		while ( true ) {
			try {
				$result = $this->fetch_case_ids_with_count( $procedure_id, $page, $limit, $tablet );

				if ( empty( $result['case_ids'] ) ) {
					break;
				}

				$all_case_ids = array_merge( $all_case_ids, $result['case_ids'] );
				$this->debug_log( "Chunked Sync: Page {$page} returned " . count( $result['case_ids'] ) . " case IDs" );

				// Check pagination metadata to see if there are more pages
				$pagination = $result['pagination'];
				if ( ! $pagination || ! ( $pagination['hasNext'] ?? false ) ) {
					break;
				}

				$page++;

			} catch ( Exception $e ) {
				$this->debug_log( "Chunked Sync: Failed to fetch page {$page} for procedure {$procedure_id}: " . $e->getMessage() );
				break;
			}
		}

		// Remove duplicates and ensure sequential array
		$all_case_ids = array_unique( $all_case_ids );
		$all_case_ids = array_values( $all_case_ids );

		$this->debug_log( "Chunked Sync: Total of " . count( $all_case_ids ) . " unique case IDs for procedure {$procedure_id}" );

		return $all_case_ids;
	}

	/**
	 * Fetch case IDs for a procedure with pagination
	 *
	 * @since 3.3.0
	 * @param int $procedure_id Procedure ID
	 * @param int $page Page number for pagination
	 * @param int $limit Number of items per page
	 * @return array Case IDs and pagination info
	 * @throws Exception If API request fails
	 */
	private function fetch_case_ids_with_count( int $procedure_id, int $page = 1, int $limit = 50, bool $tablet = false ): array {
		if ( empty( $this->api_token ) || $this->property_id <= 0 ) {
			throw new Exception( 'Invalid API configuration' );
		}

		$response = $this->endpoints_instance->get_cases_v2(
			$this->api_token,
			$this->property_id,
			$procedure_id,
			$page,
			$limit,
			null,
			null,
			null,
			$tablet
		);

		if ( ! $response || ! isset( $response['data']['cases'] ) ) {
			return [ 'case_ids' => [], 'pagination' => null ];
		}

		// Extract case IDs (procedure-specific 'id' field, not 'caseId')
		$case_ids = [];
		foreach ( $response['data']['cases'] as $case ) {
			if ( isset( $case['id'] ) ) {
				$case_ids[] = intval( $case['id'] );
			}
		}

		return [
			'case_ids'   => $case_ids,
			'pagination' => $response['data']['pagination'] ?? null,
		];
	}

	/**
	 * Save manifest to file
	 *
	 * @param array $manifest Manifest data
	 *
	 * @return void
	 * @throws Exception If save fails
	 */
	private function save_manifest( array $manifest ): void {
		$this->save_timestamped_file( 'manifest', $manifest );

		$this->debug_log( 'Chunked Sync: Saved manifest to file: ' . basename( $this->get_manifest_file() ) );
	}

	/**
	 * Load manifest from file
	 *
	 * @return array Manifest data
	 * @throws Exception If file cannot be read
	 */
	public function load_manifest(): array {
		$file_path = $this->get_manifest_file();

		if ( ! file_exists( $file_path ) ) {
			throw new Exception( 'Manifest file does not exist' );
		}

		$json_content = file_get_contents( $file_path );
		if ( $json_content === false ) {
			throw new Exception( 'Failed to read manifest file' );
		}

		$data = json_decode( $json_content, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new Exception( 'Invalid JSON in manifest file: ' . esc_html( json_last_error_msg() ) );
		}

		return $data;
	}

	/**
	 * Count total cases in manifest
	 *
	 * @param array $manifest Manifest data
	 *
	 * @return int Total case count
	 */
	private function count_cases_in_manifest( array $manifest ): int {
		$count = 0;
		foreach ( $manifest as $case_ids ) {
			$count += count( $case_ids );
		}

		return $count;
	}

	/**
	 * Get manifest preview (for UI display)
	 *
	 * @param int $limit Maximum number of procedures to show
	 *
	 * @return array Preview data
	 */
	public function get_manifest_preview( int $limit = 5 ): array {
		try {
			if ( ! $this->manifest_exists() ) {
				return [
					'exists'  => false,
					'message' => 'No manifest file exists for today',
				];
			}

			$manifest         = $this->load_manifest();
			$total_procedures = count( $manifest );
			$total_cases      = $this->count_cases_in_manifest( $manifest );

			// Get preview of first few procedures
			$preview = [];
			$count   = 0;
			foreach ( $manifest as $procedure_id => $case_ids ) {
				if ( $count >= $limit ) {
					break;
				}
				$preview[ $procedure_id ] = [
					'case_count' => count( $case_ids ),
					'sample_ids' => array_slice( $case_ids, 0, 3 ),
				];
				$count ++;
			}

			return [
				'exists'           => true,
				'date'             => $this->get_file_label( $this->get_manifest_file() ),
				'total_procedures' => $total_procedures,
				'total_cases'      => $total_cases,
				'preview'          => $preview,
			];

		} catch ( Exception $e ) {
			return [
				'exists' => false,
				'error'  => $e->getMessage(),
			];
		}
	}

	/**
	 * Execute Stage 3: Process cases from manifest
	 *
	 * @param int $batch_size Number of cases to process per chunk (default 20)
	 *
	 * @return array Result with success status and details
	 */
	public function execute_stage_3( int $batch_size = 10 ): array {
		$this->debug_log( 'Chunked Sync: Starting Stage 3 - Process cases from manifest (batch size: ' . $batch_size . ')' );

		// Increase memory limit and time limit for processing
		@ini_set( 'memory_limit', '512M' ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 180 ); // 3 minutes per chunk // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

		try {
			// Check if manifest exists (required for Stage 3)
			if ( ! $this->manifest_exists() ) {
				throw new Exception( 'Stage 2 must be completed first (manifest file not found)' );
			}

			// Load the manifest
			$manifest = $this->load_manifest();
			if ( empty( $manifest ) ) {
				throw new Exception( 'Manifest is empty - no cases to process' );
			}

			// Check for existing state to resume from
			$state = get_option( 'brag_book_stage3_state', null );
			if ( $state ) {
				$this->debug_log( 'Chunked Sync: Resuming Stage 3 from saved state' );
				$result = $this->process_batch_from_state( $state, $manifest, $batch_size );
			} else {
				// Start fresh processing
				$this->debug_log( 'Chunked Sync: Starting fresh Stage 3 processing' );
				$result = $this->process_batch_from_manifest( $manifest, $batch_size );
			}

			// Check if we need to continue processing
			if ( $result['needs_continue'] ?? false ) {
				$this->debug_log( 'Chunked Sync: Stage 3 needs to continue - ' . $result['processed_cases'] . '/' . $result['total_cases'] . ' processed' );
				return [
					'success'         => true,
					'stage'           => 3,
					'needs_continue'  => true,
					'message'         => sprintf(
						'Processing batch: %d/%d cases completed',
						$result['processed_cases'],
						$result['total_cases']
					),
					'created_posts'   => $result['created_posts'],
					'updated_posts'   => $result['updated_posts'],
					'failed_cases'    => $result['failed_cases'],
					'processed_cases' => $result['processed_cases'],
					'total_cases'     => $result['total_cases'],
					'progress'        => round( ( $result['processed_cases'] / $result['total_cases'] ) * 100 ),
				];
			}

			// Processing complete
			$this->debug_log( 'Chunked Sync: Stage 3 completed successfully' );

			// Store completion status for display
			$completion_status = [
				'completed_at'    => current_time( 'mysql' ),
				'total_cases'     => $result['total_cases'] ?? 0,
				'processed_cases' => $result['processed_cases'] ?? 0,
				'created_posts'   => $result['created_posts'] ?? 0,
				'updated_posts'   => $result['updated_posts'] ?? 0,
				'failed_cases'    => $result['failed_cases'] ?? 0,
				'errors'          => ! empty( $result['errors'] ) ? array_slice( $result['errors'], 0, 5 ) : [],
			];
			update_option( 'brag_book_stage3_last_run', $completion_status, false );

			// Clear any saved state on completion
			delete_option( 'brag_book_stage3_state' );

			// Clear progress tracking
			$this->clear_stage_progress();

			// Force garbage collection before returning to free memory
			if ( function_exists( 'gc_collect_cycles' ) ) {
				gc_collect_cycles();
			}

			// Return minimal response to avoid memory issues
			return [
				'success'         => true,
				'stage'           => 3,
				'needs_continue'  => false,
				'message'         => sprintf(
					'Stage 3 completed: %d cases processed (%d created, %d updated, %d failed)',
					$result['processed_cases'] ?? 0,
					$result['created_posts'] ?? 0,
					$result['updated_posts'] ?? 0,
					$result['failed_cases'] ?? 0
				),
				'created_posts'   => $result['created_posts'] ?? 0,
				'updated_posts'   => $result['updated_posts'] ?? 0,
				'failed_cases'    => $result['failed_cases'] ?? 0,
				'processed_cases' => $result['processed_cases'] ?? 0,
				'total_cases'     => $result['total_cases'] ?? 0,
			];

		} catch ( Exception $e ) {
			// Clear progress on error
			$this->clear_stage_progress();
			delete_option( 'brag_book_stage3_state' );

			$this->debug_log( 'Chunked Sync: Stage 3 failed: ' . $e->getMessage() );

			return [
				'success' => false,
				'stage'   => 3,
				'error'   => $e->getMessage(),
				'message' => 'Stage 3 failed: ' . $e->getMessage(),
			];
		}
	}

	/**
	 * Update stage progress for frontend polling
	 *
	 * @param int $current Current item being processed
	 * @param int $total Total items to process
	 * @param string $message Progress message
	 *
	 * @return void
	 */
	private function update_stage_progress( int $current, int $total, string $message = '' ): void {
		$progress = [
			'current'    => $current,
			'total'      => $total,
			'percentage' => $total > 0 ? round( ( $current / $total ) * 100 ) : 0,
			'message'    => $message,
			'timestamp'  => time(),
		];

		// Store in transient for frontend polling
		set_transient( 'brag_book_stage_progress', $progress, 300 ); // 5 minute expiry

		// Also log for debugging
		if ( ! empty( $message ) ) {
			$this->debug_log( "Chunked Sync Progress: [{$current}/{$total}] {$message}" );
		}
	}

	/**
	 * Get current stage progress
	 *
	 * @return array|false Progress data or false if not available
	 */
	public function get_stage_progress() {
		return get_transient( 'brag_book_stage_progress' );
	}

	/**
	 * Clear stage progress
	 *
	 * @return void
	 */
	public function clear_stage_progress(): void {
		delete_transient( 'brag_book_stage_progress' );
	}

	/**
	 * Log a message only when debug mode is enabled
	 *
	 * @param string $message Message to log
	 *
	 * @return void
	 */
	private function debug_log( string $message ): void {
		if ( get_option( 'brag_book_gallery_debug_mode' ) === 'yes' ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			brag_book_log( $message );
		}
	}

	/**
	 * Process a batch of cases from manifest (fresh start)
	 *
	 * @param array $manifest Manifest data with procedure IDs and case IDs
	 * @param int $batch_size Number of cases to process
	 *
	 * @return array Processing results with needs_continue flag
	 */
	private function process_batch_from_manifest( array $manifest, int $batch_size ): array {
		// Calculate total cases
		$total_cases = 0;
		foreach ( $manifest as $case_ids ) {
			$total_cases += count( $case_ids );
		}

		$this->debug_log( "Chunked Sync: Processing first batch of {$batch_size} cases from total {$total_cases}" );

		// Initialize state
		$state = [
			'total_cases'     => $total_cases,
			'processed_cases' => 0,
			'created_posts'   => 0,
			'updated_posts'   => 0,
			'failed_cases'    => 0,
			'errors'          => [],
			'procedure_index' => 0,
			'case_index'      => 0,
			'sync_session_id' => $this->sync_session_id,
		];

		return $this->process_batch_from_state( $state, $manifest, $batch_size );
	}

	/**
	 * Process a batch of cases from saved state (resume)
	 *
	 * @param array $state Saved processing state
	 * @param array $manifest Manifest data
	 * @param int $batch_size Number of cases to process in this batch
	 *
	 * @return array Processing results with needs_continue flag
	 */
	private function process_batch_from_state( array $state, array $manifest, int $batch_size ): array {
		$processed_in_batch = 0;
		$procedure_keys     = array_keys( $manifest );
		$num_procedure_keys = count( $procedure_keys );

		// Ensure total_cases is set (calculate if missing)
		if ( empty( $state['total_cases'] ) ) {
			$total_cases = 0;
			foreach ( $manifest as $case_ids ) {
				$total_cases += count( $case_ids );
			}
			$state['total_cases'] = $total_cases;
		}

		// Ensure counters are initialized
		$state['processed_cases'] = $state['processed_cases'] ?? 0;
		$state['created_posts']   = $state['created_posts'] ?? 0;
		$state['updated_posts']   = $state['updated_posts'] ?? 0;
		$state['failed_cases']    = $state['failed_cases'] ?? 0;
		$state['errors']          = $state['errors'] ?? [];

		// Resume from saved position
		$procedure_index = $state['procedure_index'] ?? 0;
		$case_index      = $state['case_index'] ?? 0;

		$this->debug_log( "Chunked Sync: Resuming from procedure index {$procedure_index}, case index {$case_index}" );
		$this->debug_log( "Chunked Sync: Progress so far: {$state['processed_cases']}/{$state['total_cases']} cases" );

		// Update progress
		$this->update_stage_progress(
			(int) $state['processed_cases'],
			(int) $state['total_cases'],
			'Processing batch of cases...'
		);

		// Process cases until batch is full
		while ( $processed_in_batch < $batch_size && $procedure_index < $num_procedure_keys ) {
			$procedure_id = $procedure_keys[ $procedure_index ];
			$case_ids     = $manifest[ $procedure_id ];
			$num_case_ids = count( $case_ids );

			// Get all procedure terms for this API ID — the same procedure can appear
			// in multiple categories (each with its own slug), so we collect all terms
			// and assign the case to every one of them.
			$procedure_terms = $this->get_all_procedure_terms_by_api_id( intval( $procedure_id ) );
			if ( empty( $procedure_terms ) ) {
				$this->debug_log( "Chunked Sync: WARNING - No procedure terms found for API ID {$procedure_id}, skipping" );
				$procedure_index ++;
				$case_index = 0;
				continue;
			}

			// Build case order list when we first start processing this procedure
			if ( $case_index === 0 ) {
				// We'll store the full order after processing all cases for this procedure
				$state['current_procedure_case_order'] = [];
			}

			// Process cases for this procedure
			while ( $case_index < $num_case_ids && $processed_in_batch < $batch_size ) {
				$case_id = $case_ids[ $case_index ];

				try {
					// Fetch and process case
					$case_details = $this->fetch_case_details( intval( $case_id ), intval( $procedure_id ) );
					if ( ! $case_details ) {
						throw new Exception( "Failed to fetch details for case {$case_id}" );
					}

					// Create or update post
					$result = $this->create_or_update_case_post( $case_details, $procedure_terms, $case_index );

					if ( $result['created'] ) {
						$state['created_posts'] ++;
					} else {
						$state['updated_posts'] ++;
					}

					// Add to case order list (WordPress ID + API ID)
					if ( ! empty( $result['post_id'] ) ) {
						$state['current_procedure_case_order'][] = [
							'wp_id'  => $result['post_id'],
							'api_id' => $case_id,
						];
					}

					// Update progress
					$state['processed_cases'] ++;
					$this->update_stage_progress(
						$state['processed_cases'],
						$state['total_cases'],
						"Processed case {$case_id} ({$state['processed_cases']}/{$state['total_cases']})"
					);

				} catch ( Exception $e ) {
					$state['failed_cases'] ++;
					$state['errors'][] = "Failed to process case {$case_id}: " . $e->getMessage();
					$this->debug_log( "Chunked Sync: ERROR - Failed to process case {$case_id}: " . $e->getMessage() );
					$state['processed_cases'] ++;
				}

				$case_index ++;
				$processed_in_batch ++;

			}

			// Move to next procedure if we finished this one
			if ( $case_index >= $num_case_ids ) {
				// Store the case order for this completed procedure
				if ( ! empty( $state['current_procedure_case_order'] ) ) {
					foreach ( $procedure_terms as $term ) {
						$this->store_procedure_case_order( $term->term_id, $state['current_procedure_case_order'] );
					}
					$term_ids_str = implode( ', ', array_map( fn( $t ) => $t->term_id, $procedure_terms ) );
					$this->debug_log( "Chunked Sync: Stored case ordering for procedure {$procedure_id} (terms: {$term_ids_str}) - " . count( $state['current_procedure_case_order'] ) . " cases" );
				}

				$procedure_index ++;
				$case_index = 0;
				$state['current_procedure_case_order'] = []; // Reset for next procedure
			}
		}

		// Save state for next batch
		$state['procedure_index'] = $procedure_index;
		$state['case_index']      = $case_index;

		// Check if we need to continue
		// We're done if we've reached the end of all procedures OR if we've processed all cases
		$reached_end    = $procedure_index >= $num_procedure_keys;
		$needs_continue = ! $reached_end && ( $state['processed_cases'] < $state['total_cases'] );

		if ( $needs_continue ) {
			// Save state for resumption — omit manifest as it's loaded from file
			unset( $state['manifest'] );
			update_option( 'brag_book_stage3_state', $state, false );
			$this->debug_log( "Chunked Sync: Saved state - {$state['processed_cases']}/{$state['total_cases']} processed, continuing..." );
		} else {
			// Log completion or end of available data
			if ( $reached_end ) {
				$this->debug_log( "Chunked Sync: Reached end of manifest - {$state['processed_cases']}/{$state['total_cases']} processed" );
				if ( $state['processed_cases'] < $state['total_cases'] ) {
					$this->debug_log( "Chunked Sync: WARNING - Expected {$state['total_cases']} cases but only found {$state['processed_cases']} in manifest" );
				}
			} else {
				$this->debug_log( "Chunked Sync: All cases processed - {$state['processed_cases']}/{$state['total_cases']}" );
			}
		}

		// Force garbage collection
		if ( function_exists( 'gc_collect_cycles' ) ) {
			gc_collect_cycles();
		}

		return [
			'needs_continue'  => $needs_continue,
			'total_cases'     => $state['total_cases'],
			'processed_cases' => $state['processed_cases'],
			'created_posts'   => $state['created_posts'],
			'updated_posts'   => $state['updated_posts'],
			'failed_cases'    => $state['failed_cases'],
			'errors'          => $state['errors'],
		];
	}


	/**
	 * Fetch case details from API
	 *
	 * @since 3.3.0
	 * @param int      $case_id Case ID to fetch
	 * @param int|null $procedure_id Optional procedure ID
	 * @return array|null Normalized case data or null on failure
	 */
	private function fetch_case_details( int $case_id, ?int $procedure_id = null ): ?array {
		if ( empty( $this->api_token ) || $this->property_id <= 0 ) {
			$this->debug_log( 'Chunked Sync: Invalid API configuration for case fetch' );
			return null;
		}

		$response = $this->endpoints_instance->get_case_detail_v2(
			$this->api_token,
			$case_id,
			$this->property_id,
			$procedure_id
		);

		if ( ! $response || ! isset( $response['data']['case'] ) ) {
			$this->debug_log( "Chunked Sync: Failed to fetch case {$case_id}" );
			return null;
		}

		$this->debug_log( "Chunked Sync: Successfully fetched case {$case_id}" );

		// Normalize v2 data to v1 format
		return $this->normalize_v2_to_v1( $response['data']['case'] );
	}

	/**
	 * Normalize v2 API data to v1 format for backward compatibility
	 *
	 * Converts the v2 nested data structure to the flat v1 format expected
	 * by the Post_Types::save_api_response_data() method.
	 *
	 * @since 3.3.0
	 * @param array $v2_data v2 API case data
	 * @return array Normalized data in v1 format
	 */
	private function normalize_v2_to_v1( array $v2_data ): array {
		$case_id = $v2_data['caseId'] ?? 'unknown';

		// DEBUG: Log incoming v2 data structure
		$this->debug_log( "=== NORMALIZATION DEBUG: Case {$case_id} ===" );
		$this->debug_log( "V2 Data Keys: " . implode( ', ', array_keys( $v2_data ) ) );
		$this->debug_log( "Has patientInfo: " . ( isset( $v2_data['patientInfo'] ) ? 'YES' : 'NO' ) );
		$this->debug_log( "Has seoInfo: " . ( isset( $v2_data['seoInfo'] ) ? 'YES' : 'NO' ) );
		$this->debug_log( "Has photoSets: " . ( isset( $v2_data['photoSets'] ) ? 'YES (' . count( $v2_data['photoSets'] ) . ' sets)' : 'NO' ) );

		if ( isset( $v2_data['photoSets'][0]['images'] ) ) {
			$first_images = $v2_data['photoSets'][0]['images'];
			$this->debug_log( "First photoSet image keys: " . implode( ', ', array_keys( $first_images ) ) );
			$this->debug_log( "Before URL: " . ( $first_images['before']['url'] ?? 'MISSING' ) );
			$this->debug_log( "After URL: " . ( $first_images['after']['url'] ?? 'MISSING' ) );
		}

		$normalized = [];

		// Basic fields (unchanged)
		$normalized['id']           = $v2_data['id'] ?? 0; // Procedure-specific case ID
		$normalized['caseId']       = $v2_data['caseId'] ?? 0;
		$normalized['procedureIds'] = $v2_data['procedureIds'] ?? [];
		$normalized['categoryIds']  = $v2_data['categoryIds'] ?? [];

		// CRITICAL: v2 API doesn't return isForWebsite field, but save_api_response_data() requires it
		// All cases from v2 API are approved for website use (filtered server-side)
		$normalized['isForWebsite'] = true;

		// Patient data (move from patientInfo to root)
		if ( isset( $v2_data['patientInfo'] ) ) {
			$normalized['age']       = $v2_data['patientInfo']['age'] ?? null;
			$normalized['gender']    = $v2_data['patientInfo']['gender'] ?? null;
			$normalized['ethnicity'] = $v2_data['patientInfo']['ethnicity'] ?? null;
			$normalized['height']    = $v2_data['patientInfo']['height'] ?? null;
			$normalized['weight']    = $v2_data['patientInfo']['weight'] ?? null;
		}

		// SEO data (convert from seoInfo to caseDetails array format)
		if ( isset( $v2_data['seoInfo'] ) ) {
			// Keep seoInfo at root level for slug generation
			$normalized['seoInfo'] = $v2_data['seoInfo'];
			$normalized['seoAltText'] = $v2_data['seoInfo']['altText'] ?? '';

			// Also convert to caseDetails format for backward compatibility
			$normalized['caseDetails'] = [
				[
					'seoSuffixUrl'       => $v2_data['seoInfo']['slug'] ?? '',
					'seoHeadline'        => $v2_data['seoInfo']['headline'] ?? '',
					'seoPageTitle'       => $v2_data['seoInfo']['title'] ?? '',
					'seoPageDescription' => $v2_data['seoInfo']['metaDescription'] ?? '',
				],
			];
		}

		// Photo sets (convert nested v2 structure to flat v1 field names)
		// CRITICAL: Use *LocationUrl field names that v1 code expects
		if ( isset( $v2_data['photoSets'] ) ) {
			$normalized['photoSets'] = [];

			foreach ( $v2_data['photoSets'] as $photo_set ) {
				$images = $photo_set['images'] ?? [];

				// Convert v2 nested structure to v1 flat format
				$flat_photo_set = [
					'beforeLocationUrl'                    => $images['before']['url'] ?? '',
					'afterLocationUrl1'                    => $images['after']['url'] ?? '',
					'afterLocationUrl2'                    => $images['afterPlus']['url'] ?? '',
					'afterLocationUrl3'                    => '', // No equivalent in v2
					'postProcessedImageLocation'           => $images['sideBySide']['standard']['url'] ?? '',
					'highResPostProcessedImageLocation'    => $images['sideBySide']['highDefinition']['url'] ?? '',
					'seoAltText'                           => '', // Alt text comes from seoInfo, not photo images
					'isNude'                               => ! empty( $photo_set['isNude'] ),
					// Preserve the nested images node so save_api_response_data() can
					// capture the per-image small/medium/full variants and alt text.
					'images'                               => $images,
				];

				$normalized['photoSets'][] = $flat_photo_set;
			}
		}

		// Procedure details (unchanged structure)
		$normalized['procedureDetails'] = $v2_data['procedureDetails'] ?? [];

		// Store v2-specific fields separately
		$normalized['description'] = $v2_data['description'] ?? '';
		$normalized['createdAt']   = $v2_data['createdAt'] ?? '';
		$normalized['updatedAt']   = $v2_data['updatedAt'] ?? '';

		// Pass through creator information
		if ( isset( $v2_data['creator'] ) ) {
			$normalized['creator'] = $v2_data['creator'];
		}

		// Pass through providers (a case may have multiple) and the
		// featured / top-performing flags so they reach post meta and the
		// provider taxonomy assignment.
		if ( isset( $v2_data['providers'] ) ) {
			$normalized['providers'] = $v2_data['providers'];
		}
		if ( isset( $v2_data['featured'] ) ) {
			$normalized['featured'] = $v2_data['featured'];
		}
		if ( isset( $v2_data['topPerforming'] ) ) {
			$normalized['topPerforming'] = $v2_data['topPerforming'];
		}

		// Pass through postOp information
		if ( isset( $v2_data['postOp'] ) ) {
			$normalized['postOp'] = $v2_data['postOp'];
		}

		// DEBUG: Log normalized output
		$this->debug_log( "Normalized Data Keys: " . implode( ', ', array_keys( $normalized ) ) );
		$this->debug_log( "Normalized age: " . ( $normalized['age'] ?? 'NULL' ) );
		$this->debug_log( "Normalized gender: " . ( $normalized['gender'] ?? 'NULL' ) );
		$this->debug_log( "Normalized photoSets count: " . ( isset( $normalized['photoSets'] ) ? count( $normalized['photoSets'] ) : '0' ) );
		if ( isset( $normalized['photoSets'][0] ) ) {
			$this->debug_log( "First normalized photoSet keys: " . implode( ', ', array_keys( $normalized['photoSets'][0] ) ) );
			$this->debug_log( "Normalized beforeLocationUrl: " . ( $normalized['photoSets'][0]['beforeLocationUrl'] ?? 'MISSING' ) );
			$this->debug_log( "Normalized afterLocationUrl1: " . ( $normalized['photoSets'][0]['afterLocationUrl1'] ?? 'MISSING' ) );
		}
		if ( isset( $normalized['caseDetails'][0] ) ) {
			$this->debug_log( "Normalized seoPageTitle: " . ( $normalized['caseDetails'][0]['seoPageTitle'] ?? 'MISSING' ) );
		}
		$this->debug_log( "=== END NORMALIZATION DEBUG ===" );

		return $normalized;
	}

	/**
	 * Create or update WordPress post for a case
	 *
	 * @param array $case_details Case details from API
	 * @param object $procedure_term WordPress term object for the procedure
	 * @param int $case_position Position of this case in the procedure (for ordering)
	 *
	 * @return array Result with post_id and created flag
	 */
	private function create_or_update_case_post( array $case_details, array $procedure_terms, int $case_position = 0 ): array {
		// Use the first term as the primary for title and logging; all terms receive
		// the taxonomy association so the case appears under every category-specific slug.
		$procedure_term    = $procedure_terms[0];
		$procedure_case_id = $case_details['id'] ?? '';
		$global_case_id    = $case_details['caseId'] ?? '';
		$this->debug_log( "Chunked Sync: create_or_update_case_post called for procedure case {$procedure_case_id} (global caseId: {$global_case_id})" );

		// Check if post already exists by procedure-specific case ID
		// Each procedure gets its own post, even if they share the same global caseId
		$existing_posts = get_posts( [
			'post_type'      => Post_Types::POST_TYPE_CASES,
			'meta_key'       => 'brag_book_gallery_procedure_case_id',
			'meta_value'     => $procedure_case_id,
			'posts_per_page' => 1,
		] );

		$this->debug_log( "Chunked Sync: Found " . count( $existing_posts ) . " existing posts for procedure case {$procedure_case_id}" );

		// Generate slug from case data
		$slug = $this->generate_case_slug( $case_details );

		// HIPAA COMPLIANCE: Do NOT store case details as they may contain PHI
		// Use the main gallery shortcode which auto-detects context for case view
		$content = sprintf(
			'[brag_book_gallery]

<!-- Case ID: %d, Procedure ID: %d, Synced: %s -->',
			$case_details['caseId'] ?? 0,
			$case_details['procedureId'] ?? 0,
			current_time( 'mysql' )
		);

		$procedure_name  = $procedure_term->name ?? 'Unknown Procedure';
		$display_case_id = $case_details['caseId'] ?? 'unknown';
		$post_title      = $procedure_name . ' #' . $display_case_id;

		// Prepare meta description
		$meta_description = '';
		if ( isset( $case_details['seoInfo']['metaDescription'] ) && ! empty( $case_details['seoInfo']['metaDescription'] ) ) {
			$meta_description = wp_strip_all_tags( $case_details['seoInfo']['metaDescription'] );
		}

		if ( ! empty( $existing_posts ) ) {
			// Update existing post
			$post_id   = $existing_posts[0]->ID;
			$post_data = [
				'ID'           => $post_id,
				'post_title'   => $post_title,
				'post_name'    => $slug,
				'post_content' => $content,
				'post_status'  => isset( $case_details['draft'] ) && $case_details['draft'] ? 'draft' : 'publish',
			];
			$result    = wp_update_post( $post_data );
			$this->debug_log( "Chunked Sync: wp_update_post result for procedure case {$procedure_case_id}: " . ( $result ? "success (ID: $result)" : "failed" ) );
			if ( is_wp_error( $result ) ) {
				throw new Exception( "Failed to update post: " . esc_html( $result->get_error_message() ) );
			}
			// Update sync timestamp and meta description
			update_post_meta( $post_id, 'brag_book_gallery_synced_at', current_time( 'mysql' ) );
			if ( ! empty( $meta_description ) ) {
				update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta_description );
			}
			$created = false;
		} else {
			// Create new post with proper title from the start
			$post_data = [
				'post_type'    => Post_Types::POST_TYPE_CASES,
				'post_title'   => $post_title,
				'post_name'    => $slug,
				'post_content' => $content,
				'post_status'  => isset( $case_details['draft'] ) && $case_details['draft'] ? 'draft' : 'publish',
				'meta_input'   => [
					'brag_book_gallery_procedure_case_id' => $procedure_case_id,
					'brag_book_gallery_case_id'           => $global_case_id,
					'brag_book_gallery_synced_at'         => current_time( 'mysql' ),
					'_yoast_wpseo_metadesc'               => $meta_description,
				],
			];
			$post_id   = wp_insert_post( $post_data );
			$this->debug_log( "Chunked Sync: wp_insert_post result for procedure case {$procedure_case_id}: " . ( is_wp_error( $post_id ) ? "error: " . $post_id->get_error_message() : "success (ID: $post_id)" ) );
			if ( is_wp_error( $post_id ) ) {
				throw new Exception( "Failed to create post: " . esc_html( $post_id->get_error_message() ) );
			}
			$created = true;
		}

		// Assign to procedure taxonomy FIRST — a procedure can appear in multiple
		// categories each with its own slug, so we assign all matching terms here.
		// This MUST happen before save_api_response_data() so the correct procedure is used for the title.
		$term_ids = array_map( fn( $t ) => $t->term_id, $procedure_terms );
		wp_set_object_terms( $post_id, $term_ids, Taxonomies::TAXONOMY_PROCEDURES );

		// Store additional sync-specific metadata
		update_post_meta( $post_id, 'brag_book_gallery_original_case_id', $procedure_case_id );
		update_post_meta( $post_id, '_procedure_id', $case_details['procedureId'] ?? '' );

		// Store procedure IDs in meta (for reference only, not taxonomy assignment)
		if ( isset( $case_details['procedureIds'] ) && is_array( $case_details['procedureIds'] ) ) {
			update_post_meta( $post_id, 'brag_book_gallery_procedure_ids', implode( ',', $case_details['procedureIds'] ) );
		}

		// Use the Post_Types method to save all API data properly
		// This handles all the field mapping including both new and legacy formats
		// The taxonomy assignment above ensures save_api_response_data() uses the correct procedure for the title
		// Wrap in try-catch to ensure post is not left in incomplete state
		try {
			Post_Types::save_api_response_data( $post_id, $case_details );
		} catch ( Exception $e ) {
			$this->debug_log( "Chunked Sync: Failed to save API data for procedure case {$procedure_case_id}: " . $e->getMessage() );
			// Don't throw - the post is created, just missing some metadata
			// The title is already set properly
		}

		// Store the case position for ordering within this procedure
		update_post_meta( $post_id, 'brag_book_gallery_case_order', $case_position );
		$this->debug_log( "Chunked Sync: Set case order position to {$case_position} for post {$post_id}" );

		// Assign provider taxonomy if enabled.
		$this->maybe_assign_provider_taxonomy( $post_id, $case_details );

		// Register case in sync registry
		if ( $this->database ) {
			$this->database->upsert_registry_item(
				'case',
				(int) ( $case_details['caseId'] ?? 0 ),
				$post_id,
				'post',
				$this->get_api_token(),
				$this->get_property_id(),
				$this->sync_session_id,
				(int) $procedure_case_id
			);
		}

		return [
			'post_id' => $post_id,
			'created' => $created,
		];
	}


	/**
	 * Generate a slug for the case post
	 *
	 * Priority order:
	 * 1. seoInfo.slug (primary source)
	 * 2. procedure-specific case ID (fallback)
	 *
	 * @param array $case_data Case data from API
	 *
	 * @return string Generated slug
	 */
	private function generate_case_slug( array $case_data ): string {
		// Use procedure-specific 'id' (from manifest) as fallback - this is unique per procedure
		$procedure_case_id = $case_data['id'] ?? '';

		// Check for seoInfo.slug (primary source)
		if ( isset( $case_data['seoInfo']['slug'] ) && ! empty( $case_data['seoInfo']['slug'] ) ) {
			$slug = sanitize_title( $case_data['seoInfo']['slug'] );

			// Remove 'case-' prefix if present
			if ( str_starts_with( $slug, 'case-' ) ) {
				$slug = substr( $slug, 5 ); // Remove 'case-' (5 characters)
			}

			// Make sure it's not empty after sanitization and processing
			if ( ! empty( $slug ) ) {
				$this->debug_log( 'Chunked Sync: Using seoInfo.slug for procedure case ' . $procedure_case_id . ': ' . $slug );

				return $slug;
			}
		}

		// Fallback to procedure-specific case ID (from manifest)
		$fallback_slug = (string) $procedure_case_id;
		$this->debug_log( 'Chunked Sync: Using fallback slug (procedure case id) for case: ' . $fallback_slug );

		return $fallback_slug;
	}

	/**
	 * Get all procedure terms for a given API ID
	 *
	 * A procedure can appear in multiple categories, each with its own slug,
	 * so this returns every matching WP term rather than just the first.
	 *
	 * @param int $api_id Procedure API ID
	 *
	 * @return array Array of WP_Term objects (empty if none found)
	 */
	private function get_all_procedure_terms_by_api_id( int $api_id ): array {
		$terms = get_terms( [
			'taxonomy'   => Taxonomies::TAXONOMY_PROCEDURES,
			'meta_key'   => 'procedure_id',
			'meta_value' => $api_id,
			'hide_empty' => false,
		] );

		return is_array( $terms ) ? $terms : [];
	}



	/**
	 * Store case ordering for a procedure
	 *
	 * Stores the case WordPress IDs and API IDs in their API response order as term meta.
	 * This allows maintaining the same case order as displayed in the BRAG book system.
	 *
	 * @param int $term_id WordPress term ID for the procedure
	 * @param array $case_order Array of case data with 'wp_id' and 'api_id' keys
	 *
	 * @return void
	 */
	private function store_procedure_case_order( int $term_id, array $case_order ): void {
		if ( empty( $case_order ) ) {
			// Clear any existing case order list if no cases
			delete_term_meta( $term_id, 'brag_book_gallery_case_order_list' );

			return;
		}

		// Store the case order list as term meta
		update_term_meta( $term_id, 'brag_book_gallery_case_order_list', $case_order );

		$sample_cases = array_slice( $case_order, 0, 3 );
		$sample_str = implode( ', ', array_map( function( $case ) {
			return "WP:{$case['wp_id']}/API:{$case['api_id']}";
		}, $sample_cases ) );

		$this->debug_log( "Chunked Sync: Stored case order for term {$term_id} - " . count( $case_order ) . " cases. Sample: " . $sample_str . ( count( $case_order ) > 3 ? '...' : '' ) );
	}

	/**
	 * Get ordered case post IDs for a specific procedure
	 *
	 * This static method is used by shortcodes to retrieve cases in the correct order.
	 * It converts the stored case API IDs to WordPress post IDs.
	 *
	 * @param int $procedure_id Procedure API ID
	 *
	 * @return array Array of WordPress post IDs in correct order
	 */
	public static function get_ordered_cases_for_procedure( int $procedure_id ): array {
		// Find the WordPress term for this procedure
		$terms = get_terms( [
			'taxonomy'   => \BRAGBookGallery\Includes\Extend\Taxonomies::TAXONOMY_PROCEDURES,
			'meta_key'   => 'procedure_id',
			'meta_value' => $procedure_id,
			'hide_empty' => false,
			'number'     => 1,
		] );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			$this->debug_log( "Chunked Sync: No procedure term found for API ID {$procedure_id}" );

			return [];
		}

		$term = $terms[0];

		// Get the case order list stored on the term
		$case_ids_in_order = get_term_meta( $term->term_id, 'brag_book_gallery_case_order_list', true );
		if ( ! is_array( $case_ids_in_order ) || empty( $case_ids_in_order ) ) {
			$this->debug_log( "Chunked Sync: No case order list found for procedure {$procedure_id} (term: {$term->term_id})" );

			return [];
		}

		// Get WordPress post IDs for these case IDs in order
		$ordered_post_ids = [];
		foreach ( $case_ids_in_order as $case_data ) {
			// Handle new format with wp_id and api_id
			if ( is_array( $case_data ) && ! empty( $case_data['wp_id'] ) ) {
				$ordered_post_ids[] = $case_data['wp_id'];
				continue;
			}

			// Handle legacy format (simple case ID)
			$case_id = is_array( $case_data ) ? ( $case_data['api_id'] ?? null ) : $case_data;
			if ( empty( $case_id ) ) {
				continue;
			}

			// Try current format first (brag_book_gallery_procedure_case_id)
			$posts = get_posts( [
				'post_type'      => \BRAGBookGallery\Includes\Extend\Post_Types::POST_TYPE_CASES,
				'meta_key'       => 'brag_book_gallery_procedure_case_id',
				'meta_value'     => $case_id,
				'posts_per_page' => 1,
				'post_status'    => 'any',
			] );

			// Fallback to legacy format (_case_api_id)
			if ( empty( $posts ) ) {
				$posts = get_posts( [
					'post_type'      => \BRAGBookGallery\Includes\Extend\Post_Types::POST_TYPE_CASES,
					'meta_key'       => 'brag_book_gallery_procedure_case_id',
					'meta_value'     => $case_id,
					'posts_per_page' => 1,
					'post_status'    => 'any',
				] );
			}

			if ( ! empty( $posts ) ) {
				$ordered_post_ids[] = $posts[0]->ID;
			}
		}

		$this->debug_log( "Chunked Sync: Returning " . count( $ordered_post_ids ) . " ordered posts for procedure {$procedure_id}" );

		return $ordered_post_ids;
	}

	/**
	 * Get Stage 3 completion status
	 *
	 * @return array|null Status data or null if not available
	 */
	public function get_stage3_status(): ?array {
		$status = get_option( 'brag_book_stage3_last_run', null );

		if ( ! $status ) {
			return null;
		}

		// Add human-readable time
		if ( isset( $status['completed_at'] ) ) {
			$status['completed_at_human'] = human_time_diff( strtotime( $status['completed_at'] ), current_time( 'timestamp' ) ) . ' ago';
		}

		return $status;
	}

	/**
	 * Check if providers taxonomy is enabled
	 *
	 * The providers taxonomy is enabled via the Enable Providers setting.
	 *
	 * @return bool True if providers taxonomy should be enabled.
	 * @since 3.3.3
	 */
	private function is_providers_taxonomy_enabled(): bool {
		return (bool) get_option( 'brag_book_gallery_enable_providers', false );
	}

	/**
	 * Assign provider taxonomy to a case post if enabled
	 *
	 * A case may have multiple providers in the v2 API `providers` array. Each
	 * provider is created/updated as a term and all of them are assigned to the
	 * case post.
	 *
	 * @param int   $post_id   The case post ID.
	 * @param array $case_data The case data from API.
	 *
	 * @return void
	 * @since 3.3.3
	 */
	private function maybe_assign_provider_taxonomy( int $post_id, array $case_data ): void {
		// Only process if providers taxonomy is enabled
		if ( ! $this->is_providers_taxonomy_enabled() ) {
			return;
		}

		// Check if taxonomy exists (it should be registered if enabled)
		if ( ! taxonomy_exists( Taxonomies::TAXONOMY_PROVIDERS ) ) {
			$this->debug_log( 'Chunked Sync: Providers taxonomy is enabled but not registered' );

			return;
		}

		// Extract the providers array from the case.
		$providers = $case_data['providers'] ?? null;

		if ( empty( $providers ) || ! is_array( $providers ) ) {
			$this->debug_log( "Chunked Sync: No providers data found for post {$post_id}" );

			return;
		}

		// Create/update a term for each provider and collect the term IDs.
		$term_ids = [];
		foreach ( $providers as $provider ) {
			if ( ! is_array( $provider ) || empty( $provider['id'] ) ) {
				continue;
			}

			$provider_term = $this->create_or_update_provider_term( $provider );

			if ( $provider_term ) {
				$term_ids[] = $provider_term->term_id;
				$this->maybe_sync_provider_practices( absint( $provider['id'] ), $provider_term->term_id );
			}
		}

		if ( empty( $term_ids ) ) {
			$this->debug_log( "Chunked Sync: No provider terms resolved for post {$post_id}" );

			return;
		}

		// Assign all provider terms to the case post (replaces any prior set).
		$result = wp_set_object_terms( $post_id, $term_ids, Taxonomies::TAXONOMY_PROVIDERS );

		if ( is_wp_error( $result ) ) {
			$this->debug_log( "Chunked Sync: Failed to assign provider terms to post {$post_id}: " . $result->get_error_message() );
		} else {
			$this->debug_log( 'Chunked Sync: ✓ Assigned ' . count( $term_ids ) . " provider term(s) to post {$post_id}" );
		}
	}

	/**
	 * Create or update a provider taxonomy term
	 *
	 * Finds existing term by provider ID or creates a new one. The provider ID
	 * is stored as `provider_member_id` term meta so it can be reused against the
	 * /v2/practices endpoint.
	 *
	 * @param array $provider_data A single provider object from the API `providers` array.
	 *
	 * @return \WP_Term|null The provider term or null on failure.
	 * @since 3.3.3
	 */
	private function create_or_update_provider_term( array $provider_data ): ?\WP_Term {
		$member_id = absint( $provider_data['id'] ?? 0 );

		if ( empty( $member_id ) ) {
			return null;
		}

		$first_name  = sanitize_text_field( $provider_data['firstName'] ?? '' );
		$last_name   = sanitize_text_field( $provider_data['lastName'] ?? '' );
		$api_name    = sanitize_text_field( $provider_data['name'] ?? '' );
		$bio         = isset( $provider_data['bio'] ) ? sanitize_textarea_field( (string) $provider_data['bio'] ) : '';
		$profile_url = Taxonomies::valid_profile_url( (string) ( $provider_data['profileUrl'] ?? '' ) );
		$image_url   = isset( $provider_data['imageUrl'] ) ? esc_url_raw( (string) $provider_data['imageUrl'] ) : '';
		$position    = absint( $provider_data['position'] ?? 0 );

		// TEMP DIAGNOSTIC: reveal the exact provider object the sync receives so we
		// can confirm whether the detail endpoint includes imageUrl. Debug-gated.
		$this->debug_log( 'Chunked Sync: provider object for member ' . $member_id . ' keys=[' . implode( ',', array_keys( $provider_data ) ) . '] imageUrl=' . ( isset( $provider_data['imageUrl'] ) ? (string) $provider_data['imageUrl'] : '(absent)' ) );

		// Display name: the API-provided full name wins (it already includes
		// credentials), otherwise build from first + last, otherwise fall back.
		$provider_name = $api_name;
		if ( empty( $provider_name ) ) {
			$provider_name = trim( implode( ' ', array_filter( [ $first_name, $last_name ] ) ) );
		}
		if ( empty( $provider_name ) ) {
			$provider_name = "Provider {$member_id}";
		}

		$meta = [
			'member_id'   => $member_id,
			'first_name'  => $first_name,
			'last_name'   => $last_name,
			'bio'         => $bio,
			'profile_url' => $profile_url,
			'image_url'   => $image_url,
			'position'    => $position,
		];

		// Check if term already exists by member ID
		$existing_terms = get_terms( [
			'taxonomy'   => Taxonomies::TAXONOMY_PROVIDERS,
			'hide_empty' => false,
			'meta_query' => [
				[
					'key'   => 'provider_member_id',
					'value' => $member_id,
					'type'  => 'NUMERIC',
				],
			],
			'number'     => 1,
		] );

		if ( ! empty( $existing_terms ) && ! is_wp_error( $existing_terms ) ) {
			$term = $existing_terms[0];

			// Update existing term name if it has changed
			if ( $term->name !== $provider_name ) {
				wp_update_term( $term->term_id, Taxonomies::TAXONOMY_PROVIDERS, [
					'name' => $provider_name,
					'slug' => Taxonomies::provider_term_slug( $provider_name, $member_id ),
				] );
				$this->debug_log( "Chunked Sync: Updated provider term name to '{$provider_name}' (term ID: {$term->term_id})" );
			}

			// Update term meta
			$this->update_provider_term_meta( $term->term_id, $meta );

			// Register provider in sync registry
			$this->register_provider_in_registry( $member_id, $term->term_id );

			return get_term( $term->term_id, Taxonomies::TAXONOMY_PROVIDERS );
		}

		// Create new term
		$result = wp_insert_term(
			$provider_name,
			Taxonomies::TAXONOMY_PROVIDERS,
			[
				// No placeholder description: the term description renders on the
				// provider's page, where "Provider profile for provider ID 4"
				// is noise. A real bio typed into the term is left to show.
				'slug' => Taxonomies::provider_term_slug( $provider_name, $member_id ),
			]
		);

		if ( is_wp_error( $result ) ) {
			// Check if term already exists with same slug
			if ( $result->get_error_code() === 'term_exists' ) {
				$term_id = $result->get_error_data( 'term_exists' );
				$term    = get_term( $term_id, Taxonomies::TAXONOMY_PROVIDERS );

				if ( $term && ! is_wp_error( $term ) ) {
					// Update meta for the existing term
					$this->update_provider_term_meta( $term->term_id, $meta );
					$this->debug_log( "Chunked Sync: Using existing provider term '{$provider_name}' (term ID: {$term->term_id})" );

					// Register provider in sync registry
					$this->register_provider_in_registry( $member_id, $term->term_id );

					return $term;
				}
			}

			$this->debug_log( "Chunked Sync: Failed to create provider term '{$provider_name}': " . $result->get_error_message() );

			return null;
		}

		$term_id = $result['term_id'];

		// Save term meta
		$this->update_provider_term_meta( $term_id, $meta );

		// Register provider in sync registry
		$this->register_provider_in_registry( $member_id, $term_id );

		$this->debug_log( "Chunked Sync: ✓ Created new provider term '{$provider_name}' (term ID: {$term_id})" );

		return get_term( $term_id, Taxonomies::TAXONOMY_PROVIDERS );
	}

	/**
	 * Register a provider in the sync registry
	 *
	 * @since 4.3.3
	 *
	 * @param int $member_id API member ID.
	 * @param int $term_id   WordPress term ID.
	 *
	 * @return void
	 */
	private function register_provider_in_registry( int $member_id, int $term_id ): void {
		if ( $this->database && $member_id > 0 && $term_id > 0 ) {
			$this->database->upsert_registry_item(
				'provider',
				$member_id,
				$term_id,
				'term',
				$this->get_api_token(),
				$this->get_property_id(),
				$this->sync_session_id
			);
		}
	}

	/**
	 * Update provider term meta fields
	 *
	 * Writes the fields supplied by the v2 `providers` payload. `provider_member_id`
	 * stores the provider's API ID for reuse against /v2/practices. The API's
	 * `profileUrl` is written to `provider_profile_url` only while that field
	 * is empty. The legacy `provider_suffix` and the
	 * manually-uploaded `provider_profile_photo` are intentionally left
	 * untouched so manual values survive re-syncs.
	 *
	 * @param int   $term_id The term ID.
	 * @param array $data    Sanitized provider data: member_id, first_name, last_name, bio, profile_url, image_url, position.
	 *
	 * @return void
	 * @since 3.3.3
	 */
	private function update_provider_term_meta( int $term_id, array $data ): void {
		$provider_id = absint( $data['member_id'] ?? 0 );
		update_term_meta( $term_id, 'provider_member_id', $provider_id );
		// The provider's API id (providers[].id) — used as providerID for the practices endpoint.
		update_term_meta( $term_id, 'provider_id', $provider_id );
		update_term_meta( $term_id, 'provider_first_name', $data['first_name'] ?? '' );
		update_term_meta( $term_id, 'provider_last_name', $data['last_name'] ?? '' );
		update_term_meta( $term_id, 'provider_position', absint( $data['position'] ?? 0 ) );

		// Bio and image win from the API only when supplied, so manual values
		// entered in the term editor survive a re-sync when the API omits them.
		if ( ! empty( $data['bio'] ) ) {
			update_term_meta( $term_id, 'provider_bio', $data['bio'] );
		}
		// The API's profileUrl fills an empty Profile URL only, so a link
		// entered in the term editor is never overwritten by sync.
		$profile_url = (string) ( $data['profile_url'] ?? '' );
		if ( '' !== $profile_url && '' === (string) get_term_meta( $term_id, 'provider_profile_url', true ) ) {
			update_term_meta( $term_id, 'provider_profile_url', esc_url_raw( $profile_url ) );
		}
		// Download the API image into the media library and attach it as the
		// Profile Photo; falls back to storing the remote URL if the download fails.
		if ( ! empty( $data['image_url'] ) ) {
			Provider_Image_Sync::sync_from_url( $term_id, (string) $data['image_url'] );
		}
	}

	/**
	 * Stage 4: fetch and create practices for every synced provider.
	 *
	 * Iterates the provider terms, takes each provider's API id, looks up its
	 * practices on /api/plugin/v2/practices, and upserts the practice posts.
	 * This is the dedicated practices step run from the Sync page.
	 *
	 * @since 4.6.0
	 *
	 * @return array Result with success flag, counts, and a message.
	 */
	public function execute_stage_4(): array {
		if ( ! get_option( 'brag_book_gallery_enable_providers', false )
			|| ! get_option( 'brag_book_gallery_enable_practices', false ) ) {
			return [
				'success' => false,
				'message' => __( 'Providers and Practices must both be enabled.', 'brag-book-gallery' ),
			];
		}

		if ( empty( $this->get_api_token() ) ) {
			return [
				'success' => false,
				'message' => __( 'No API token configured.', 'brag-book-gallery' ),
			];
		}

		$terms = get_terms( [
			'taxonomy'   => Taxonomies::TAXONOMY_PROVIDERS,
			'hide_empty' => false,
		] );

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return [
				'success'             => true,
				'providers_processed' => 0,
				'practices_created'   => 0,
				'message'             => __( 'No providers found. Run Stage 3 (Process Cases) first so providers exist.', 'brag-book-gallery' ),
			];
		}

		$before    = (int) ( wp_count_posts( Post_Types::POST_TYPE_PRACTICES )->publish ?? 0 );
		$processed = 0;

		foreach ( $terms as $term ) {
			// Prefer provider_id, fall back to the legacy provider_member_id.
			$provider_id = absint( get_term_meta( $term->term_id, 'provider_id', true ) );
			if ( $provider_id <= 0 ) {
				$provider_id = absint( get_term_meta( $term->term_id, 'provider_member_id', true ) );
			}

			if ( $provider_id > 0 ) {
				$this->maybe_sync_provider_practices( $provider_id, $term->term_id );
				$processed++;
			}
		}

		$after = (int) ( wp_count_posts( Post_Types::POST_TYPE_PRACTICES )->publish ?? 0 );

		$this->debug_log( "Chunked Sync: Stage 4 processed {$processed} providers; practices total {$after} (was {$before})." );

		return [
			'success'             => true,
			'providers_processed' => $processed,
			'practices_created'   => $after,
			'practices_new'       => max( 0, $after - $before ),
			'message'             => sprintf(
				/* translators: 1: providers processed, 2: total practices, 3: new practices */
				__( 'Stage 4 complete: looked up practices for %1$d providers; %2$d practices (%3$d new).', 'brag-book-gallery' ),
				$processed,
				$after,
				max( 0, $after - $before )
			),
		];
	}

	/**
	 * Fetch and sync the practices associated with a provider
	 *
	 * Calls /api/plugin/v2/practices for the provider once per run, upserts a
	 * practice post per returned practice, and links the provider term to its
	 * practice API IDs.
	 *
	 * @since 4.6.0
	 *
	 * @param int $provider_id      The provider's API ID.
	 * @param int $provider_term_id The provider's WordPress term ID.
	 *
	 * @return void
	 */
	private function maybe_sync_provider_practices( int $provider_id, int $provider_term_id ): void {
		if ( $provider_id <= 0 ) {
			return;
		}

		// Practices syncing is opt-in via the General settings page.
		if ( ! get_option( 'brag_book_gallery_enable_practices', false ) ) {
			return;
		}

		// Fetch each provider's practices only once per run.
		if ( isset( $this->practices_synced_for_providers[ $provider_id ] ) ) {
			return;
		}
		$this->practices_synced_for_providers[ $provider_id ] = true;

		$api_token = $this->get_api_token();
		if ( empty( $api_token ) || ! $this->endpoints_instance ) {
			return;
		}

		$response = $this->endpoints_instance->get_practices_v2( $api_token, $provider_id );

		if ( ! $response || ! isset( $response['data']['practices'] ) || ! is_array( $response['data']['practices'] ) ) {
			return;
		}

		$practice_api_ids = array();
		foreach ( $response['data']['practices'] as $practice ) {
			if ( ! is_array( $practice ) || empty( $practice['id'] ) ) {
				continue;
			}

			$post_id = $this->create_or_update_practice_post( $practice );
			if ( $post_id > 0 ) {
				$practice_api_ids[] = absint( $practice['id'] );
			}
		}

		// Link the provider term to its practice API IDs.
		update_term_meta( $provider_term_id, 'provider_practice_ids', implode( ',', $practice_api_ids ) );
		$this->debug_log( 'Chunked Sync: Synced ' . count( $practice_api_ids ) . " practice(s) for provider {$provider_id}" );
	}

	/**
	 * Create or update a practice post from API data
	 *
	 * Finds an existing practice by its API ID or creates a new one, then maps
	 * the practice fields onto post meta and registers it for orphan cleanup.
	 *
	 * @since 4.6.0
	 *
	 * @param array $practice A single practice object from the API.
	 *
	 * @return int The practice post ID, or 0 on failure.
	 */
	private function create_or_update_practice_post( array $practice ): int {
		$api_id = absint( $practice['id'] ?? 0 );
		if ( $api_id <= 0 ) {
			return 0;
		}

		$name = sanitize_text_field( $practice['name'] ?? '' );
		if ( '' === $name ) {
			$name = "Practice {$api_id}";
		}

		$existing = get_posts( array(
			'post_type'      => Post_Types::POST_TYPE_PRACTICES,
			'meta_key'       => 'brag_book_gallery_practice_api_id',
			'meta_value'     => $api_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'post_status'    => 'any',
		) );

		if ( ! empty( $existing ) ) {
			$post_id = (int) $existing[0];
			wp_update_post( array(
				'ID'         => $post_id,
				'post_title' => $name,
			) );
		} else {
			$post_id = wp_insert_post( array(
				'post_type'   => Post_Types::POST_TYPE_PRACTICES,
				'post_title'  => $name,
				'post_status' => 'publish',
				'meta_input'  => array( 'brag_book_gallery_practice_api_id' => $api_id ),
			) );

			if ( is_wp_error( $post_id ) || ! $post_id ) {
				return 0;
			}
			$post_id = (int) $post_id;
		}

		Post_Types::save_practice_api_data( $post_id, $practice );

		// Link the practice to its providers via the providers taxonomy. The
		// provider term carries the provider ID (provider_member_id term meta).
		$provider_term_ids = array();
		if ( isset( $practice['providers'] ) && is_array( $practice['providers'] ) ) {
			foreach ( $practice['providers'] as $provider ) {
				if ( ! is_array( $provider ) || empty( $provider['id'] ) ) {
					continue;
				}
				$term = $this->find_or_create_provider_term_for_link( $provider );
				if ( $term ) {
					$provider_term_ids[] = $term->term_id;
				}
			}
		}
		wp_set_object_terms( $post_id, $provider_term_ids, Taxonomies::TAXONOMY_PROVIDERS );

		$this->register_practice_in_registry( $api_id, $post_id );

		return $post_id;
	}

	/**
	 * Find an existing provider term, or create a minimal one for a practice link
	 *
	 * Used when assigning providers to a practice. Existing provider terms are
	 * reused as-is so their richer synced meta is not overwritten by the
	 * abbreviated provider object the practices payload supplies.
	 *
	 * @since 4.6.0
	 *
	 * @param array $provider_data A provider sub-object from a practice (id, name, imageUrl).
	 *
	 * @return \WP_Term|null The provider term, or null on failure.
	 */
	private function find_or_create_provider_term_for_link( array $provider_data ): ?\WP_Term {
		$member_id = absint( $provider_data['id'] ?? 0 );
		if ( $member_id <= 0 ) {
			return null;
		}

		// Reuse an existing provider term without touching its meta.
		$existing = get_terms( array(
			'taxonomy'   => Taxonomies::TAXONOMY_PROVIDERS,
			'hide_empty' => false,
			'meta_query' => array(
				array(
					'key'   => 'provider_member_id',
					'value' => $member_id,
					'type'  => 'NUMERIC',
				),
			),
			'number'     => 1,
		) );
		if ( ! empty( $existing ) && ! is_wp_error( $existing ) ) {
			$term = $existing[0];

			// Capture the provider image supplied by the /v2/practices payload.
			if ( ! empty( $provider_data['imageUrl'] ) ) {
				Provider_Image_Sync::sync_from_url( $term->term_id, esc_url_raw( (string) $provider_data['imageUrl'] ) );
			}

			return $term;
		}

		// Otherwise create a minimal term from the practice's provider object.
		$name = sanitize_text_field( $provider_data['name'] ?? '' );
		if ( '' === $name ) {
			$name = "Provider {$member_id}";
		}

		$result = wp_insert_term( $name, Taxonomies::TAXONOMY_PROVIDERS, array(
			'slug' => Taxonomies::provider_term_slug( $name, $member_id ),
		) );

		if ( is_wp_error( $result ) ) {
			if ( 'term_exists' === $result->get_error_code() ) {
				$term = get_term( (int) $result->get_error_data( 'term_exists' ), Taxonomies::TAXONOMY_PROVIDERS );
				return ( $term instanceof \WP_Term ) ? $term : null;
			}
			return null;
		}

		$term_id = (int) $result['term_id'];
		update_term_meta( $term_id, 'provider_member_id', $member_id );
		update_term_meta( $term_id, 'provider_id', $member_id );
		if ( ! empty( $provider_data['imageUrl'] ) ) {
			Provider_Image_Sync::sync_from_url( $term_id, esc_url_raw( (string) $provider_data['imageUrl'] ) );
		}
		$this->register_provider_in_registry( $member_id, $term_id );

		$term = get_term( $term_id, Taxonomies::TAXONOMY_PROVIDERS );
		return ( $term instanceof \WP_Term ) ? $term : null;
	}

	/**
	 * Register a practice in the sync registry
	 *
	 * @since 4.6.0
	 *
	 * @param int $api_id  Practice API ID.
	 * @param int $post_id WordPress practice post ID.
	 *
	 * @return void
	 */
	private function register_practice_in_registry( int $api_id, int $post_id ): void {
		if ( $this->database && $api_id > 0 && $post_id > 0 ) {
			$this->database->upsert_registry_item(
				'practice',
				$api_id,
				$post_id,
				'post',
				$this->get_api_token(),
				$this->get_property_id(),
				$this->sync_session_id
			);
		}
	}
}
