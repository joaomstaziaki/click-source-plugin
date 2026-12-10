<?php
/**
 * C1: /go/ must not run at include time; early handler is plugins_loaded only.
 */
class Test_Click_Source_C1_Go_Early extends WP_UnitTestCase {
	public function test_plugin_file_does_not_call_go_handler_at_include_time() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertNotFalse( $src );
		$this->assertDoesNotMatchRegularExpression(
			'/^\s*click_source_maybe_handle_go_early\s*\(\s*\)\s*;/m',
			$src,
			'click_source_maybe_handle_go_early() must not run at plugin include time (1.19.0 C1).'
		);
	}

	public function test_early_handler_guards_missing_wp_safe_redirect() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertStringContainsString( "function_exists( 'wp_safe_redirect' )", $src );
		$this->assertStringContainsString( "add_action( 'plugins_loaded', 'click_source_maybe_handle_go_early'", $src );
	}

	public function test_maybe_handle_go_early_is_hooked_on_plugins_loaded_at_min_priority() {
		$priority = has_action( 'plugins_loaded', 'click_source_maybe_handle_go_early' );
		$this->assertNotFalse( $priority );
		$min = defined( 'PHP_INT_MIN' ) ? PHP_INT_MIN : -99999;
		$this->assertSame( $min, (int) $priority );
	}

	public function test_template_redirect_remains_fallback() {
		$this->assertNotFalse( has_action( 'template_redirect', 'click_source_handle_go_request' ) );
	}

	public function test_plugin_file_loads_without_wp_safe_redirect() {
		$script = dirname( __DIR__ ) . '/bin/assert-include-without-pluggable.php';
		$php    = getenv( 'WP_PHP_BINARY' ) ?: PHP_BINARY;
		$cmd    = escapeshellarg( $php ) . ' ' . escapeshellarg( $script );
		$output = [];
		$code   = 0;
		exec( $cmd, $output, $code );
		$this->assertSame( 0, $code, implode( "\n", $output ) );
		$this->assertContains( 'include-ok', $output );
	}
}
