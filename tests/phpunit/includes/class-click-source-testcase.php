<?php
/**
 * Shared WP_UnitTestCase helpers.
 */
class Click_Source_TestCase extends WP_UnitTestCase {
	protected function setUp(): void {
		parent::setUp();
		unset( $_GET['wc-ajax'], $_GET['wc-api'] );
		$_SERVER['REQUEST_URI'] = '/';
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_doing_ajax', '__return_false' );
	}

	protected function tearDown(): void {
		unset( $_GET['wc-ajax'], $_GET['wc-api'] );
		$_SERVER['REQUEST_URI'] = '/';
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_doing_ajax', '__return_false' );
		parent::tearDown();
	}

	protected function skip_without_woocommerce() {
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'wc_get_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is required for this test.' );
		}
	}

	protected function ensure_agg_tables() {
		$_SERVER['REQUEST_URI'] = '/wp-admin/';
		unset( $GLOBALS['wp_query'] );
		$this->assertTrue( click_source_schema_install( true ), 'schema install should succeed in tests' );
		update_option( 'click_source_schema_agg', '1' );
	}

	/**
	 * @return WC_Order
	 */
	protected function make_counted_order( $total = 19.99 ) {
		$this->skip_without_woocommerce();
		if ( function_exists( 'wc_create_order' ) ) {
			$order = wc_create_order( [ 'status' => 'pending' ] );
		} else {
			$order = new WC_Order();
			$order->set_status( 'pending' );
		}
		$this->assertNotWPError( $order );
		$order->set_currency( 'USD' );
		$order->set_total( $total );
		$order->set_date_created( time() );
		$order->update_meta_data( '_click_source_last_channel', 'sms' );
		$order->update_meta_data( '_click_source_last_medium', 'blast' );
		$order->update_meta_data( '_click_source_last_campaign', 'july-flash-sale' );
		$order->update_meta_data( '_click_source_last_creative', 'phpunit-cr-' . wp_generate_password( 8, false, false ) );
		$order->update_meta_data( '_click_source_last_link', 'phpunit-link' );
		remove_all_actions( 'woocommerce_order_status_changed' );
		remove_all_actions( 'woocommerce_after_order_object_save' );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertGreaterThan( 0, $order->get_id(), 'order must be persisted' );
		return wc_get_order( $order->get_id() );
	}

	protected function agg_retry_scheduled( $order_id ) {
		$order_id = absint( $order_id );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'click_source_retry_agg_sync', [ $order_id ], CLICK_SOURCE_AS_GROUP ) ) {
			return true;
		}
		if ( wp_next_scheduled( 'click_source_retry_agg_sync', [ $order_id ] ) ) {
			return true;
		}
		return (int) get_transient( 'click_source_agg_retry_' . $order_id ) > 0;
	}

	protected function agg_combo_orders_from_snapshot( $snapshot ) {
		global $wpdb;
		$day = (string) ( $snapshot['day'] ?? '' );
		$key = (string) ( $snapshot['key'] ?? '' );
		if ( '' === $day || '' === $key ) {
			return 0;
		}
		$table = click_source_table( 'agg_combos' );
		$val   = $wpdb->get_var( $wpdb->prepare(
			"SELECT orders FROM {$table} WHERE day = %s AND combo_hash = %s",
			$day,
			md5( $key )
		) );
		return (int) $val;
	}

	protected function agg_combo_orders( $order ) {
		return $this->agg_combo_orders_from_snapshot( click_source_agg_order_snapshot( $order ) );
	}
}
