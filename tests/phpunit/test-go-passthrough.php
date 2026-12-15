<?php
/**
 * 2.0.8: /go/ forwards the visitor's own query params (gclid etc.) to the
 * destination, never the attribution keys, within hard size limits.
 */
class Test_Click_Source_Go_Passthrough extends WP_UnitTestCase {
	private $dest = 'https://store.example/shop/';
	private $args = [ 'ch' => 'google', 'md' => 'cpc', 'cmp' => 'holiday-ads', 'cr' => 'ad1' ];

	private function query_of( $url ) {
		$out = [];
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $out );
		return $out;
	}

	public function test_no_incoming_params_is_byte_identical_to_legacy_url() {
		$legacy = add_query_arg( $this->args, $this->dest );
		$this->assertSame( $legacy, click_source_go_redirect_url( $this->dest, $this->args, '' ) );
		$this->assertSame( $legacy, click_source_go_redirect_url( $this->dest, $this->args, null ) );
		$this->assertSame( $legacy, click_source_go_redirect_url( $this->dest, $this->args, '?' ) );
		$this->assertSame( $legacy, click_source_go_redirect_url( $this->dest, $this->args, 'ch=x&cmp=y&src=a.b&lk=z' ), 'dropped-only query must not change the URL' );
	}

	public function test_click_ids_are_forwarded_unchanged() {
		$url = click_source_go_redirect_url( $this->dest, $this->args, 'gclid=Cj0KCQ-abc_123&gbraid=0AAA&wbraid=1BBB&gad_source=1&gad_campaignid=99&fbclid=IwAR1&msclkid=m1&ttclid=t1&utm_term=shoes&utm_id=42' );
		$q   = $this->query_of( $url );
		$this->assertSame( 'Cj0KCQ-abc_123', $q['gclid'] );
		$this->assertSame( '0AAA', $q['gbraid'] );
		$this->assertSame( '1BBB', $q['wbraid'] );
		$this->assertSame( '1', $q['gad_source'] );
		$this->assertSame( '99', $q['gad_campaignid'] );
		$this->assertSame( 'IwAR1', $q['fbclid'] );
		$this->assertSame( 'm1', $q['msclkid'] );
		$this->assertSame( 't1', $q['ttclid'] );
		$this->assertSame( 'shoes', $q['utm_term'] );
		$this->assertSame( '42', $q['utm_id'] );
		$this->assertStringStartsWith( add_query_arg( $this->args, $this->dest ), $url, 'link args come first, exactly as before' );
	}

	public function test_attribution_keys_from_incoming_url_are_dropped() {
		$incoming = 'ch=bad&md=bad&cmp=bad&cr=bad&src=a.b.c.d&lk=bad&click_source_go=bad&CH=bad&gclid=keep';
		$q        = $this->query_of( click_source_go_redirect_url( $this->dest, $this->args, $incoming ) );
		foreach ( [ 'src', 'lk', 'click_source_go', 'CH' ] as $key ) {
			$this->assertArrayNotHasKey( $key, $q, $key );
		}
		$this->assertSame( 'google', $q['ch'] );
		$this->assertSame( 'cpc', $q['md'] );
		$this->assertSame( 'holiday-ads', $q['cmp'] );
		$this->assertSame( 'ad1', $q['cr'] );
		$this->assertSame( 'keep', $q['gclid'] );
	}

	public function test_incoming_utms_are_forwarded_for_ga4() {
		$incoming = 'utm_source=google&utm_medium=cpc&utm_campaign=holiday&utm_content=ag1&gclid=keep';
		$q        = $this->query_of( click_source_go_redirect_url( $this->dest, $this->args, $incoming ) );
		$this->assertSame( 'google', $q['utm_source'] );
		$this->assertSame( 'cpc', $q['utm_medium'] );
		$this->assertSame( 'holiday', $q['utm_campaign'] );
		$this->assertSame( 'ag1', $q['utm_content'] );
		$this->assertSame( 'holiday-ads', $q['cmp'], 'link values are untouched by forwarded UTMs' );
	}

	public function test_destination_utms_win_over_incoming_utms() {
		$url = click_source_go_redirect_url( 'https://store.example/landing/?utm_source=email&utm_medium=blast', $this->args, 'utm_source=google&utm_medium=cpc&utm_term=x' );
		$q   = $this->query_of( $url );
		$this->assertSame( 'email', $q['utm_source'] );
		$this->assertSame( 'blast', $q['utm_medium'] );
		$this->assertSame( 'x', $q['utm_term'] );
		$this->assertSame( 1, substr_count( $url, 'utm_source=' ) );
	}

	public function test_link_cmp_wins_when_link_has_no_md_and_incoming_sets_it() {
		$args = [ 'ch' => 'google', 'cmp' => 'holiday-ads' ];
		$url  = click_source_go_redirect_url( $this->dest, $args, 'md=cpc&utm_medium=cpc&cmp=other&gclid=x' );
		$q    = $this->query_of( $url );
		$this->assertArrayNotHasKey( 'md', $q, 'incoming md must never fill a blank link field' );
		$this->assertSame( 'cpc', $q['utm_medium'], 'UTMs are forwarded; the landing capture ignores them' );
		$this->assertSame( 'holiday-ads', $q['cmp'] );
		$this->assertSame( 'x', $q['gclid'] );
	}

	public function test_destination_params_are_kept_and_not_replaced() {
		$url = click_source_go_redirect_url( 'https://store.example/landing/?foo=1&a.b=dest', $this->args, 'foo=2&a.b=in&a_b=in2&bar=3' );
		$q   = $this->query_of( $url );
		$this->assertSame( '1', $q['foo'] );
		$this->assertSame( '3', $q['bar'] );
		$this->assertSame( 'dest', $q['a_b'], 'incoming a.b / a_b must not shadow the destination a.b once PHP folds keys' );
		$this->assertSame( 1, substr_count( $url, 'foo=' ) );
	}

	public function test_fragment_stays_at_the_end() {
		$url = click_source_go_redirect_url( 'https://store.example/landing/#pricing', $this->args, 'gclid=x' );
		$this->assertStringEndsWith( '&gclid=x#pricing', $url );
		$this->assertSame( 1, substr_count( $url, '#' ) );
	}

	public function test_bad_keys_arrays_and_control_chars_are_skipped() {
		$incoming = 'gclid[]=arr&gclid%5B0%5D=arr2&bad%20key=1&=novalue&' . str_repeat( 'k', 65 ) . '=long&ctl=a%0Ab&ok=1';
		$params   = click_source_go_forward_params( $incoming );
		$this->assertSame( [ 'ok' => '1' ], $params );
	}

	public function test_attribution_key_with_trailing_newline_is_dropped() {
		// "ch\n" used to pass the key regex ("$" matches before a final newline),
		// miss the drop list, and wp_sanitize_redirect() then stripped the %0A,
		// leaving a bare ch= on the landing URL that overrode the link's value.
		$this->assertSame( [], click_source_go_forward_params( 'ch%0A=bad&md%0A=bad&click_source_go%0A=slug&gclid%0A=x' ) );
		$url = click_source_go_redirect_url( $this->dest, [ 'ch' => 'google', 'cmp' => 'holiday-ads' ], 'ch%0A=bad&md%0A=stolen' );
		$this->assertStringNotContainsString( '%0A', $url );
		$this->assertStringNotContainsString( '%0a', $url );
		$this->assertSame( [ 'ch' => 'google', 'cmp' => 'holiday-ads' ], $this->query_of( wp_sanitize_redirect( $url ) ) );
	}

	public function test_dropped_keys_are_matched_after_php_key_folding() {
		// PHP turns "." and " " in query keys into "_" when building $_GET, so a
		// forwarded click.source.go arrives as the public click_source_go query var, fires
		// the /go/ handler again on the landing page and loops.
		$this->assertSame( [], click_source_go_forward_params( 'click.source.go=slug&CLICK.SOURCE.GO=slug&click%20source%20go=slug' ) );
		$url = click_source_go_redirect_url( $this->dest, $this->args, 'click.source.go=holiday-ads&gclid=keep' );
		$landing = $this->query_of( $url );
		$this->assertArrayNotHasKey( 'click_source_go', $landing );
		$this->assertSame( 'keep', $landing['gclid'] );
	}

	public function test_oversized_value_is_skipped_not_truncated() {
		$big    = str_repeat( 'x', CLICK_SOURCE_GO_FORWARD_MAX_VALUE_CHARS + 1 );
		$exact  = str_repeat( 'y', CLICK_SOURCE_GO_FORWARD_MAX_VALUE_CHARS );
		$params = click_source_go_forward_params( 'big=' . $big . '&exact=' . $exact );
		$this->assertArrayNotHasKey( 'big', $params );
		$this->assertSame( $exact, $params['exact'] );
	}

	public function test_param_count_limit() {
		$parts = [];
		for ( $i = 0; $i < CLICK_SOURCE_GO_FORWARD_MAX_PARAMS + 5; $i++ ) {
			$parts[] = 'p' . $i . '=' . $i;
		}
		$q = $this->query_of( click_source_go_redirect_url( $this->dest, $this->args, implode( '&', $parts ) ) );
		$this->assertArrayHasKey( 'p0', $q );
		$this->assertArrayHasKey( 'p' . ( CLICK_SOURCE_GO_FORWARD_MAX_PARAMS - 1 ), $q );
		$this->assertArrayNotHasKey( 'p' . CLICK_SOURCE_GO_FORWARD_MAX_PARAMS, $q );
		$this->assertCount( CLICK_SOURCE_GO_FORWARD_MAX_PARAMS + 4, $q, '20 forwarded + 4 link args' );
	}

	public function test_total_length_limit() {
		$v        = str_repeat( 'z', 500 );
		$incoming = 'a=' . $v . '&b=' . $v . '&c=' . $v . '&d=' . $v . '&e=' . $v; // 5 × 502 = 2,510 > 2,000
		$q        = $this->query_of( click_source_go_redirect_url( $this->dest, $this->args, $incoming ) );
		$this->assertArrayHasKey( 'a', $q );
		$this->assertArrayHasKey( 'c', $q );
		$this->assertArrayNotHasKey( 'd', $q );
		$this->assertArrayNotHasKey( 'e', $q );
	}

	public function test_special_characters_are_encoded() {
		$url = click_source_go_redirect_url( $this->dest, $this->args, 'q=a%20b%26c%3Dd%2Fe%3F%23&plus=1+2' );
		$this->assertStringContainsString( 'q=a%20b%26c%3Dd%2Fe%3F%23', $url );
		$this->assertStringContainsString( 'plus=1%202', $url );
		$this->assertSame( 1, substr_count( $url, '?' ) );
		$this->assertStringNotContainsString( '#', $url );
		$this->assertSame( 'store.example', wp_parse_url( $url, PHP_URL_HOST ) );
		$this->assertSame( '/shop/', wp_parse_url( $url, PHP_URL_PATH ) );
	}

	public function test_repeated_key_first_occurrence_wins() {
		$this->assertSame( [ 'gclid' => 'first' ], click_source_go_forward_params( 'gclid=first&gclid=second' ) );
	}

	public function test_forwarded_url_cannot_change_host_or_path() {
		$url = click_source_go_redirect_url( $this->dest, $this->args, 'x=%2F%2Fevil.example%2F&y=@evil.example&z=..%2F..%2Fwp-admin' );
		$this->assertSame( 'https', wp_parse_url( $url, PHP_URL_SCHEME ) );
		$this->assertSame( 'store.example', wp_parse_url( $url, PHP_URL_HOST ) );
		$this->assertSame( '/shop/', wp_parse_url( $url, PHP_URL_PATH ) );
		$this->assertNull( wp_parse_url( $url, PHP_URL_USER ) );
	}

	public function test_landing_touch_from_forwarded_url_merges_into_go_touch() {
		$url      = click_source_go_redirect_url( $this->dest, $this->args, 'gclid=abc&utm_source=google&utm_medium=cpc&utm_term=shoes&gad_source=1' );
		$touch    = click_source_attrib_touch_from_query( $this->query_of( $url ) );
		$go_touch = array_merge( $this->args, [ 'lk' => 'holiday-ads', 'time' => '2026-12-14 10:00' ] );
		$journey  = click_source_attrib_merge_touches( [ $go_touch ], [ $touch ] );
		$this->assertCount( 1, $journey, 'landing visit must collapse into the linked /go/ touch' );
		$this->assertSame( 'holiday-ads', $journey[0]['lk'] );
	}

	public function test_blank_link_field_is_not_filled_from_forwarded_utm() {
		// Link with no Outreach or Execution; the ad brings a full UTM set.
		$args     = [ 'ch' => 'google', 'cmp' => 'holiday-ads' ];
		$url      = click_source_go_redirect_url( $this->dest, $args, 'utm_source=bing&utm_medium=cpc&utm_campaign=other&utm_content=ag9&gclid=abc' );
		$touch    = click_source_attrib_touch_from_query( $this->query_of( $url ) );
		$this->assertSame( [ 'ch' => 'google', 'cmp' => 'holiday-ads' ], $touch );
		$go_touch = array_merge( $args, [ 'lk' => 'holiday-ads', 'time' => '2026-12-14 10:00' ] );
		$journey  = click_source_attrib_merge_touches( [ $go_touch ], [ $touch ] );
		$this->assertCount( 1, $journey, 'a forwarded UTM must not create a second, unlinked touch' );
		$this->assertSame( 'holiday-ads', $journey[0]['lk'] );
	}

	public function test_capture_ignores_utms_when_any_ch_style_key_is_present() {
		$this->assertSame( [ 'cmp' => 'x' ], click_source_attrib_touch_from_query( [ 'cmp' => 'x', 'utm_source' => 'google', 'utm_medium' => 'cpc' ] ) );
	}

	public function test_capture_still_reads_utms_on_their_own() {
		$this->assertSame(
			[ 'ch' => 'google', 'md' => 'cpc', 'cmp' => 'holiday', 'cr' => 'ag1' ],
			click_source_attrib_touch_from_query( [ 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'holiday', 'utm_content' => 'ag1' ] )
		);
	}

	public function test_capture_still_reads_packed_src() {
		$this->assertSame(
			[ 'ch' => 'sms', 'md' => 'blast', 'cmp' => 'holiday', 'cr' => 'dec14' ],
			click_source_attrib_touch_from_query( [ 'src' => 'sms.blast.holiday.dec14' ] )
		);
		$this->assertSame( [], click_source_attrib_touch_from_query( [ 'gclid' => 'abc' ] ) );
	}

	public function test_footer_script_ignores_utms_when_ch_style_key_is_present() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertStringContainsString( 't={ch:g("ch"),md:g("md"),cmp:g("cmp"),cr:g("cr")};if(!t.ch&&!t.md&&!t.cmp&&!t.cr){t={ch:g("utm_source")', $src );
		$this->assertStringNotContainsString( 'g("ch","utm_source")', $src );
	}

	public function test_handler_uses_request_uri_query() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertStringContainsString( 'click_source_go_redirect_url( $dest, $args, $incoming )', $src );
		$this->assertStringNotContainsString( 'wp_safe_redirect( add_query_arg( $args, $dest )', $src );
	}
}
