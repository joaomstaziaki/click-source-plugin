<?php
/**
 * $wpdb proxy that throws after START TRANSACTION so agg sync must ROLLBACK.
 */
class Click_Source_Throwing_Wpdb {
	/** @var wpdb */
	private $inner;

	public $threw = false;
	public $rolled_back = false;
	private $in_tx = false;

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
		$sql = is_string( $query ) ? ltrim( $query ) : '';
		if ( 0 === stripos( $sql, 'START TRANSACTION' ) || 0 === stripos( $sql, 'BEGIN' ) ) {
			$this->in_tx = true;
			return $this->inner->query( $query );
		}
		if ( 0 === stripos( $sql, 'ROLLBACK' ) ) {
			$this->rolled_back = true;
			$this->in_tx       = false;
			return $this->inner->query( $query );
		}
		if ( 0 === stripos( $sql, 'COMMIT' ) ) {
			$this->in_tx = false;
			return $this->inner->query( $query );
		}
		if ( $this->in_tx && ! $this->threw ) {
			$this->threw = true;
			throw new RuntimeException( 'forced agg throwable' );
		}
		return $this->inner->query( $query );
	}

	public function __call( $name, $args ) {
		return $this->inner->$name( ...$args );
	}
}
