<?php
/**
 * Self-check: a procedure renamed in the BRAGBook app updates its WordPress
 * term instead of adding a second one. No framework — run from the plugin
 * root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-procedure-rename.php
 */

namespace BRAGBookGallery\Includes\Extend {
	class Taxonomies {
		public const TAXONOMY_PROCEDURES = 'brag_book_procedures';
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Term {
		public function __construct( public int $term_id, public string $name, public string $slug, public int $parent ) {}
	}
	class WP_Error {
		public function get_error_message(): string {
			return 'error';
		}
	}

	// A small in-memory term store.
	class Store {
		public static array $terms   = [];
		public static array $meta    = [];
		public static array $objects = [];
		public static int $next      = 100;
		public static ?int $fail_move = null;

		public static function reset(): void {
			self::$terms     = [];
			self::$meta      = [];
			self::$objects   = [];
			self::$next      = 100;
			self::$fail_move = null;
		}
		public static function add( string $slug, int $api_id, int $parent = 0, array $objects = [] ): int {
			$id                 = self::$next++;
			self::$terms[ $id ] = new WP_Term( $id, $slug, $slug, $parent );
			self::$meta[ $id ]  = [ 'procedure_id' => [ (string) $api_id ] ];
			foreach ( $objects as $object ) {
				self::$objects[ $object ][] = $id;
			}
			return $id;
		}
		public static function slugs(): array {
			return array_map( static fn( $term ) => $term->slug, self::$terms );
		}
	}

	function brag_book_log( $message ): void {}
	function sanitize_title( string $title ): string {
		return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' );
	}
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
	function get_term( int $id ) {
		return isset( Store::$terms[ $id ] ) ? clone Store::$terms[ $id ] : null;
	}
	function get_term_by( string $field, $value ) {
		foreach ( Store::$terms as $term ) {
			if ( $term->slug === $value ) {
				return clone $term;
			}
		}
		return false;
	}
	function get_terms( array $args ): array {
		return array_values( array_filter( Store::$terms, static function ( $term ) use ( $args ) {
			if ( isset( $args['parent'] ) && $term->parent !== $args['parent'] ) {
				return false;
			}
			return ! isset( $args['meta_key'] )
				|| in_array( (string) $args['meta_value'], Store::$meta[ $term->term_id ][ $args['meta_key'] ] ?? [], true );
		} ) );
	}
	function get_term_meta( int $id, string $key, bool $single = false ) {
		$values = Store::$meta[ $id ][ $key ] ?? [];
		return $single ? ( $values[0] ?? '' ) : $values;
	}
	function add_term_meta( int $id, string $key, $value ): void {
		Store::$meta[ $id ][ $key ][] = $value;
	}
	function delete_term_meta( int $id, string $key, $value ): void {
		Store::$meta[ $id ][ $key ] = array_values( array_diff( Store::$meta[ $id ][ $key ] ?? [], [ $value ] ) );
	}
	function wp_update_term( int $id, string $taxonomy, array $args ) {
		foreach ( Store::$terms as $term ) {
			if ( isset( $args['slug'] ) && $term->slug === $args['slug'] && $term->term_id !== $id ) {
				return new WP_Error();
			}
		}
		foreach ( $args as $key => $value ) {
			Store::$terms[ $id ]->$key = $value;
		}
		return [ 'term_id' => $id ];
	}
	function get_objects_in_term( int $id ): array {
		return array_keys( array_filter( Store::$objects, static fn( $ids ) => in_array( $id, $ids, true ) ) );
	}
	function wp_set_object_terms( int $object, int $id, string $taxonomy, bool $append ) {
		assert( $append, 'a case keeps its other procedures' );
		if ( Store::$fail_move === $object ) {
			return new WP_Error();
		}
		Store::$objects[ $object ] = array_values( array_unique( [ ...Store::$objects[ $object ], $id ] ) );
		return [ $id ];
	}
	function wp_delete_term( int $id ) {
		unset( Store::$terms[ $id ], Store::$meta[ $id ] );
		foreach ( Store::$objects as $object => $ids ) {
			Store::$objects[ $object ] = array_values( array_diff( $ids, [ $id ] ) );
		}
		return true;
	}

	require dirname( __DIR__, 2 ) . '/includes/sync/class-procedure-term-sync.php';

	$category = static fn( int $id, string $slug, array $procedures = [] ): array => [
		'id'         => $id,
		'name'       => $slug,
		'slug'       => $slug,
		'procedures' => array_map(
			static fn( $api_id, $child ) => [ 'id' => $api_id, 'name' => $child, 'slug' => $child ],
			array_column( $procedures, 0 ),
			array_column( $procedures, 1 )
		),
	];
	$find = static function ( array $feed, int $c, ?int $p = null, ?int $parent = null ): ?WP_Term {
		$sync = new \BRAGBookGallery\Includes\Sync\Procedure_Term_Sync( $feed );
		return $sync->find_term( null === $p ? $feed[ $c ] : $feed[ $c ]['procedures'][ $p ], $parent );
	};
	$old = 'brag_book_gallery_old_slug';

	// Renamed: the same term gets the new slug and remembers the old one.
	Store::reset();
	$body = Store::add( 'body', 1 );
	$arm  = Store::add( 'arm-lift', 10, $body, [ 7 ] );
	$term = $find( [ $category( 1, 'body', [ [ 10, 'arm-lifts' ] ] ) ], 0, 0, $body );
	assert( $arm === $term->term_id && 'arm-lifts' === $term->slug, 'the term is renamed in place' );
	assert( [ 'arm-lift' ] === get_term_meta( $arm, $old ) );
	assert( 2 === count( Store::$terms ) );

	// Renamed back: the address in use is no longer an old one.
	$term = $find( [ $category( 1, 'body', [ [ 10, 'arm-lift' ] ] ) ], 0, 0, $body );
	assert( $arm === $term->term_id && 'arm-lift' === $term->slug );
	assert( [ 'arm-lifts' ] === get_term_meta( $arm, $old ) );

	// Unchanged, and new.
	assert( $arm === $find( [ $category( 1, 'body', [ [ 10, 'arm-lift' ] ] ) ], 0, 0, $body )->term_id );
	assert( null === $find( [ $category( 1, 'body', [ [ 10, 'arm-lift' ], [ 11, 'tummy' ] ] ) ], 0, 1, $body ) );

	// A copy from an earlier sync: the oldest term stays and gets every case.
	Store::reset();
	$body = Store::add( 'body', 1 );
	$arm  = Store::add( 'arm-lift', 10, $body, [ 7, 8 ] );
	$copy = Store::add( 'arm-lifts', 10, $body, [ 8, 9 ] );
	$leg  = Store::add( 'leg-lift', 12, $body, [ 9 ] );
	$feed = [ $category( 1, 'body', [ [ 10, 'arm-lifts' ], [ 12, 'leg-lift' ] ] ) ];
	$term = $find( $feed, 0, 0, $body );
	assert( $arm === $term->term_id && 'arm-lifts' === $term->slug );
	assert( ! isset( Store::$terms[ $copy ] ), 'the copy is gone' );
	assert( [ $arm ] === Store::$objects[7] && [ $arm ] === Store::$objects[8] );
	assert( [ $leg, $arm ] === Store::$objects[9], 'a case keeps its other procedure' );
	assert( [ 'arm-lift' ] === get_term_meta( $arm, $old ) );

	// The copy is kept when a case cannot be moved.
	Store::reset();
	$body = Store::add( 'body', 1 );
	$arm  = Store::add( 'arm-lift', 10, $body, [ 7 ] );
	$copy = Store::add( 'arm-lifts', 10, $body, [ 9 ] );
	Store::$fail_move = 9;
	assert( $copy === $find( $feed, 0, 0, $body )->term_id );
	assert( isset( Store::$terms[ $arm ], Store::$terms[ $copy ] ) && [ $copy ] === Store::$objects[9] );

	// The term with the current slug was joined before a later copy failed: the
	// result is a term that still exists.
	Store::reset();
	$body = Store::add( 'body', 1 );
	$arm  = Store::add( 'arm-lift', 10, $body );
	Store::add( 'arm-lifts', 10, $body, [ 8 ] );
	Store::add( 'arms-lift', 10, $body, [ 9 ] );
	Store::$fail_move = 9;
	assert( $arm === $find( $feed, 0, 0, $body )->term_id );

	// The term with the current slug is in another category: not joined.
	Store::reset();
	$a     = Store::add( 'a', 1 );
	$b     = Store::add( 'b', 2 );
	$stale = Store::add( 'lift-old', 10, $a );
	$lift  = Store::add( 'lift', 10, $b );
	$two   = [ $category( 1, 'a', [ [ 10, 'lift' ] ] ), $category( 2, 'b', [ [ 10, 'lift' ] ] ) ];
	assert( $lift === $find( $two, 0, 0, $a )->term_id );
	assert( isset( Store::$terms[ $stale ], Store::$terms[ $lift ] ) );

	// One procedure in two categories stays two terms, each renamed in place.
	Store::reset();
	$a    = Store::add( 'a', 1 );
	$b    = Store::add( 'b', 2 );
	$in_a = Store::add( 'lift-a', 10, $a );
	$in_b = Store::add( 'lift-b', 10, $b );
	$feed = [ $category( 1, 'a', [ [ 10, 'lifts-a' ] ] ), $category( 2, 'b', [ [ 10, 'lifts-b' ] ] ) ];
	assert( $in_b === $find( $feed, 1, 0, $b )->term_id );
	assert( $in_a === $find( $feed, 0, 0, $a )->term_id );
	assert( 4 === count( Store::$terms ) );

	// Added to a third category while the first is renamed: a new term.
	$c    = Store::add( 'c', 3 );
	$feed = [ $category( 3, 'c', [ [ 10, 'lift-c' ] ] ), $category( 1, 'a', [ [ 10, 'new-a' ] ] ) ];
	assert( null === $find( $feed, 0, 0, $c ) );

	// Moved to another category and renamed in one go.
	Store::reset();
	$a    = Store::add( 'a', 1 );
	$b    = Store::add( 'b', 2 );
	$lift = Store::add( 'lift', 10, $a );
	assert( $lift === $find( [ $category( 1, 'a' ), $category( 2, 'b', [ [ 10, 'lifts' ] ] ) ], 1, 0, $b )->term_id );

	// Category copies join, and their procedures follow. A procedure with the
	// same ID as the category is not touched.
	Store::reset();
	$body  = Store::add( 'body', 1 );
	$copy  = Store::add( 'body-new', 1 );
	$child = Store::add( 'tummy', 1, $copy );
	$term  = $find( [ $category( 1, 'body-new', [ [ 1, 'tummy' ] ] ) ], 0 );
	assert( $body === $term->term_id && 'body-new' === $term->slug );
	assert( $body === Store::$terms[ $child ]->parent && 'tummy' === Store::$terms[ $child ]->slug );

	// The new slug belongs to another procedure: nothing is joined.
	Store::reset();
	$body  = Store::add( 'body', 1 );
	$arm   = Store::add( 'arm-lift', 10, $body );
	$other = Store::add( 'arm-lifts', 99, $body );
	assert( $other === $find( [ $category( 1, 'body', [ [ 10, 'arm-lifts' ] ] ) ], 0, 0, $body )->term_id );
	assert( 3 === count( Store::$terms ) );

	echo "OK\n";
}
