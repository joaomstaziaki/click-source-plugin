<?php
/**
 * $wpdb proxy that fails agg table writes without throwing (finding 5 fail-closed).
 */
class Click_Source_Failing_Wpdb {
	/** @var wpdb */
	private $inner;

	public function __construct( $inner ) {
		$this->inner = $inner;
	}

	public function __get( $name ) {
		return $this->inner->$name;
	}

	public function __set( $name, $value ) {
		$this->inner->$name = $value;
	}

	public function __isset( $name ) {
		return isset( $this->inner->$name );
	}

	public function query( $query ) {
		$sql = is_string( $query ) ? $query : '';
		if ( ( false !== stripos( $sql, 'click_source_agg_days' ) || false !== stripos( $sql, 'click_source_agg_combos' ) )
			&& ( 0 === stripos( ltrim( $sql ), 'INSERT' ) || 0 === stripos( ltrim( $sql ), 'UPDATE' ) ) ) {
			$this->inner->last_error = 'forced agg write failure';
			return false;
		}
		return $this->inner->query( $query );
	}

	public function __call( $name, $args ) {
		return $this->inner->$name( ...$args );
	}
}
