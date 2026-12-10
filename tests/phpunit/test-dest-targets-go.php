<?php
/**
 * M4: same-site /go/ destinations loop; extra-host /go/ is not a same-site loop.
 */
class Test_Click_Source_Dest_Targets_Go extends WP_UnitTestCase {
	public function test_rejects_same_site_go_paths() {
		$this->assertTrue( click_source_dest_targets_go( home_url( '/go/other/' ) ) );
		$this->assertTrue( click_source_dest_targets_go( home_url( '/go/' ) ) );
		$this->assertTrue( click_source_dest_targets_go( '/go/relative-slug' ) );
	}

	public function test_allows_shop_and_plain_store_paths() {
		$this->assertFalse( click_source_dest_targets_go( home_url( '/shop/' ) ) );
		$this->assertFalse( click_source_dest_targets_go( home_url( '/' ) ) );
	}

	public function test_extra_host_go_is_not_treated_as_same_site_loop() {
		$this->assertFalse( click_source_dest_targets_go( 'https://extra-host.example/go/loop' ) );
		$this->assertFalse( click_source_dest_targets_go( 'https://www.extra-host.example/go/x' ) );
	}

	public function test_subdomain_non_go_is_not_a_loop() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$root = preg_replace( '/^www\./', '', (string) $host );
		$this->assertFalse( click_source_dest_targets_go( 'https://offers.' . $root . '/funnel' ) );
	}
}
