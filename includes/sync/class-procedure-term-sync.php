<?php
/**
 * Procedure Term Sync
 *
 * Matches the categories and procedures of the BRAGBook API to their WordPress
 * terms by API ID, so a rename in the app updates the term instead of adding a
 * second one, and redirects the addresses that a rename leaves behind.
 *
 * @package    BRAGBookGallery
 * @subpackage Sync
 * @since      4.9.9
 */

declare( strict_types=1 );

namespace BRAGBookGallery\Includes\Sync;

use BRAGBookGallery\Includes\Extend\Taxonomies;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Procedure Term Sync class
 *
 * @since 4.9.9
 */
final class Procedure_Term_Sync {

	/**
	 * Term meta with the slugs a term had before (one row per slug).
	 *
	 * @since 4.9.9
	 */
	private const META_OLD_SLUG = 'brag_book_gallery_old_slug';

	/**
	 * Every category and procedure slug in the API response, as keys.
	 *
	 * @since 4.9.9
	 * @var array<string, true>
	 */
	private array $api_slugs = array();

	/**
	 * Number of categories each procedure ID appears in.
	 *
	 * @since 4.9.9
	 * @var array<int, int>
	 */
	private array $procedure_counts = array();

	/**
	 * Register the redirect for old procedure addresses.
	 *
	 * @since 4.9.9
	 * @return void
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'redirect_old_slug' ), 9 );
	}

	/**
	 * Constructor
	 *
	 * @since 4.9.9
	 * @param array $categories The `data.terms` array of the API response.
	 */
	public function __construct( array $categories ) {
		foreach ( $categories as $category ) {
			$this->api_slugs[ self::api_slug( $category ) ] = true;

			foreach ( $category['procedures'] ?? array() as $procedure ) {
				$id = (int) ( $procedure['id'] ?? 0 );

				$this->api_slugs[ self::api_slug( $procedure ) ] = true;
				$this->procedure_counts[ $id ]                   = ( $this->procedure_counts[ $id ] ?? 0 ) + 1;
			}
		}
	}

	/**
	 * Find the term of a category or procedure, renaming its slug if it changed.
	 *
	 * Copies made by earlier syncs are joined into the oldest term.
	 *
	 * @since 4.9.9
	 * @param array    $data      Category or procedure from the API.
	 * @param int|null $parent_id Parent term ID, null for a category.
	 * @return \WP_Term|null The term to update, null when it does not exist yet.
	 */
	public function find_term( array $data, ?int $parent_id ): ?\WP_Term {
		$slug    = self::api_slug( $data );
		$api_id  = (int) ( $data['id'] ?? 0 );
		$match   = get_term_by( 'slug', $slug, Taxonomies::TAXONOMY_PROCEDURES );
		$current = $match instanceof \WP_Term ? $match : null;
		$terms   = $api_id > 0 ? $this->renamed_terms( $api_id, $parent_id, null === $current ) : array();

		if ( empty( $terms ) ) {
			return $current;
		}

		if ( $current ) {
			// The slug is in use by another procedure or category: joining would mix the two.
			if ( (int) $parent_id !== $current->parent || (int) get_term_meta( $current->term_id, 'procedure_id', true ) !== $api_id ) {
				return $current;
			}
			$terms[] = $current;
		}

		usort( $terms, static fn( $a, $b ) => $a->term_id <=> $b->term_id );
		$keep = array_shift( $terms );

		foreach ( $terms as $copy ) {
			if ( ! $this->join( $copy, $keep ) ) {
				brag_book_log( "Procedure Term Sync: could not join term {$copy->term_id} into {$keep->term_id}" );
				// An earlier copy may have been the term with the current slug.
				$match = get_term_by( 'slug', $slug, Taxonomies::TAXONOMY_PROCEDURES );
				return $match instanceof \WP_Term ? $match : $keep;
			}
		}

		return $this->rename( $keep, $slug );
	}

	/**
	 * Redirect an address with an old procedure slug to the current one.
	 *
	 * Covers procedure pages (/gallery/{slug}/) and case pages
	 * (/gallery/{slug}/{case}/).
	 *
	 * @since 4.9.9
	 * @return void
	 */
	public static function redirect_old_slug(): void {
		$slug = get_query_var( Taxonomies::TAXONOMY_PROCEDURES );

		if ( ! is_string( $slug ) || '' === $slug || get_term_by( 'slug', $slug, Taxonomies::TAXONOMY_PROCEDURES ) ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::TAXONOMY_PROCEDURES,
				'hide_empty' => false,
				'number'     => 1,
				'meta_key'   => self::META_OLD_SLUG,
				'meta_value' => sanitize_title( $slug ),
			)
		);

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return;
		}

		$link = get_term_link( $terms[0] );
		if ( is_wp_error( $link ) ) {
			return;
		}

		$url  = trailingslashit( $link );
		$case = get_query_var( 'brag_book_cases' );
		if ( is_string( $case ) && '' !== $case ) {
			$url .= sanitize_title( $case ) . '/';
		}

		// Keep the query string: ?provider= selects the provider.
		if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
			$url = esc_url_raw( $url . '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) );
			// These override the path, so the old slug would redirect again.
			$url = remove_query_arg( array( Taxonomies::TAXONOMY_PROCEDURES, 'brag_book_cases' ), $url );
		}

		wp_safe_redirect( $url, 301 );
		exit;
	}

	/**
	 * Get the slug of a category or procedure in the API response.
	 *
	 * @since 4.9.9
	 * @param array $data Category or procedure from the API.
	 * @return string Slug.
	 */
	private static function api_slug( array $data ): string {
		return sanitize_title( $data['slug'] ?? $data['name'] ?? '' );
	}

	/**
	 * Get the terms with this API ID whose slug is no longer in the API.
	 *
	 * A procedure can be in several categories, with one term in each. So the
	 * term must be in the same category, unless the procedure is in one category
	 * only and has no other term: then it was moved and renamed.
	 *
	 * @since 4.9.9
	 * @param int      $api_id      Category or procedure ID.
	 * @param int|null $parent_id   Parent term ID, null for a category.
	 * @param bool     $allow_moved Whether a term in another category may match.
	 * @return \WP_Term[] Matching terms.
	 */
	private function renamed_terms( int $api_id, ?int $parent_id, bool $allow_moved ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomies::TAXONOMY_PROCEDURES,
				'hide_empty' => false,
				'meta_key'   => 'procedure_id',
				'meta_value' => (string) $api_id,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		// Categories and procedures have separate IDs: compare like with like.
		$terms = array_filter(
			$terms,
			fn( $term ) => ! isset( $this->api_slugs[ $term->slug ] ) && ( null === $parent_id ) === ( 0 === $term->parent )
		);

		$same_parent = array_filter( $terms, static fn( $term ) => $term->parent === (int) $parent_id );

		if ( empty( $same_parent ) && $allow_moved && 1 === ( $this->procedure_counts[ $api_id ] ?? 0 ) ) {
			return array_slice( $terms, 0, 1 );
		}

		return array_values( $same_parent );
	}

	/**
	 * Move the cases and child procedures of a copy to the term to keep, then
	 * delete the copy.
	 *
	 * @since 4.9.9
	 * @param \WP_Term $copy Term to delete.
	 * @param \WP_Term $keep Term to keep.
	 * @return bool False when something could not be moved; the copy then stays.
	 */
	private function join( \WP_Term $copy, \WP_Term $keep ): bool {
		$children = get_terms(
			array(
				'taxonomy'   => Taxonomies::TAXONOMY_PROCEDURES,
				'hide_empty' => false,
				'parent'     => $copy->term_id,
			)
		);
		$case_ids = get_objects_in_term( $copy->term_id, Taxonomies::TAXONOMY_PROCEDURES );

		if ( is_wp_error( $children ) || is_wp_error( $case_ids ) ) {
			return false;
		}

		foreach ( $children as $child ) {
			if ( is_wp_error( wp_update_term( $child->term_id, Taxonomies::TAXONOMY_PROCEDURES, array( 'parent' => $keep->term_id ) ) ) ) {
				return false;
			}
		}

		foreach ( $case_ids as $case_id ) {
			if ( is_wp_error( wp_set_object_terms( (int) $case_id, $keep->term_id, Taxonomies::TAXONOMY_PROCEDURES, true ) ) ) {
				return false;
			}
		}

		$old_slugs = array( $copy->slug, ...get_term_meta( $copy->term_id, self::META_OLD_SLUG, false ) );

		if ( true !== wp_delete_term( $copy->term_id, Taxonomies::TAXONOMY_PROCEDURES ) ) {
			return false;
		}

		foreach ( $old_slugs as $old_slug ) {
			$this->remember_slug( $keep->term_id, $old_slug );
		}

		brag_book_log( "Procedure Term Sync: joined term {$copy->term_id} ({$copy->slug}) into {$keep->term_id}" );

		return true;
	}

	/**
	 * Give a term its new slug and remember the old one for the redirect.
	 *
	 * @since 4.9.9
	 * @param \WP_Term $term Term to rename.
	 * @param string   $slug New slug.
	 * @return \WP_Term The term.
	 */
	private function rename( \WP_Term $term, string $slug ): \WP_Term {
		$old_slug = $term->slug;

		if ( $old_slug !== $slug ) {
			$updated = wp_update_term( $term->term_id, Taxonomies::TAXONOMY_PROCEDURES, array( 'slug' => $slug ) );

			if ( is_wp_error( $updated ) ) {
				brag_book_log( "Procedure Term Sync: could not rename term {$term->term_id} to {$slug}: " . $updated->get_error_message() );
				return $term;
			}

			$this->remember_slug( $term->term_id, $old_slug );
		}

		// The address in use must not redirect.
		delete_term_meta( $term->term_id, self::META_OLD_SLUG, $slug );

		$renamed = get_term( $term->term_id, Taxonomies::TAXONOMY_PROCEDURES );

		return $renamed instanceof \WP_Term ? $renamed : $term;
	}

	/**
	 * Remember a slug a term had before.
	 *
	 * @since 4.9.9
	 * @param int    $term_id Term ID.
	 * @param string $slug    Old slug.
	 * @return void
	 */
	private function remember_slug( int $term_id, string $slug ): void {
		if ( ! in_array( $slug, get_term_meta( $term_id, self::META_OLD_SLUG, false ), true ) ) {
			add_term_meta( $term_id, self::META_OLD_SLUG, $slug );
		}
	}
}
