<?php
/**
 * Self-check: a WordPress case card carries the patient's age.
 *
 * The sync stores the age under `brag_book_gallery_patient_age`. The card must
 * print it as data-age, or the procedures grid builds no Age filter. No
 * framework — run from the plugin root with:
 *
 *     php tests/unit/test-case-card-age.php
 */

namespace BRAGBookGallery\Includes\Shortcodes\Traits {
	trait Trait_Provider_Query {}
	trait Trait_Location_Query {}
}

namespace BRAGBookGallery\Includes\Core {
	final class Settings_Helper {
		public static function get_gallery_columns(): int {
			return 3;
		}
	}
}

namespace BRAGBookGallery\Includes\Extend {
	final class Taxonomies {
		const TAXONOMY_PROCEDURES = 'brag_book_procedures';
	}
}

namespace BRAGBookGallery\Includes\Shortcodes {
	final class HTML_Renderer {
		public static function maybe_render_nudity_warning( ...$args ): string {
			return '';
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	// Post meta as the sync writes it.
	$GLOBALS['test_meta'] = [
		'brag_book_gallery_patient_age' => '34',
		'brag_book_gallery_gender'      => 'Female',
		'brag_book_gallery_ethnicity'   => 'Asian',
	];

	// Minimal stand-ins for the WordPress functions the card touches.
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['test_meta'][ $key ] ?? '';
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
	function esc_attr_e( $value ) {
		echo esc_attr( $value );
	}
	function __( $value ) {
		return $value;
	}
	function get_option( $name, $default = false ) {
		return $default;
	}
	function wp_get_post_terms( ...$args ) {
		return [];
	}
	function get_terms( ...$args ) {
		return [];
	}
	function get_term_meta( ...$args ) {
		return '';
	}
	function is_wp_error( $value ) {
		return false;
	}
	function is_tax( ...$args ) {
		return false;
	}
	function get_queried_object_id() {
		return 0;
	}
	function get_permalink( $post_id ) {
		return 'https://example.test/case/' . $post_id;
	}
	function wp_get_attachment_image_url( ...$args ) {
		return '';
	}
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	require_once dirname( __DIR__, 2 ) . '/includes/shortcodes/traits/trait-image-variants.php';
	require_once dirname( __DIR__, 2 ) . '/includes/shortcodes/class-cases-handler.php';

	$html = BRAGBookGallery\Includes\Shortcodes\Cases_Handler::render_wordpress_case_card(
		[
			'id'      => '101',
			'post_id' => 7,
			'images'  => [],
		]
	);

	assert( str_contains( $html, 'data-age="34"' ), 'card is missing data-age="34"' );
	assert( str_contains( $html, 'data-gender="female"' ), 'card is missing data-gender' );

	echo "OK\n";
}
