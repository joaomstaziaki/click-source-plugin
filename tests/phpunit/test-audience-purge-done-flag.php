<?php
/**
 * Legacy audience purge was retired in 2.0.2: the worker is a no-op that never
 * deletes historical audience data and never fabricates the done flag.
 */
class Test_Click_Source_Audience_Purge_Done_Flag extends WP_UnitTestCase {
	public function test_purge_work_is_a_no_op_and_never_fabricates_the_done_flag() {
		delete_option( 'click_source_audience_removed_version' );

		$post_id = self::factory()->post->create();
		add_post_meta( $post_id, '_click_source_indirect_channel', 'sms' );

		$this->assertFalse( click_source_audience_purge_work() );
		$this->assertFalse( click_source_audience_purge_done() );
		$this->assertSame( '', (string) get_option( 'click_source_audience_removed_version', '' ) );
		$this->assertSame( 'sms', (string) get_post_meta( $post_id, '_click_source_indirect_channel', true ) );
	}

	public function test_done_flag_reflects_the_recorded_option_only() {
		update_option( 'click_source_audience_removed_version', CLICK_SOURCE_AUDIENCE_REMOVED_VERSION, false );
		$this->assertTrue( click_source_audience_purge_done() );

		delete_option( 'click_source_audience_removed_version' );
		$this->assertFalse( click_source_audience_purge_done() );
	}
}
