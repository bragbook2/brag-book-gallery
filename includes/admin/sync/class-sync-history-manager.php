<?php
/**
 * Sync History Manager Component
 *
 * Renders the list of recent syncs on the Sync page.
 *
 * @package    BRAGBookGallery
 * @subpackage Admin\Sync
 * @since      3.3.0
 *
 * @author     BRAG book Team
 * @license    GPL-2.0-or-later
 */

declare( strict_types=1 );

namespace BRAGBookGallery\Includes\Admin\Sync;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sync History Manager class
 *
 * @since 3.3.0
 */
final class Sync_History_Manager {

	/**
	 * Render the sync history table
	 *
	 * @since 3.3.0
	 *
	 * @param \stdClass[] $records Rows of the sync log, from Database::get_recent_sync_logs().
	 *
	 * @return void Outputs HTML directly
	 */
	public function render( array $records ): void {
		if ( empty( $records ) ) {
			echo '<p>' . esc_html__( 'No syncs yet.', 'brag-book-gallery' ) . '</p>';
			return;
		}
		?>
		<div class="brag-book-sync-history-wrapper">
			<table class="wp-list-table widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Started', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Source', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Processed', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Failed', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Duration', 'brag-book-gallery' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Message', 'brag-book-gallery' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $records as $record ) {
						$this->render_history_row( $record );
					}
					?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render one sync
	 *
	 * @since 3.3.0
	 *
	 * @param \stdClass $record Row of the sync log.
	 *
	 * @return void Outputs HTML directly
	 */
	private function render_history_row( \stdClass $record ): void {
		$types = array(
			'full'    => __( 'Full sync', 'brag-book-gallery' ),
			'partial' => __( 'Partial sync', 'brag-book-gallery' ),
			'single'  => __( 'Single item', 'brag-book-gallery' ),
			'stage_1' => __( 'Procedures', 'brag-book-gallery' ),
			'stage_2' => __( 'Case list', 'brag-book-gallery' ),
			'stage_3' => __( 'Cases', 'brag-book-gallery' ),
		);

		$sources = array(
			'manual'    => __( 'Manual', 'brag-book-gallery' ),
			'automatic' => __( 'Automatic', 'brag-book-gallery' ),
			'cron'      => __( 'Scheduled', 'brag-book-gallery' ),
			'rest_api'  => __( 'BRAGBook app', 'brag-book-gallery' ),
		);

		// Older tables can miss the source column.
		$source = $record->sync_source ?? 'manual';

		// The log holds site-local times, so mysql2date() and not wp_date().
		$started = (string) mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $record->started_at );
		?>
		<tr>
			<td><?php echo esc_html( $started ); ?></td>
			<td><?php echo esc_html( $types[ $record->sync_type ] ?? $record->sync_type ); ?></td>
			<td><?php $this->render_status_badge( $record->sync_status ); ?></td>
			<td><?php echo esc_html( $sources[ $source ] ?? $source ); ?></td>
			<td><?php echo esc_html( number_format_i18n( (int) $record->items_processed ) ); ?></td>
			<td><?php echo esc_html( number_format_i18n( (int) $record->items_failed ) ); ?></td>
			<td><?php echo esc_html( $this->format_duration( $record->started_at, $record->completed_at ) ); ?></td>
			<td><?php echo esc_html( $record->error_messages ?? '' ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Render status badge
	 *
	 * @since 3.3.0
	 *
	 * @param string $status Status of the sync (started, completed, failed).
	 *
	 * @return void Outputs HTML directly
	 */
	private function render_status_badge( string $status ): void {
		// A sync that was stopped or crashed also stays on "started".
		$badges = array(
			'completed' => array( 'status-completed', __( 'Completed', 'brag-book-gallery' ) ),
			'failed'    => array( 'status-failed', __( 'Failed', 'brag-book-gallery' ) ),
			'started'   => array( 'status-in-progress', __( 'Not finished', 'brag-book-gallery' ) ),
		);

		list( $class, $label ) = $badges[ $status ] ?? array( 'status-unknown', $status );
		?>
		<span class="status-badge <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></span>
		<?php
	}

	/**
	 * Format the duration of a sync
	 *
	 * @since 3.3.0
	 *
	 * @param string      $started   Start time (MySQL format).
	 * @param string|null $completed End time (MySQL format), null when not finished.
	 *
	 * @return string Duration, or a dash when the sync did not finish.
	 */
	private function format_duration( string $started, ?string $completed ): string {
		if ( empty( $completed ) ) {
			return '—';
		}

		$seconds = max( 0, strtotime( $completed ) - strtotime( $started ) );

		return sprintf(
			/* translators: 1: number of minutes, 2: number of seconds */
			__( '%1$d min %2$d sec', 'brag-book-gallery' ),
			intdiv( $seconds, MINUTE_IN_SECONDS ),
			$seconds % MINUTE_IN_SECONDS
		);
	}
}
