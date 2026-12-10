<?php
/**
 * 2.0.4: the Tracking Links catalog answers under the wc- alias with the same guard.
 */
class Test_Click_Source_Rest_Wc_Namespace extends Click_Source_TestCase {
	public function test_both_namespaces_register_the_links_route() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/click_source/v1/links', $routes );
		$this->assertArrayHasKey( '/' . CLICK_SOURCE_REST_WC_NAMESPACE . '/links', $routes );
	}

	public function test_the_alias_refuses_an_anonymous_reader() {
		wp_set_current_user( 0 );
		$request  = new WP_REST_Request( 'GET', '/' . CLICK_SOURCE_REST_WC_NAMESPACE . '/links' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 401, $response->get_status() );
	}

	public function test_the_alias_serves_a_shop_manager_the_same_envelope() {
		$user_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $user_id );

		$alias    = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . CLICK_SOURCE_REST_WC_NAMESPACE . '/links' ) );
		$original = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/click_source/v1/links' ) );

		$this->assertSame( 200, $alias->get_status() );
		$this->assertSame( 200, $original->get_status() );
		$this->assertSame( $original->get_data(), $alias->get_data() );
		$this->assertSame( CLICK_SOURCE_EXPORT_SCHEMA_VERSION, $alias->get_data()['export_schema_version'] );
	}
}
