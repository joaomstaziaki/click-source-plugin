<?php
/**
 * Report branch AJAX must accept Y-m-d strings, not recast them as timestamps.
 */
class Test_Click_Source_Report_Branch extends Click_Source_TestCase {
	public function test_sql_day_keeps_ymd_strings() {
		$this->assertSame( '2026-08-01', click_source_attrib_sql_day( '2026-08-01' ) );
		$this->assertNotSame( '2026-08-01', click_source_attrib_day( '2026-08-01' ) );
	}

	public function test_channel_expand_lists_campaigns() {
		$this->ensure_agg_tables();
		global $wpdb;
		$day = '2026-08-20';
		$wpdb->insert(
			click_source_table( 'agg_combos' ),
			[
				'day'        => $day,
				'combo_hash' => md5( 'branch-sms-july' ),
				'channel'    => 'sms',
				'medium'     => 'blast',
				'campaign'   => 'july-flash-sale',
				'creative'   => 'jul21-sms1',
				'link'       => 'july-flash',
				'orders'     => 3,
				'revenue'    => 99.5,
			]
		);
		$html = click_source_attrib_report_branch_html( $day, $day, 'Channel', [ 'sms' ] );
		$this->assertStringContainsString( 'july-flash-sale', $html );
		$this->assertStringNotContainsString( 'No further breakdown', $html );
	}
}
