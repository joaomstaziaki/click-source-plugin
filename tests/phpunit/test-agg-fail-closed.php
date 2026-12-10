<?php
/**
 * Finding 5 / H1: failed agg bump does not save snapshot; Throwable rolls back.
 */
class Test_Click_Source_Agg_Fail_Closed extends Click_Source_TestCase {
	public function test_failed_table_bump_does_not_save_snapshot_and_schedules_retry() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 12.34 );

		global $wpdb;
		$inner = $wpdb;
		$wpdb  = new Click_Source_Failing_Wpdb( $inner );
		try {
			$ok = click_source_agg_sync_order( $order, true );
		} finally {
			$inner->last_error = '';
			$wpdb              = $inner;
		}

		$this->assertFalse( $ok );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( '_click_source_agg_snapshot' ) );
		$this->assertTrue( $this->agg_retry_scheduled( $order->get_id() ) );
	}

	public function test_throwable_rolls_back_and_does_not_save_snapshot() {
		$this->ensure_agg_tables();
		$order = $this->make_counted_order( 44.00 );

		global $wpdb;
		$inner  = $wpdb;
		$proxy  = new Click_Source_Throwing_Wpdb( $inner );
		$wpdb   = $proxy;

		try {
			$ok = click_source_agg_sync_order( $order, true );
		} finally {
			$wpdb = $inner;
		}

		$this->assertFalse( $ok );
		$this->assertTrue( $proxy->threw );
		$this->assertTrue( $proxy->rolled_back );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( '_click_source_agg_snapshot' ) );
		$this->assertTrue( $this->agg_retry_scheduled( $order->get_id() ) );
	}
}
