<?php
/**
 * Self-check: the consultation handler accepts what the form lets a visitor
 * send (no phone, curly apostrophes, accents) and still blocks spam. No
 * framework — run from the plugin root with:
 *
 *     php -d zend.assertions=1 tests/unit/test-consultation-validation.php
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'HOUR_IN_SECONDS', 3600 );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function add_data( $data, $code = '' ): void {}
	}

	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
	function esc_html__( string $text ): string {
		return $text;
	}
	function esc_html( string $text ): string {
		return $text;
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function sanitize_text_field( $value ): string {
		return trim( (string) $value );
	}
	function sanitize_textarea_field( $value ): string {
		return trim( (string) $value );
	}
	function sanitize_email( $value ): string {
		return trim( (string) $value );
	}
	function is_email( $value ) {
		return filter_var( $value, FILTER_VALIDATE_EMAIL );
	}
	function wp_kses( string $value ): string {
		return $value;
	}

	$root = dirname( __DIR__, 2 );
	foreach ( [ 'sanitizer', 'tools', 'rate-limit', 'api' ] as $trait ) {
		require_once $root . "/includes/core/trait-{$trait}.php";
	}
	require_once $root . '/includes/communications/class-communications.php';

	$class    = new ReflectionClass( \BRAGBookGallery\Includes\Communications\Communications::class );
	$handler  = $class->newInstanceWithoutConstructor();
	$validate = $class->getMethod( 'validate_form_data' );
	$content  = $class->getMethod( 'validate_content_security' );

	$check = static function ( array $changes ) use ( $handler, $validate, $content ) {
		$_POST = array_merge(
			[ 'name' => 'Ann', 'email' => 'ann@example.com', 'phone' => '(555) 555-0100', 'description' => 'Hello' ],
			$changes
		);
		$data  = $validate->invoke( $handler );
		return is_wp_error( $data ) ? $data->get_error_code() : ( is_wp_error( $result = $content->invoke( $handler, $data ) ) ? $result->get_error_code() : 'ok' );
	};

	assert( 'ok' === $check( [] ) );
	assert( 'ok' === $check( [ 'phone' => '' ] ), 'the form marks phone as optional' );
	assert( 'ok' === $check( [ 'description' => 'I’m interested — thanks 😊' ] ), 'phones type curly apostrophes' );
	assert( 'ok' === $check( [ 'name' => 'José Núñez' ] ), 'names have accents' );
	assert( 'missing_field' === $check( [ 'name' => '' ] ) );
	assert( 'missing_field' === $check( [ 'description' => '' ] ) );
	assert( 'invalid_email' === $check( [ 'email' => 'nope' ] ) );
	assert( 'suspicious_content' === $check( [ 'description' => 'Visit https://spam.example now' ] ) );
	assert( 'suspicious_content' === $check( [ 'description' => 'best casino' ] ) );

	echo "OK\n";
}
