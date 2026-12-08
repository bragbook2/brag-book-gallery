<?php
/**
 * Self-check: a case page's <title> reads "{procedure} Before & After #{case ID}"
 * and the API's own "{procedure} {number}" title gains Before & After; nothing changes on other pages.
 * No framework — run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-case-page-title.php
 */

namespace BRAGBookGallery\Includes\Core {
	trait Trait_Api {}
}

namespace BRAGBookGallery\Includes\Shortcodes\Traits {
	trait Trait_Image_Variants {}
}

namespace BRAGBookGallery\Includes\Extend {
	final class Post_Types {
		const POST_TYPE_CASES = 'brag_book_cases';
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['test_is_case'] = true;
	$GLOBALS['test_meta']    = [];

	function is_singular( $post_type ) {
		return $GLOBALS['test_is_case'];
	}
	function get_queried_object_id() {
		return 7;
	}
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['test_meta'][ $key ] ?? '';
	}
	function get_post_field( $field, $post_id ) {
		return 'Breast Augmentation 2 #25076';
	}
	function __( $value ) {
		return $value;
	}

	require_once dirname( __DIR__, 2 ) . '/includes/shortcodes/class-case-handler.php';

	$handler = ( new ReflectionClass( BRAGBookGallery\Includes\Shortcodes\Case_Handler::class ) )->newInstanceWithoutConstructor();
	$seo     = 'Breast Augmentation 2 #25076 - bragbook';

	// No API title: the post title part becomes the default title.
	assert( 'Breast Augmentation 2 Before & After #25076 - bragbook' === $handler->filter_case_page_title( $seo ), 'case title not rewritten' );

	$parts = $handler->filter_case_title_parts( [ 'title' => 'Breast Augmentation 2 #25076', 'site' => 'bragbook' ] );
	assert( 'Breast Augmentation 2 Before & After #25076' === $parts['title'], 'core title part not rewritten' );
	assert( 'bragbook' === $parts['site'], 'site part changed' );

	// The API's own title, "{procedure} {number}", wins and gains Before & After.
	$GLOBALS['test_meta']['brag_book_gallery_seo_page_title'] = 'Breast Augmentation 2 9018';
	assert( 'Breast Augmentation 2 Before & After 9018' === $handler->filter_case_page_title( 'Breast Augmentation 2 9018' ), 'API title missing Before & After' );
	assert( $seo === $handler->filter_case_page_title( $seo ), 'post title used despite API title' );

	// An API title that already says it, or has no number, is left alone.
	$GLOBALS['test_meta']['brag_book_gallery_seo_page_title'] = 'Facelift Before & After 3541';
	assert( 'Facelift Before & After 3541' === $handler->filter_case_page_title( 'Facelift Before & After 3541' ), 'Before & After added twice' );
	$GLOBALS['test_meta']['brag_book_gallery_seo_page_title'] = 'Our best facelift result';
	assert( 'Our best facelift result' === $handler->filter_case_page_title( 'Our best facelift result' ), 'custom API title changed' );

	// Other views are left alone.
	$GLOBALS['test_meta']    = [];
	$GLOBALS['test_is_case'] = false;
	assert( $seo === $handler->filter_case_page_title( $seo ), 'non-case page title changed' );

	echo "OK\n";
}
