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
		$this->assertSame( $legacy, click_source_go_redirect_url( $this->dest, $this->args, 'utm_source=x&cmp=y' ), 'dropped-only query must not change the URL' );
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
		$incoming = 'utm_source=bad&utm_medium=bad&utm_campaign=bad&utm_content=bad&ch=bad&md=bad&cmp=bad&cr=bad&src=a.b.c.d&lk=bad&click_source_go=bad&UTM_Source=bad&gclid=keep';
		$q        = $this->query_of( click_source_go_redirect_url( $this->dest, $this->args, $incoming ) );
		foreach ( [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'src', 'lk', 'click_source_go', 'UTM_Source' ] as $key ) {
			$this->assertArrayNotHasKey( $key, $q, $key );
		}
		$this->assertSame( 'google', $q['ch'] );
		$this->assertSame( 'cpc', $q['md'] );
		$this->assertSame( 'holiday-ads', $q['cmp'] );
		$this->assertSame( 'ad1', $q['cr'] );
		$this->assertSame( 'keep', $q['gclid'] );
	}

	public function test_link_cmp_wins_when_link_has_no_md_and_incoming_sets_it() {
		$args = [ 'ch' => 'google', 'cmp' => 'holiday-ads' ];
		$url  = click_source_go_redirect_url( $this->dest, $args, 'md=cpc&utm_medium=cpc&cmp=other&gclid=x' );
		$q    = $this->query_of( $url );
		$this->assertArrayNotHasKey( 'md', $q );
		$this->assertArrayNotHasKey( 'utm_medium', $q );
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
		$url     = click_source_go_redirect_url( $this->dest, $this->args, 'gclid=abc&utm_medium=cpc&utm_term=shoes&gad_source=1' );
		$landing = $this->query_of( $url );
		$get     = static function ( $key ) use ( $landing ) {
			return isset( $landing[ $key ] ) ? sanitize_text_field( $landing[ $key ] ) : '';
		};
		// Same derivation as the init capture hook.
		$touch = array_filter( [
			'ch'  => $get( 'ch' ) ?: $get( 'utm_source' ),
			'md'  => $get( 'md' ) ?: $get( 'utm_medium' ),
			'cmp' => $get( 'cmp' ) ?: $get( 'utm_campaign' ),
			'cr'  => $get( 'cr' ) ?: $get( 'utm_content' ),
		] );
		$go_touch = array_merge( $this->args, [ 'lk' => 'holiday-ads', 'time' => '2026-12-14 10:00' ] );
		$journey  = click_source_attrib_merge_touches( [ $go_touch ], [ $touch ] );
		$this->assertCount( 1, $journey, 'landing visit must collapse into the linked /go/ touch' );
		$this->assertSame( 'holiday-ads', $journey[0]['lk'] );
	}

	public function test_handler_uses_request_uri_query() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertStringContainsString( 'click_source_go_redirect_url( $dest, $args, $incoming )', $src );
		$this->assertStringNotContainsString( 'wp_safe_redirect( add_query_arg( $args, $dest )', $src );
	}
}
