<?php
/**
 * Finding 2: Place Order and wc-api defer aggregate table work.
 */
class Test_Click_Source_Agg_Should_Defer extends Click_Source_TestCase {
	public function test_defers_classic_checkout_ajax() {
		$_GET['wc-ajax'] = 'checkout';
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertTrue( click_source_agg_should_defer() );
	}

	public function test_does_not_defer_checkout_ajax_without_doing_ajax() {
		$_GET['wc-ajax'] = 'checkout';
		add_filter( 'wp_doing_ajax', '__return_false' );
		$_SERVER['REQUEST_URI'] = '/';
		$this->assertFalse( click_source_is_customer_checkout_request() );
	}

	public function test_defers_store_api_checkout() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout';
		$this->assertTrue( click_source_agg_should_defer() );
	}

	public function test_defers_wc_api_query_and_path() {
		$_GET['wc-api'] = 'wc_gateway_stripe';
		$this->assertTrue( click_source_agg_should_defer() );

		unset( $_GET['wc-api'] );
		$_SERVER['REQUEST_URI'] = '/wc-api/paypal_ipn';
		$this->assertTrue( click_source_is_payment_callback_request() );
		$this->assertTrue( click_source_agg_should_defer() );
	}

	public function test_does_not_defer_wp_admin_rebuild() {
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
		$_GET['action']         = 'click_source_rebuild_step';
		$this->assertFalse( click_source_agg_should_defer() );
	}

	public function test_sync_enqueues_retry_instead_of_snapshot_on_checkout() {
		$this->ensure_agg_tables();
		$_GET['wc-ajax'] = 'checkout';
		add_filter( 'wp_doing_ajax', '__return_true' );

		$order = $this->make_counted_order();
		$ok    = click_source_agg_sync_order( $order, true );

		$this->assertFalse( $ok );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( '_click_source_agg_snapshot' ) );
		$this->assertTrue( $this->agg_retry_scheduled( $order->get_id() ) );
	}
}
