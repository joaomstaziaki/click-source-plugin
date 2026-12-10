<?php
/**
 * R3-1 / R3-2: same-request status flips and trash/delete must update aggregates.
 */
class Test_Click_Source_Agg_Double_Transition extends Click_Source_TestCase {
	public function test_same_request_processing_then_cancelled_decrements() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 25.00 );

		$this->assertTrue( click_source_agg_sync_order( $order, true ) );
		$this->assertSame( 1, $this->agg_combo_orders( $order ) );

		$this->assertTrue( click_source_agg_sync_order( $order, true ) );
		$this->assertSame( 1, $this->agg_combo_orders( $order ), 'identical re-sync must not double-count' );

		$order->set_status( 'cancelled' );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( click_source_agg_sync_order( $order, false ) );
		$this->assertSame( 0, $this->agg_combo_orders( $order ) );
	}

	public function test_remove_order_decrements() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 18.50 );
		$this->assertTrue( click_source_agg_sync_order( $order, true ) );
		$this->assertSame( 1, $this->agg_combo_orders( $order ) );

		click_source_agg_remove_order( $order->get_id(), $order );
		$this->assertSame( 0, $this->agg_combo_orders( $order ) );

		click_source_agg_remove_order( $order->get_id(), $order );
		$this->assertSame( 0, $this->agg_combo_orders( $order ), 'second remove is a no-op' );
	}

	public function test_trash_decrements() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 11.00 );
		$this->assertTrue( click_source_agg_sync_order( $order, true ) );
		$snap = click_source_agg_order_snapshot( $order );
		$this->assertSame( 1, $this->agg_combo_orders_from_snapshot( $snap ) );

		$order->delete( false );
		$this->assertSame( 0, $this->agg_combo_orders_from_snapshot( $snap ) );
	}

	public function test_permanent_delete_decrements() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 13.00 );
		$this->assertTrue( click_source_agg_sync_order( $order, true ) );
		$snap = click_source_agg_order_snapshot( $order );
		$this->assertSame( 1, $this->agg_combo_orders_from_snapshot( $snap ) );

		$order->delete( true );
		$this->assertSame( 0, $this->agg_combo_orders_from_snapshot( $snap ) );
	}
}
