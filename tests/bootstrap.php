<?php
/**
 * PHPUnit bootstrap: WordPress test suite + this plugin (+ WooCommerce when present).
 *
 * wp-env sets WP_TESTS_DIR. Local/Windows uses vendor/wp-phpunit + tests/.cache/wordpress
 * via tests/bin/run-tests.ps1.
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
}
if ( ! $_tests_dir ) {
	$_tests_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Could not find WordPress tests lib at {$_tests_dir}. Run tests/bin/run-tests.ps1 or npx wp-env start.\n" );
	exit( 1 );
}

$polyfills = getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' );
if ( ! $polyfills ) {
	$polyfills = dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills';
}
if ( is_dir( $polyfills ) && ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $polyfills );
}

if ( ! getenv( 'WP_TESTS_DIR' ) && ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
}

require_once $_tests_dir . '/includes/functions.php';

/**
 * WooCommerce plugin file: wp-env install, WC_PLUGIN_FILE, or a Local WP clone.
 */
function click_source_tests_wc_file() {
	$from_env = getenv( 'WC_PLUGIN_FILE' );
	if ( $from_env && is_readable( $from_env ) ) {
		return $from_env;
	}
	$candidates = [
		dirname( ABSPATH ) . '/wp-content/plugins/woocommerce/woocommerce.php',
		rtrim( ABSPATH, '/\\' ) . '/wp-content/plugins/woocommerce/woocommerce.php',
	];
	// A LocalWP site's WooCommerce can be used without Docker: set WC_PLUGIN_FILE
	// to its woocommerce.php (see tests/README.md).
	foreach ( $candidates as $file ) {
		if ( $file && is_readable( $file ) ) {
			return $file;
		}
	}
	return '';
}

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/click-source.php';
	}
);

require $_tests_dir . '/includes/bootstrap.php';

$click_source_wc = click_source_tests_wc_file();
if ( $click_source_wc ) {
	require_once $click_source_wc;
	if ( empty( $GLOBALS['wp_rewrite'] ) ) {
		$GLOBALS['wp_rewrite'] = new WP_Rewrite();
	}
	if ( class_exists( 'WC_Install' ) ) {
		WC_Install::install();
	}
	if ( function_exists( 'WC' ) ) {
		WC()->init();
	}
}

$_SERVER['REQUEST_URI'] = '/wp-admin/';
click_source_schema_install( true );
if ( ! click_source_table_exists( 'clicks' ) || ! click_source_table_exists( 'agg_days' ) || ! click_source_table_exists( 'agg_combos' ) ) {
	global $wpdb;
	$charset = $wpdb->get_charset_collate();
	foreach ( [
		'clicks'     => "CREATE TABLE " . click_source_table( 'clicks' ) . " (
			link_id bigint(20) unsigned NOT NULL,
			day date NOT NULL,
			clicks int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (link_id, day),
			KEY day_idx (day)
		) {$charset}",
		'agg_days'   => "CREATE TABLE " . click_source_table( 'agg_days' ) . " (
			day date NOT NULL,
			generation varchar(32) NOT NULL,
			tracked_orders int(11) NOT NULL DEFAULT 0,
			tracked_revenue decimal(18,4) NOT NULL DEFAULT 0,
			untracked_orders int(11) NOT NULL DEFAULT 0,
			untracked_revenue decimal(18,4) NOT NULL DEFAULT 0,
			PRIMARY KEY (day)
		) {$charset}",
		'agg_combos' => "CREATE TABLE " . click_source_table( 'agg_combos' ) . " (
			day date NOT NULL,
			combo_hash char(32) NOT NULL,
			channel varchar(191) NOT NULL DEFAULT '',
			medium varchar(191) NOT NULL DEFAULT '',
			campaign varchar(191) NOT NULL DEFAULT '',
			creative varchar(191) NOT NULL DEFAULT '',
			link varchar(191) NOT NULL DEFAULT '',
			orders int(11) NOT NULL DEFAULT 0,
			revenue decimal(18,4) NOT NULL DEFAULT 0,
			PRIMARY KEY (day, combo_hash),
			KEY day_idx (day),
			KEY link_idx (link)
		) {$charset}",
	] as $sql ) {
		$wpdb->query( $sql );
	}
	if ( click_source_table_exists( 'clicks' ) && click_source_table_exists( 'agg_days' ) && click_source_table_exists( 'agg_combos' ) ) {
		update_option( 'click_source_schema_clicks', '1' );
	}
}
update_option( 'click_source_schema_agg', '1' );

require_once __DIR__ . '/phpunit/includes/class-click-source-throwing-wpdb.php';
require_once __DIR__ . '/phpunit/includes/class-click-source-failing-wpdb.php';
require_once __DIR__ . '/phpunit/includes/class-click-source-testcase.php';
