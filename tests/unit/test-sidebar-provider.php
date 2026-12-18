<?php
/**
 * Self-check: on a provider page the procedure menu lists only that
 * provider's procedures, with that provider's case counts. No framework —
 * run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-sidebar-provider.php
 */

namespace BRAGBookGallery\Includes\Extend {
	final class Taxonomies {
		const TAXONOMY_PROCEDURES = 'brag_book_procedures';
		const TAXONOMY_PROVIDERS  = 'brag_book_providers';
	}
	final class Post_Types {
		const POST_TYPE_CASES = 'brag_book_cases';
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Term {
		public int $term_id;
		public string $name;
		public string $slug;
		public int $parent;
		public int $count;
		public int $object_id = 0;

		public function __construct( int $id, string $name, int $parent = 0, int $count = 0 ) {
			$this->term_id = $id;
			$this->name    = $name;
			$this->slug    = strtolower( str_replace( ' ', '-', $name ) );
			$this->parent  = $parent;
			$this->count   = $count;
		}
	}

	// Body → Tummy Tuck (11), Liposuction (12); Face → Facelift (21).
	$GLOBALS['test_terms'] = [
		new WP_Term( 1, 'Body' ),
		new WP_Term( 2, 'Face' ),
		new WP_Term( 11, 'Tummy Tuck', 1, 9 ),
		new WP_Term( 12, 'Liposuction', 1, 5 ),
		new WP_Term( 21, 'Facelift', 2, 4 ),
	];
	// Provider term 50 has two published cases, both Tummy Tuck.
	$GLOBALS['test_provider_posts'] = [ 50 => [ 100, 101 ] ];
	$GLOBALS['test_post_terms']     = [ 100 => [ 11 ], 101 => [ 11 ] ];

	class WP_Query {
		public array $posts;

		public function __construct( array $args ) {
			$term_id     = $args['tax_query'][0]['terms'][0] ?? 0;
			$this->posts = $GLOBALS['test_provider_posts'][ $term_id ] ?? [];
		}
	}

	function get_terms( array $args ) {
		return array_values(
			array_filter(
				$GLOBALS['test_terms'],
				static fn( $t ) => $t->parent === $args['parent']
			)
		);
	}
	function wp_get_object_terms( $object_ids, $taxonomy, $args = [] ) {
		$rows = [];
		foreach ( (array) $object_ids as $post_id ) {
			foreach ( $GLOBALS['test_post_terms'][ $post_id ] ?? [] as $term_id ) {
				$row            = new WP_Term( $term_id, 'x' );
				$row->object_id = $post_id;
				$rows[]         = $row;
			}
		}
		return $rows;
	}
	function get_term( $term_id, $taxonomy = '' ) {
		return 50 === $term_id ? new WP_Term( 50, 'Dr Jane Smith' ) : null;
	}
	function add_query_arg( $key, $value, $url ) {
		return $url . '?' . $key . '=' . $value;
	}
	function get_term_meta( ...$args ) {
		return '';
	}
	function get_option( $name, $default = false ) {
		return $default;
	}
	function get_term_link( $term ) {
		return 'https://example.test/' . $term->slug;
	}
	function is_wp_error( $value ) {
		return false;
	}
	function esc_attr( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES );
	}
	function esc_html( $value ) {
		return esc_attr( $value );
	}
	function esc_url( $value ) {
		return (string) $value;
	}
	function __( $value ) {
		return $value;
	}
	function shortcode_atts( $pairs, $atts ) {
		return array_merge( $pairs, (array) $atts );
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function sanitize_title( $value ) {
		return strtolower( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $value ) );
	}
	function get_term_by( $field, $value, $taxonomy ) {
		return 'dr-jane-smith' === $value ? new WP_Term( 50, 'Dr Jane Smith' ) : false;
	}

	require_once dirname( __DIR__, 2 ) . '/includes/shortcodes/class-sidebar-handler.php';

	$sidebar = ( new ReflectionClass( BRAGBookGallery\Includes\Shortcodes\Sidebar_Handler::class ) )->newInstanceWithoutConstructor();

	// Gallery page: every procedure.
	$all = $sidebar->generate_sidebar_html( true, true );
	assert( str_contains( $all, 'data-procedure-slug="liposuction"' ), 'gallery menu lost Liposuction' );
	assert( str_contains( $all, 'data-category="face"' ), 'gallery menu lost Face' );

	// Provider page: only the provider's procedure, with the provider's count.
	$provider = $sidebar->generate_sidebar_html( true, true, 50 );
	assert( str_contains( $provider, 'data-procedure-slug="tummy-tuck"' ), 'provider menu is missing Tummy Tuck' );
	assert( str_contains( $provider, 'Tummy Tuck <span class="brag-book-gallery-nav-count">(2)</span>' ), 'provider menu shows the wrong Tummy Tuck count' );
	assert( ! str_contains( $provider, 'liposuction' ), 'provider menu shows Liposuction' );
	assert( str_contains( $provider, 'href="https://example.test/tummy-tuck?provider=dr-jane-smith"' ), 'provider menu link does not carry the provider' );
	assert( ! str_contains( $all, '?provider=' ), 'gallery menu links carry a provider' );
	assert( ! str_contains( $provider, 'data-category="face"' ), 'provider menu shows the empty Face category' );

	// A procedure or case page reached from a provider keeps that provider through ?provider=.
	$_GET['provider'] = 'dr-jane-smith';
	assert( $sidebar->render_sidebar_shortcode( [] ) === trim( $provider ), '?provider= does not keep the provider menu' );
	$_GET['provider'] = 'no-such-doctor';
	$unknown = $sidebar->render_sidebar_shortcode( [] );
	assert( str_contains( $unknown, 'data-procedure-slug="liposuction"' ) && ! str_contains( $unknown, '?provider=' ), 'unknown ?provider= changed the menu' );
	unset( $_GET['provider'] );

	echo "OK\n";
}
