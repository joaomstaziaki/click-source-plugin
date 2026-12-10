<?php
/**
 * M1 / L2: cookie journey normalization.
 */
class Test_Click_Source_Normalize_Touches extends WP_UnitTestCase {
	public function test_strips_unknown_keys() {
		$out = click_source_attrib_normalize_touches(
			[
				[
					'ch'   => 'sms',
					'md'   => 'blast',
					'evil' => '<script>',
					'foo'  => 'bar',
				],
			]
		);
		$this->assertCount( 1, $out );
		$this->assertSame( 'sms', $out[0]['ch'] );
		$this->assertSame( 'blast', $out[0]['md'] );
		$this->assertArrayNotHasKey( 'evil', $out[0] );
		$this->assertArrayNotHasKey( 'foo', $out[0] );
	}

	public function test_array_values_do_not_become_array_string() {
		$out = click_source_attrib_normalize_touches(
			[
				[
					'ch'  => [ 'nested' ],
					'md'  => 'blast',
					'cmp' => 'july',
				],
			]
		);
		$this->assertCount( 1, $out );
		$this->assertArrayNotHasKey( 'ch', $out[0] );
		$this->assertSame( 'blast', $out[0]['md'] );
		$this->assertNotContains( 'Array', $out[0] );
	}

	public function test_caps_value_length() {
		$out = click_source_attrib_normalize_touches( [ [ 'ch' => str_repeat( 'a', 200 ) ] ] );
		$this->assertCount( 1, $out );
		$this->assertSame( 100, click_source_text_length( $out[0]['ch'] ) );
	}

	public function test_caps_journey_to_ten() {
		$many = [];
		for ( $i = 0; $i < 12; $i++ ) {
			$many[] = [ 'ch' => 'sms', 'cr' => 'item-' . $i ];
		}
		$out = click_source_attrib_normalize_touches( $many );
		$this->assertCount( 10, $out );
		$this->assertSame( 'item-2', $out[0]['cr'] );
		$this->assertSame( 'item-11', $out[9]['cr'] );
	}

	public function test_skips_non_array_touches() {
		$out = click_source_attrib_normalize_touches( [ 'junk', 12, null, [ 'ch' => 'email' ] ] );
		$this->assertCount( 1, $out );
		$this->assertSame( 'email', $out[0]['ch'] );
	}
}
