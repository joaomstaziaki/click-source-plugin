<?php
/**
 * WordPress PHPUnit config. Used when WP_TESTS_DIR is not supplied by wp-env.
 * Override hosts/credentials with WP_TESTS_DB_* and WP_TESTS_ABSPATH.
 */

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'click_source_plugin_tests' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: 'root' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: '127.0.0.1:10010' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$abspath = getenv( 'WP_TESTS_ABSPATH' );
if ( ! $abspath ) {
	$abspath = dirname( __DIR__ ) . '/tests/.cache/wordpress/';
}
$abspath = str_replace( '\\', '/', $abspath );
if ( '/' !== substr( $abspath, -1 ) ) {
	$abspath .= '/';
}
define( 'ABSPATH', $abspath );

define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Click Source Tests' );
define( 'WP_PHP_BINARY', getenv( 'WP_PHP_BINARY' ) ?: 'php' );

$table_prefix = 'wptests_';
