<?php
/**
 * Finding 4: schema install is not a storefront /go/ path.
 */
class Test_Click_Source_Schema_Not_On_Storefront extends WP_UnitTestCase {
	public function test_schema_migrate_admin_is_admin_init_only() {
		$this->assertNotFalse( has_action( 'admin_init', 'click_source_schema_maybe_migrate_admin' ) );
		$this->assertFalse( has_action( 'init', 'click_source_schema_maybe_migrate_admin' ) );
		$this->assertFalse( has_action( 'init', 'click_source_schema_install' ) );
		$this->assertFalse( has_action( 'template_redirect', 'click_source_schema_install' ) );
		$this->assertFalse( has_action( 'plugins_loaded', 'click_source_schema_install' ) );
		$this->assertNotFalse( has_action( 'click_source_schema_migrate', 'click_source_schema_maybe_migrate' ) );
	}

	public function test_schema_install_skips_go_requests() {
		$_SERVER['REQUEST_URI'] = '/go/phpunit-schema-skip/';
		delete_option( 'click_source_schema_clicks' );
		delete_option( 'click_source_schema_install_failed' );
		delete_option( 'click_source_schema_install_failures' );

		$this->assertSame( 'phpunit-schema-skip', click_source_go_slug_from_request() );
		$this->assertFalse( click_source_schema_install( false ) );
		$this->assertNotSame( '1', (string) get_option( 'click_source_schema_clicks', '' ) );
	}

	public function test_schema_install_runs_on_activate_force() {
		delete_option( 'click_source_schema_install_failed' );
		$_SERVER['REQUEST_URI'] = '/wp-admin/plugins.php';
		unset( $GLOBALS['wp_query'] );
		global $wpdb;
		$result = click_source_schema_install( true );
		$this->assertTrue(
			$result,
			'last_error=' . $wpdb->last_error . ' clicks=' . click_source_table( 'clicks' ) . ' tables=' . implode( ',', (array) $wpdb->get_col( 'SHOW TABLES' ) )
		);
		$this->assertSame( '1', (string) get_option( 'click_source_schema_clicks', '' ) );
	}

	public function test_init_callbacks_do_not_install_schema() {
		global $wp_filter;
		if ( empty( $wp_filter['init'] ) ) {
			$this->markTestSkipped( 'No init hooks registered.' );
		}
		foreach ( $wp_filter['init']->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn = $cb['function'];
				if ( is_string( $fn ) ) {
					$this->assertNotSame( 'click_source_schema_install', $fn );
					$this->assertNotSame( 'click_source_schema_maybe_migrate', $fn );
					$this->assertNotSame( 'click_source_schema_maybe_migrate_admin', $fn );
				}
			}
		}
	}
}
