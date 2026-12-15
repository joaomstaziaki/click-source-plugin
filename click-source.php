<?php
/**
 * Plugin Name: Click Source
 * Plugin URI: https://github.com/joaomstaziaki/click-source-plugin
 * Description: Campaign tracking links with click counts, multi-touch attribution cookies, and WooCommerce order attribution. Every touch records channel / medium / campaign / execution; orders record first touch, last touch, and the full journey.
 * Version: 2.0.8
 * Author: João Matheus Staziaki
 * Author URI: https://github.com/joaomstaziaki
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: click-source
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CLICK_SOURCE_ATTRIB_COOKIE = 'click_source_attrib';
const CLICK_SOURCE_ATTRIB_PENDING_COOKIE = 'click_source_attrib_pending';
const CLICK_SOURCE_ATTRIB_DAYS   = 21;
const CLICK_SOURCE_ATTRIB_COOKIE_MAX_BYTES = 3800;
const CLICK_SOURCE_AUDIENCE_REMOVED_VERSION = '1.17.0';
const CLICK_SOURCE_CLICK_LOG_RETENTION_DAYS = 366;
const CLICK_SOURCE_MAX_REPORT_DAYS = 365;
const CLICK_SOURCE_MAX_COMBOS_PER_DAY = 5000;
const CLICK_SOURCE_MAX_GROUP_VALUES = 500;
const CLICK_SOURCE_MAX_REPORT_COMBOS = 8000;
const CLICK_SOURCE_MAX_BRANCH_ROWS = 200;
const CLICK_SOURCE_COMBO_PARTS_CACHE = 4000;
const CLICK_SOURCE_AGG_RETRY_MAX = 10;
const CLICK_SOURCE_CLICK_DRAIN_MAX = 10;
const CLICK_SOURCE_AUDIENCE_PURGE_BATCH = 2000;
const CLICK_SOURCE_SCHEMA_INSTALL_MAX = 5;
const CLICK_SOURCE_GO_REWRITE_VERSION = '1.16.1';
/**
 * Incoming /go/ query parameters that are never forwarded to the destination.
 * Attribution comes only from the link itself (2.0.8): a forwarded ch / md /
 * cmp / cr would fill a field the link left blank and steal credit. UTMs are
 * forwarded (GA4 reads them); the landing capture ignores UTMs whenever a
 * ch-style key is present, see click_source_attrib_touch_from_query().
 */
const CLICK_SOURCE_GO_DROP_PARAMS = [ 'ch', 'md', 'cmp', 'cr', 'src', 'lk', 'click_source_go' ];
const CLICK_SOURCE_GO_FORWARD_MAX_PARAMS = 20;
const CLICK_SOURCE_GO_FORWARD_MAX_VALUE_CHARS = 512;
const CLICK_SOURCE_GO_FORWARD_MAX_TOTAL_CHARS = 2000;
const CLICK_SOURCE_AS_GROUP = 'click-source';
const CLICK_SOURCE_SCHEMA_VERSION = '2.0.0';

/**
 * Return a boolean value from an optional wp-config.php constant.
 */
function click_source_edge_constant_enabled( $name ) {
	if ( ! defined( $name ) ) {
		return false;
	}

	$value = constant( $name );
	if ( is_bool( $value ) ) {
		return $value;
	}

	return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
}

/**
 * Resolve and validate the private redirect-service configuration.
 *
 * The shared secret is deliberately never returned by any admin/REST output.
 */
function click_source_edge_config() {
	$endpoint = defined( 'CLICK_SOURCE_EDGE_ENDPOINT' ) ? untrailingslashit( trim( (string) constant( 'CLICK_SOURCE_EDGE_ENDPOINT' ) ) ) : '';
	$store    = defined( 'CLICK_SOURCE_EDGE_STORE' ) ? strtolower( trim( (string) constant( 'CLICK_SOURCE_EDGE_STORE' ) ) ) : '';
	$secret   = defined( 'CLICK_SOURCE_EDGE_SECRET' ) ? trim( (string) constant( 'CLICK_SOURCE_EDGE_SECRET' ) ) : '';
	$parts    = $endpoint ? wp_parse_url( $endpoint ) : false;
	$valid    = is_array( $parts )
		&& isset( $parts['scheme'], $parts['host'] )
		&& ( 'https' === strtolower( (string) $parts['scheme'] )
			|| ( 'http' === strtolower( (string) $parts['scheme'] )
				&& '127.0.0.1' === $parts['host']
				&& 8787 === (int) ( $parts['port'] ?? 0 ) ) )
		&& empty( $parts['user'] )
		&& empty( $parts['pass'] )
		&& empty( $parts['query'] )
		&& empty( $parts['fragment'] )
		&& (bool) preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/', $store )
		&& strlen( $secret ) >= 32;

	return array(
		'endpoint'            => $endpoint,
		'store'               => $store,
		'secret'              => $secret,
		'valid'               => $valid,
		'sync_requested'      => click_source_edge_constant_enabled( 'CLICK_SOURCE_EDGE_SYNC_ENABLED' ),
		'redirects_requested' => click_source_edge_constant_enabled( 'CLICK_SOURCE_EDGE_REDIRECTS_ENABLED' ),
	);
}

function click_source_edge_sync_enabled() {
	$config = click_source_edge_config();
	return $config['valid'] && $config['sync_requested'];
}

function click_source_edge_redirects_enabled() {
	$config = click_source_edge_config();
	return $config['valid'] && $config['redirects_requested'];
}

function click_source_text_substr( $value, $start, $length ) {
	return function_exists( 'mb_substr' ) ? mb_substr( $value, $start, $length ) : substr( $value, $start, $length );
}

function click_source_text_length( $value ) {
	return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
}

function click_source_wpdb_ok() {
	global $wpdb;
	return '' === (string) $wpdb->last_error;
}

function click_source_indirect_meta_keys() {
	return [
		'_click_source_indirect_channel',
		'_click_source_indirect_medium',
		'_click_source_indirect_campaign',
		'_click_source_indirect_execution',
		'_click_source_indirect_match_method',
		'_click_source_indirect_assists',
		'_click_source_indirect_send_id',
	];
}

function click_source_audience_purge_done() {
	return CLICK_SOURCE_AUDIENCE_REMOVED_VERSION === (string) get_option( 'click_source_audience_removed_version', '' );
}

function click_source_audience_purge_keep_option( $name ) {
	return in_array( (string) $name, [
		'click_source_audience_removed_version',
		'click_source_audience_purge_step',
	], true );
}

/**
 * Legacy audience cleanup is retired as of 2.0.2. Preserve historical data.
 * Keep inert callbacks for integrations and jobs queued by older releases;
 * do not schedule work or mark an unfinished purge as completed.
 */
function click_source_schedule_audience_purge() {
	return;
}

function click_source_audience_purge_maybe_admin() {
	return;
}

function click_source_audience_purge_slice() {
	return;
}

function click_source_audience_purge_work() {
	return false;
}

function click_source_activate_schema() {
	click_source_schema_install( true );
	if ( '1' !== (string) get_option( 'click_source_schema_clicks', '' ) ) {
		click_source_schema_schedule_migrate();
	}
}

register_activation_hook( __FILE__, 'click_source_activate_go_rewrite' );
register_activation_hook( __FILE__, 'click_source_activate_schema' );
add_action( 'admin_init', 'click_source_schema_maybe_migrate_admin', 2 );
add_action( 'click_source_schema_migrate', 'click_source_schema_maybe_migrate' );
add_action( 'click_source_audience_purge', 'click_source_audience_purge_slice' );

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	if ( '1' === (string) get_option( 'click_source_schema_install_failed', '' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( 'Click Source could not create its click, report, or edge-sync tables. Reload wp-admin to retry, and check that the database user can CREATE TABLE.' ) . '</p></div>';
	}
} );

function click_source_table( $suffix ) {
	global $wpdb;
	return $wpdb->prefix . 'click_source_' . $suffix;
}

function click_source_clicks_use_table() {
	return '1' === (string) get_option( 'click_source_schema_clicks', '' );
}

function click_source_agg_use_table() {
	return '1' === (string) get_option( 'click_source_schema_agg', '' );
}

function click_source_table_exists( $suffix ) {
	global $wpdb;
	$table = click_source_table( $suffix );
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

function click_source_schema_schedule_migrate() {
	if ( ! wp_next_scheduled( 'click_source_schema_migrate' ) ) {
		wp_schedule_event( time() + 60, 'hourly', 'click_source_schema_migrate' );
	}
}

function click_source_schema_note_install_failure() {
	$n = (int) get_option( 'click_source_schema_install_failures', 0 ) + 1;
	update_option( 'click_source_schema_install_failures', $n, false );
	if ( $n >= CLICK_SOURCE_SCHEMA_INSTALL_MAX ) {
		update_option( 'click_source_schema_install_failed', '1', false );
	}
	click_source_schema_schedule_migrate();
}

function click_source_schema_install( $force = false ) {
	if ( ! $force && '1' === (string) get_option( 'click_source_schema_install_failed', '' ) ) {
		return false;
	}
	if ( function_exists( 'click_source_go_slug_from_request' ) && click_source_go_slug_from_request() ) {
		return false;
	}
	global $wpdb;
	$charset = $wpdb->get_charset_collate();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$clicks = click_source_table( 'clicks' );
	$days   = click_source_table( 'agg_days' );
	$combos = click_source_table( 'agg_combos' );
	$outbox = click_source_table( 'edge_outbox' );
	$edge_clicks = click_source_table( 'edge_clicks' );
	dbDelta( "CREATE TABLE {$clicks} (
		link_id bigint(20) unsigned NOT NULL,
		day date NOT NULL,
		clicks int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (link_id,day),
		KEY day (day)
	) {$charset};" );
	dbDelta( "CREATE TABLE {$days} (
		day date NOT NULL,
		generation varchar(32) NOT NULL,
		tracked_orders int(11) NOT NULL DEFAULT 0,
		tracked_revenue decimal(18,4) NOT NULL DEFAULT 0,
		untracked_orders int(11) NOT NULL DEFAULT 0,
		untracked_revenue decimal(18,4) NOT NULL DEFAULT 0,
		PRIMARY KEY  (day)
	) {$charset};" );
	dbDelta( "CREATE TABLE {$combos} (
		day date NOT NULL,
		combo_hash char(32) NOT NULL,
		channel varchar(191) NOT NULL DEFAULT '',
		medium varchar(191) NOT NULL DEFAULT '',
		campaign varchar(191) NOT NULL DEFAULT '',
		creative varchar(191) NOT NULL DEFAULT '',
		link varchar(191) NOT NULL DEFAULT '',
		orders int(11) NOT NULL DEFAULT 0,
		revenue decimal(18,4) NOT NULL DEFAULT 0,
		PRIMARY KEY  (day,combo_hash),
		KEY day (day),
		KEY link (link)
	) {$charset};" );
	dbDelta( "CREATE TABLE {$outbox} (
		store_id varchar(32) NOT NULL,
		slug varchar(191) NOT NULL,
		payload longtext NOT NULL,
		attempts int unsigned NOT NULL DEFAULT 0,
		available_at datetime NOT NULL,
		last_error text NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (store_id,slug),
		KEY available_at (available_at)
	) {$charset};" );
	dbDelta( "CREATE TABLE {$edge_clicks} (
		store_id varchar(32) NOT NULL,
		link_id bigint unsigned NOT NULL,
		day date NOT NULL,
		clicks bigint unsigned NOT NULL DEFAULT 0,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (store_id,link_id,day),
		KEY day (day)
	) {$charset};" );
	if ( ! click_source_table_exists( 'clicks' ) || ! click_source_table_exists( 'agg_days' ) || ! click_source_table_exists( 'agg_combos' ) || ! click_source_table_exists( 'edge_outbox' ) || ! click_source_table_exists( 'edge_clicks' ) ) {
		click_source_schema_note_install_failure();
		return false;
	}
	update_option( 'click_source_schema_clicks', '1' );
	update_option( 'click_source_schema_edge', '1' );
	delete_option( 'click_source_schema_install_failures' );
	delete_option( 'click_source_schema_install_failed' );
	click_source_schema_schedule_migrate();
	return true;
}

function click_source_schema_maybe_migrate_admin() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$need_install = '1' !== (string) get_option( 'click_source_schema_clicks', '' )
		|| '1' !== (string) get_option( 'click_source_schema_edge', '' )
		|| '1' === (string) get_option( 'click_source_schema_install_failed', '' );
	if ( $need_install ) {
		if ( get_transient( 'click_source_migrate_admin_slice' ) ) {
			return;
		}
		set_transient( 'click_source_migrate_admin_slice', 1, MINUTE_IN_SECONDS );
		click_source_schema_install( true );
		return;
	}
	if ( wp_next_scheduled( 'click_source_schema_migrate' ) ) {
		return;
	}
	if ( get_transient( 'click_source_migrate_admin_slice' ) ) {
		return;
	}
	set_transient( 'click_source_migrate_admin_slice', 1, MINUTE_IN_SECONDS );
	click_source_schema_maybe_migrate();
}

function click_source_schema_maybe_migrate() {
	global $wpdb;
	if ( '1' !== (string) get_option( 'click_source_schema_clicks', '' ) || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		if ( ! click_source_schema_install( false ) ) {
			return false;
		}
	}
	if ( ! click_source_migrate_click_logs_slice() || ! click_source_migrate_agg_options_slice() ) {
		return false;
	}
	$remaining_agg = click_source_agg_option_names( 1 );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	if ( '1' === (string) get_option( 'click_source_schema_clicks', '' )
		&& '1' === (string) get_option( 'click_source_schema_agg', '' )
		&& '1' === (string) get_option( 'click_source_schema_edge', '' )
		&& '1' === (string) get_option( 'click_source_clicks_migrate_done', '' )
		&& ! $remaining_agg ) {
		wp_clear_scheduled_hook( 'click_source_schema_migrate' );
		update_option( 'click_source_schema_version', CLICK_SOURCE_SCHEMA_VERSION );
	}
	return true;
}

function click_source_migrate_click_logs_slice() {
	global $wpdb;
	if ( '1' === (string) get_option( 'click_source_clicks_migrate_done', '' ) ) {
		return true;
	}
	if ( ! click_source_table_exists( 'clicks' ) ) {
		return false;
	}
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta}
		 WHERE meta_key = %s
		 LIMIT 50",
		'_click_source_clicks_log'
	) );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	if ( ! $ids ) {
		update_option( 'click_source_clicks_migrate_done', '1' );
		return true;
	}
	$table = click_source_table( 'clicks' );
	$batch_ok = true;
	foreach ( $ids as $post_id ) {
		$post_id = absint( $post_id );
		$lock    = click_source_agg_lock( 'click_' . $post_id, 1, 15 );
		if ( ! $lock ) {
			continue;
		}
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				$batch_ok = false;
				break;
			}
			$log = get_post_meta( $post_id, '_click_source_clicks_log', true );
			if ( is_array( $log ) ) {
				foreach ( $log as $day => $count ) {
					if ( ! is_string( $day ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
						continue;
					}
					$count = (int) $count;
					if ( $count < 1 ) {
						continue;
					}
					$result = $wpdb->query( $wpdb->prepare(
						"INSERT INTO {$table} (link_id, day, clicks) VALUES (%d, %s, %d)
						 ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)",
						$post_id,
						$day,
						$count
					) );
					if ( false === $result || ! click_source_wpdb_ok() ) {
						throw new RuntimeException( 'Could not migrate click log row.' );
					}
				}
			}
			$missed = click_source_take_missed_clicks( $post_id );
			if ( $missed > 0 ) {
				$result = $wpdb->query( $wpdb->prepare(
					"INSERT INTO {$table} (link_id, day, clicks) VALUES (%d, %s, %d)
					 ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)",
					$post_id,
					wp_date( 'Y-m-d', null, wp_timezone() ),
					$missed
				) );
				if ( false === $result || ! click_source_wpdb_ok() ) {
					throw new RuntimeException( 'Could not migrate missed clicks.' );
				}
			}
			if ( ! delete_post_meta( $post_id, '_click_source_clicks_log' ) ) {
				throw new RuntimeException( 'Could not remove migrated click source.' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Could not commit click migration.' );
			}
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			wp_cache_delete( $post_id, 'post_meta' );
			$batch_ok = false;
		} finally {
			click_source_agg_unlock( $lock );
		}
		if ( ! $batch_ok ) {
			break;
		}
	}
	return $batch_ok;
}

function click_source_agg_option_names( $limit = 25 ) {
	global $wpdb;
	$limit = max( 1, (int) $limit );
	return $wpdb->get_col( $wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options}
		 WHERE option_name LIKE %s
		   AND CHAR_LENGTH(option_name) = 22
		 LIMIT %d",
		$wpdb->esc_like( 'click_source_agg_20' ) . '%',
		$limit
	) );
}

function click_source_migrate_agg_options_slice() {
	global $wpdb;
	$names = click_source_agg_option_names( 25 );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	if ( ! $names ) {
		update_option( 'click_source_schema_agg', '1' );
		return true;
	}
	foreach ( $names as $name ) {
		$day = substr( (string) $name, 12 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			continue;
		}
		$lock = click_source_agg_lock( $day, 1, 15 );
		if ( ! $lock ) {
			continue;
		}
		$ok = true;
		try {
			$agg = get_option( $name );
			if ( is_array( $agg ) ) {
				if ( '1' === (string) get_option( 'click_source_schema_agg', '' )
					&& 'legacy' !== click_source_agg_table_generation( $day ) ) {
					delete_option( $name );
					continue;
				}
				if ( false === $wpdb->query( 'START TRANSACTION' )
					|| ! click_source_agg_table_replace_day( $day, $agg )
					|| ! delete_option( $name )
					|| false === $wpdb->query( 'COMMIT' ) ) {
					$wpdb->query( 'ROLLBACK' );
					wp_cache_delete( $name, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					$ok = false;
				}
			} else {
				delete_option( $name );
			}
		} finally {
			click_source_agg_unlock( $lock );
		}
		if ( ! $ok ) {
			return false;
		}
	}
	$remaining = click_source_agg_option_names( 1 );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	if ( ! $remaining ) {
		update_option( 'click_source_schema_agg', '1' );
	}
	return true;
}

function click_source_agg_table_replace_day( $day, $agg ) {
	global $wpdb;
	$day     = (string) $day;
	$days_t  = click_source_table( 'agg_days' );
	$combos_t = click_source_table( 'agg_combos' );
	$gen     = click_source_agg_generation( $agg );
	if ( '' === $gen || 'legacy' === $gen ) {
		$gen = wp_generate_password( 20, false, false );
	}
	if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$combos_t} WHERE day = %s", $day ) ) || ! click_source_wpdb_ok() ) {
		return false;
	}
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$days_t} (day, generation, tracked_orders, tracked_revenue, untracked_orders, untracked_revenue)
		 VALUES (%s, %s, %d, %f, %d, %f)
		 ON DUPLICATE KEY UPDATE
			generation = VALUES(generation),
			tracked_orders = VALUES(tracked_orders),
			tracked_revenue = VALUES(tracked_revenue),
			untracked_orders = VALUES(untracked_orders),
			untracked_revenue = VALUES(untracked_revenue)",
		$day,
		$gen,
		(int) ( $agg['tracked']['orders'] ?? 0 ),
		(float) ( $agg['tracked']['revenue'] ?? 0 ),
		(int) ( $agg['untracked']['orders'] ?? 0 ),
		(float) ( $agg['untracked']['revenue'] ?? 0 )
	) );
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return false;
	}
	foreach ( (array) ( $agg['combos'] ?? [] ) as $key => $c ) {
		$orders = (int) ( $c['orders'] ?? 0 );
		if ( $orders < 1 ) {
			continue;
		}
		list( $ch, $md, $cmp, $cr, $lk ) = click_source_agg_combo_parts( $key );
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$combos_t} (day, combo_hash, channel, medium, campaign, creative, link, orders, revenue)
			 VALUES (%s, %s, %s, %s, %s, %s, %s, %d, %f)
			 ON DUPLICATE KEY UPDATE
				orders = VALUES(orders),
				revenue = VALUES(revenue),
				channel = VALUES(channel),
				medium = VALUES(medium),
				campaign = VALUES(campaign),
				creative = VALUES(creative),
				link = VALUES(link)",
			$day,
			md5( (string) $key ),
			$ch,
			$md,
			$cmp,
			$cr,
			$lk,
			$orders,
			(float) ( $c['revenue'] ?? 0 )
		) );
		if ( false === $result || ! click_source_wpdb_ok() ) {
			return false;
		}
	}
	return true;
}

function click_source_clicks_add( $post_id, $count, $day = '' ) {
	global $wpdb;
	$post_id = absint( $post_id );
	$count   = (int) $count;
	if ( ! $post_id || $count < 1 ) {
		return false;
	}
	$day   = $day ? (string) $day : wp_date( 'Y-m-d', null, wp_timezone() );
	$table = click_source_table( 'clicks' );
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$table} (link_id, day, clicks) VALUES (%d, %s, %d)
		 ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)",
		$post_id,
		$day,
		$count
	) );
	return false !== $result && click_source_wpdb_ok();
}

function click_source_agg_table_generation( $day ) {
	global $wpdb;
	$day = (string) $day;
	if ( '' === $day ) {
		return 'legacy';
	}
	$table = click_source_table( 'agg_days' );
	$gen   = $wpdb->get_var( $wpdb->prepare( "SELECT generation FROM {$table} WHERE day = %s", $day ) );
	return $gen ? (string) $gen : 'legacy';
}

function click_source_agg_table_ensure_generation( $day ) {
	global $wpdb;
	$day = (string) $day;
	$gen = click_source_agg_table_generation( $day );
	if ( 'legacy' !== $gen ) {
		return $gen;
	}
	if ( ! click_source_wpdb_ok() ) {
		return '';
	}
	$table = click_source_table( 'agg_days' );
	$new   = wp_generate_password( 20, false, false );
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$table} (day, generation) VALUES (%s, %s)
		 ON DUPLICATE KEY UPDATE day = day",
		$day,
		$new
	) );
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return '';
	}
	$gen = $wpdb->get_var( $wpdb->prepare( "SELECT generation FROM {$table} WHERE day = %s", $day ) );
	if ( ! click_source_wpdb_ok() ) {
		return '';
	}
	return $gen ? (string) $gen : '';
}

function click_source_agg_table_reset_day( $day ) {
	global $wpdb;
	$day      = (string) $day;
	$days_t   = click_source_table( 'agg_days' );
	$combos_t = click_source_table( 'agg_combos' );
	$gen      = wp_generate_password( 20, false, false );
	$wpdb->query( $wpdb->prepare(
		"INSERT INTO {$days_t} (day, generation, tracked_orders, tracked_revenue, untracked_orders, untracked_revenue)
		 VALUES (%s, %s, 0, 0, 0, 0)
		 ON DUPLICATE KEY UPDATE
			generation = VALUES(generation),
			tracked_orders = 0,
			tracked_revenue = 0,
			untracked_orders = 0,
			untracked_revenue = 0",
		$day,
		$gen
	) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$combos_t} WHERE day = %s", $day ) );
}

function click_source_agg_table_bump( $day, $snapshot, $sign ) {
	global $wpdb;
	$day = (string) $day;
	if ( '' === $day ) {
		return false;
	}
	$days_t   = click_source_table( 'agg_days' );
	$combos_t = click_source_table( 'agg_combos' );
	$orders   = (int) $sign;
	$revenue  = (float) $sign * (float) ( $snapshot['total'] ?? 0 );
	$tracked  = ! empty( $snapshot['tracked'] );
	$gen      = wp_generate_password( 20, false, false );
	$to       = $tracked ? $orders : 0;
	$tr       = $tracked ? $revenue : 0.0;
	$uo       = $tracked ? 0 : $orders;
	$ur       = $tracked ? 0.0 : $revenue;
	if ( $sign < 0 ) {
		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$days_t}
			 SET tracked_orders = GREATEST(0, tracked_orders + %d),
			     tracked_revenue = GREATEST(0, tracked_revenue + %f),
			     untracked_orders = GREATEST(0, untracked_orders + %d),
			     untracked_revenue = GREATEST(0, untracked_revenue + %f)
			 WHERE day = %s",
			$to,
			$tr,
			$uo,
			$ur,
			$day
		) );
	} else {
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$days_t} (day, generation, tracked_orders, tracked_revenue, untracked_orders, untracked_revenue)
			 VALUES (%s, %s, %d, %f, %d, %f)
			 ON DUPLICATE KEY UPDATE
				tracked_orders = GREATEST(0, tracked_orders + VALUES(tracked_orders)),
				tracked_revenue = GREATEST(0, tracked_revenue + VALUES(tracked_revenue)),
				untracked_orders = GREATEST(0, untracked_orders + VALUES(untracked_orders)),
				untracked_revenue = GREATEST(0, untracked_revenue + VALUES(untracked_revenue))",
			$day,
			$gen,
			$to,
			$tr,
			$uo,
			$ur
		) );
	}
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return false;
	}
	if ( ! $tracked ) {
		return true;
	}
	$key      = (string) ( $snapshot['key'] ?? '' );
	$overflow = click_source_agg_combo_key( [ '(overflow)', '', '', '', '' ] );
	$hash     = md5( $key );
	if ( $sign > 0 ) {
		$exists = $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM {$combos_t} WHERE day = %s AND combo_hash = %s LIMIT 1",
			$day,
			$hash
		) );
		if ( ! click_source_wpdb_ok() ) {
			return false;
		}
		if ( ! $exists ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$combos_t} WHERE day = %s",
				$day
			) );
			if ( ! click_source_wpdb_ok() ) {
				return false;
			}
			if ( $n >= CLICK_SOURCE_MAX_COMBOS_PER_DAY ) {
				$key  = $overflow;
				$hash = md5( $key );
			}
		}
	} elseif ( $sign < 0 ) {
		$exists = $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM {$combos_t} WHERE day = %s AND combo_hash = %s LIMIT 1",
			$day,
			$hash
		) );
		if ( ! click_source_wpdb_ok() ) {
			return false;
		}
		if ( ! $exists ) {
			$key  = $overflow;
			$hash = md5( $key );
		}
	}
	list( $ch, $md, $cmp, $cr, $lk ) = click_source_agg_combo_parts( $key );
	if ( $sign < 0 ) {
		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$combos_t}
			 SET orders = GREATEST(0, orders + %d),
			     revenue = GREATEST(0, revenue + %f)
			 WHERE day = %s AND combo_hash = %s",
			$orders,
			$revenue,
			$day,
			$hash
		) );
		if ( false === $result || ! click_source_wpdb_ok() ) {
			return false;
		}
		$result = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$combos_t} WHERE day = %s AND combo_hash = %s AND orders < 1",
			$day,
			$hash
		) );
		return false !== $result && click_source_wpdb_ok();
	}
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$combos_t} (day, combo_hash, channel, medium, campaign, creative, link, orders, revenue)
		 VALUES (%s, %s, %s, %s, %s, %s, %s, %d, %f)
		 ON DUPLICATE KEY UPDATE
			orders = GREATEST(0, orders + VALUES(orders)),
			revenue = GREATEST(0, revenue + VALUES(revenue))",
		$day,
		$hash,
		$ch,
		$md,
		$cmp,
		$cr,
		$lk,
		$orders,
		$revenue
	) );
	return false !== $result && click_source_wpdb_ok();
}

/**
 * Touch keys: ch = channel, md = medium (displayed as "Outreach"),
 * cmp = campaign, cr = creative (displayed as "Execution"),
 * lk = tracking-link slug (set only by /go/ clicks), time.
 *
 * The cookie lives in the visitor's browser and can be hand-crafted, so every
 * read passes through this: only the expected keys survive, values are forced
 * to sanitized strings with a length cap, and the list is capped at 10 touches.
 */
function click_source_attrib_normalize_touches( $touches ) {
	$str = static function ( $value, $max = 100 ) {
		return is_scalar( $value ) ? click_source_text_substr( sanitize_text_field( (string) $value ), 0, $max ) : '';
	};
	$clean = [];
	foreach ( (array) $touches as $t ) {
		if ( ! is_array( $t ) ) {
			continue;
		}
		$entry = array_filter( [
			'ch'   => $str( $t['ch'] ?? '' ),
			'md'   => $str( $t['md'] ?? '' ),
			'cmp'  => $str( $t['cmp'] ?? '' ),
			'cr'   => $str( $t['cr'] ?? '' ),
			'lk'   => $str( $t['lk'] ?? '' ),
			'time' => $str( $t['time'] ?? '', 20 ),
		] );
		if ( array_intersect_key( $entry, [ 'ch' => 1, 'md' => 1, 'cmp' => 1, 'cr' => 1, 'lk' => 1 ] ) ) {
			$clean[] = $entry;
		}
	}
	return array_slice( $clean, -10 );
}

/**
 * Read and normalize one attribution cookie.
 */
function click_source_attrib_cookie_touches( $name ) {
	if ( empty( $_COOKIE[ $name ] ) ) {
		return [];
	}
	return click_source_attrib_normalize_touches( json_decode( wp_unslash( $_COOKIE[ $name ] ), true ) );
}

/**
 * Merge journeys in order, suppressing only consecutive duplicate touches.
 */
function click_source_attrib_merge_touches( $touches, $incoming ) {
	$touches    = click_source_attrib_normalize_touches( $touches );
	$fingerprint = static function ( $t ) {
		return ( $t['ch'] ?? '' ) . '|' . ( $t['md'] ?? '' ) . '|' . ( $t['cmp'] ?? '' ) . '|' . ( $t['cr'] ?? '' ) . '|' . ( $t['lk'] ?? '' );
	};
	$dimensions = static function ( $t ) {
		return ( $t['ch'] ?? '' ) . '|' . ( $t['md'] ?? '' ) . '|' . ( $t['cmp'] ?? '' ) . '|' . ( $t['cr'] ?? '' );
	};
	foreach ( click_source_attrib_normalize_touches( $incoming ) as $touch ) {
		$last = end( $touches );
		$same_linked_touch = $last && empty( $touch['lk'] ) && ! empty( $last['lk'] )
			&& $dimensions( (array) $last ) === $dimensions( $touch );
		if ( ! $last || ( $fingerprint( (array) $last ) !== $fingerprint( $touch ) && ! $same_linked_touch ) ) {
			$touches[] = $touch;
		}
	}
	return array_slice( $touches, -10 );
}

/**
 * Encode a browser-safe journey, dropping oldest touches before the cookie
 * exceeds the conservative 3,800-byte budget.
 */
function click_source_attrib_cookie_payload( $touches ) {
	$touches = click_source_attrib_normalize_touches( $touches );
	do {
		$payload = wp_json_encode( $touches );
		if ( false !== $payload && strlen( rawurlencode( $payload ) ) + strlen( CLICK_SOURCE_ATTRIB_COOKIE ) + 1 <= CLICK_SOURCE_ATTRIB_COOKIE_MAX_BYTES ) {
			return $payload;
		}
		if ( count( $touches ) > 1 ) {
			array_shift( $touches );
			continue;
		}
		$changed = false;
		foreach ( [ 'ch', 'md', 'cmp', 'cr', 'lk' ] as $key ) {
			if ( ! empty( $touches[0][ $key ] ) && click_source_text_length( $touches[0][ $key ] ) > 1 ) {
				$touches[0][ $key ] = click_source_text_substr( $touches[0][ $key ], 0, max( 1, (int) floor( click_source_text_length( $touches[0][ $key ] ) / 2 ) ) );
				$changed = true;
			}
		}
		if ( ! $changed ) {
			return '[]';
		}
	} while ( $touches );
	return '[]';
}

function click_source_attrib_cookie_domain() {
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$root = preg_replace( '/^www\./', '', $host );
	if ( ! $root || false === strpos( $root, '.' ) || filter_var( $root, FILTER_VALIDATE_IP ) ) {
		return '';
	}
	return $root;
}

function click_source_attrib_set_cookie( $name, $payload, $expires, $http_only ) {
	$options = [
		'expires'  => $expires,
		'path'     => '/',
		'secure'   => is_ssl() || 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
		'httponly' => $http_only,
		'samesite' => 'Lax',
	];
	$domain = click_source_attrib_cookie_domain();
	if ( $domain ) {
		$options['domain'] = $domain;
	}
	setcookie( $name, $payload, $options );
	if ( $expires > time() ) {
		$_COOKIE[ $name ] = $payload;
	} else {
		unset( $_COOKIE[ $name ] );
	}
}

/**
 * Return the complete normalized journey, including a touch captured by
 * browser-side JavaScript on a cached landing page.
 */
function click_source_attrib_get_touches() {
	return click_source_attrib_merge_touches(
		click_source_attrib_cookie_touches( CLICK_SOURCE_ATTRIB_COOKIE ),
		click_source_attrib_cookie_touches( CLICK_SOURCE_ATTRIB_PENDING_COOKIE )
	);
}

/**
 * Move cached-page touches into the HttpOnly journey cookie.
 */
function click_source_attrib_flush_pending() {
	$pending = click_source_attrib_cookie_touches( CLICK_SOURCE_ATTRIB_PENDING_COOKIE );
	if ( ! $pending || headers_sent() ) {
		return;
	}
	$touches = click_source_attrib_merge_touches( click_source_attrib_cookie_touches( CLICK_SOURCE_ATTRIB_COOKIE ), $pending );
	click_source_attrib_set_cookie( CLICK_SOURCE_ATTRIB_COOKIE, click_source_attrib_cookie_payload( $touches ), time() + CLICK_SOURCE_ATTRIB_DAYS * DAY_IN_SECONDS, true );
	click_source_attrib_set_cookie( CLICK_SOURCE_ATTRIB_PENDING_COOKIE, '', time() - HOUR_IN_SECONDS, false );
}

/**
 * Append a touch to the journey cookie. Shared by URL-param capture and /go/.
 */
function click_source_attrib_record_touch( $touch ) {
	$touches = click_source_attrib_normalize_touches( [ $touch ] );
	if ( ! $touches || headers_sent() ) {
		return;
	}
	$touch = $touches[0];
	if ( empty( $touch['time'] ) ) {
		$touch['time'] = gmdate( 'Y-m-d H:i' );
	}
	$journey = click_source_attrib_merge_touches( click_source_attrib_get_touches(), [ $touch ] );
	click_source_attrib_set_cookie( CLICK_SOURCE_ATTRIB_COOKIE, click_source_attrib_cookie_payload( $journey ), time() + CLICK_SOURCE_ATTRIB_DAYS * DAY_IN_SECONDS, true );
	if ( ! empty( $_COOKIE[ CLICK_SOURCE_ATTRIB_PENDING_COOKIE ] ) ) {
		click_source_attrib_set_cookie( CLICK_SOURCE_ATTRIB_PENDING_COOKIE, '', time() - HOUR_IN_SECONDS, false );
	}
}

/**
 * 1) Capture attribution params into the multi-touch journey cookie.
 *    Accepts ?ch= / ?md= / ?cmp= / ?cr= or standard UTMs
 *    (utm_source → channel, utm_medium → medium, utm_campaign → campaign,
 *    utm_content → execution).
 *    ?src= also accepts a packed dot format:
 *      4 parts: channel.medium.campaign.execution
 *      3 parts: channel.campaign.execution (legacy)
 *      2 parts: channel.campaign
 *      1 part:  campaign
 *
 *    2.0.8: when any of ch / md / cmp / cr is present, UTMs are ignored
 *    entirely. A /go/ redirect carries the link's own values plus whatever
 *    UTMs the visitor brought (forwarded for GA4); a link with a blank field
 *    must stay blank rather than be filled from a UTM, or the landing touch
 *    would differ from the /go/ touch and take last-touch credit from it.
 *    UTMs still work on their own when no ch-style key is on the URL.
 *
 * @param array $params Raw query values (already unslashed), e.g. $_GET.
 * @return array Touch with any of ch / md / cmp / cr, empty when none.
 */
function click_source_attrib_touch_from_query( $params ) {
	$params = is_array( $params ) ? $params : [];
	$get    = static function ( $key ) use ( $params ) {
		return isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ? sanitize_text_field( (string) $params[ $key ] ) : '';
	};

	$own = array_filter( [
		'ch'  => $get( 'ch' ),
		'md'  => $get( 'md' ),
		'cmp' => $get( 'cmp' ),
		'cr'  => $get( 'cr' ),
	] );
	$touch = $own ? $own : array_filter( [
		'ch'  => $get( 'utm_source' ),
		'md'  => $get( 'utm_medium' ),
		'cmp' => $get( 'utm_campaign' ),
		'cr'  => $get( 'utm_content' ),
	] );
	if ( ! $touch && $get( 'src' ) ) {
		$parts = explode( '.', $get( 'src' ) );
		$count = count( $parts );
		if ( $count >= 4 ) {
			$touch = [ 'ch' => $parts[0], 'md' => $parts[1], 'cmp' => $parts[2], 'cr' => $parts[3] ];
		} elseif ( 3 === $count ) {
			$touch = [ 'ch' => $parts[0], 'cmp' => $parts[1], 'cr' => $parts[2] ];
		} elseif ( 2 === $count ) {
			$touch = [ 'ch' => $parts[0], 'cmp' => $parts[1] ];
		} else {
			$touch = [ 'cmp' => $get( 'src' ) ];
		}
		$touch = array_filter( $touch );
	}
	return $touch;
}

add_action( 'init', function () {
	click_source_attrib_flush_pending();

	$touch = click_source_attrib_touch_from_query( wp_unslash( $_GET ) );
	if ( ! $touch ) {
		return;
	}

	click_source_attrib_record_touch( $touch );
} );

/**
 * Browser-side fallback for tagged landing pages served from cache
 * (including LiteSpeed DROPQS on utm*). The script is printed on every
 * storefront page; it exits immediately when location.search has no tags.
 * It writes only a short-lived pending cookie; PHP normalizes and merges it
 * into the HttpOnly journey on the next dynamic request.
 */
add_action( 'wp_footer', function () {
	$pending_name  = wp_json_encode( CLICK_SOURCE_ATTRIB_PENDING_COOKIE );
	$max_bytes     = (int) CLICK_SOURCE_ATTRIB_COOKIE_MAX_BYTES;
	$max_age       = (int) ( CLICK_SOURCE_ATTRIB_DAYS * DAY_IN_SECONDS );
	$cookie_domain = click_source_attrib_cookie_domain();
	$domain_attr   = wp_json_encode( $cookie_domain ? '; Domain=' . $cookie_domain : '' );
	$nonce         = preg_replace( '/[^A-Za-z0-9+\/_=-]/', '', (string) apply_filters( 'click_source_script_nonce', '' ) );
	$nonce_attr    = $nonce ? ' nonce="' . esc_attr( $nonce ) . '"' : '';
	echo '<script' . $nonce_attr . '>(function(){try{var p=new URLSearchParams(location.search),g=function(a){return (p.get(a)||"").trim().slice(0,100)},t={ch:g("ch"),md:g("md"),cmp:g("cmp"),cr:g("cr")};if(!t.ch&&!t.md&&!t.cmp&&!t.cr){t={ch:g("utm_source"),md:g("utm_medium"),cmp:g("utm_campaign"),cr:g("utm_content")};}if(!t.ch&&!t.md&&!t.cmp&&!t.cr){var s=(p.get("src")||"").trim(),a=s.split(".");if(a.length>=4){t={ch:a[0],md:a[1],cmp:a[2],cr:a[3]};}else if(a.length===3){t={ch:a[0],cmp:a[1],cr:a[2]};}else if(a.length===2){t={ch:a[0],cmp:a[1]};}else if(s){t={cmp:s};}else{return;}}Object.keys(t).forEach(function(k){t[k]=String(t[k]||"").trim().slice(0,100);if(!t[k]){delete t[k];}});t.time=new Date().toISOString().slice(0,16).replace("T"," ");var n=' . $pending_name . ',m=document.cookie.match(new RegExp("(?:^|; )"+n.replace(/[.$?*|{}()[\\]\\\\/+^]/g,"\\\\$&")+"=([^;]*)")),j=[];if(m){try{j=JSON.parse(decodeURIComponent(m[1]));if(!Array.isArray(j)){j=[];}}catch(e){j=[];}}var f=function(x){return ["ch","md","cmp","cr","lk"].map(function(k){return x&&x[k]||"";}).join("|")};if(!j.length||f(j[j.length-1])!==f(t)){j.push(t);}j=j.slice(-10);var v=encodeURIComponent(JSON.stringify(j));while(v.length>' . $max_bytes . '){if(j.length>1){j.shift();}else{var changed=false;["ch","md","cmp","cr","lk"].forEach(function(k){if(t[k]&&t[k].length>1){t[k]=t[k].slice(0,Math.max(1,Math.floor(t[k].length/2)));changed=true;}});if(!changed){return;}j=[t];}v=encodeURIComponent(JSON.stringify(j));}document.cookie=n+"="+v+"; Max-Age=' . $max_age . '; Path=/; SameSite=Lax"+' . $domain_attr . '+(location.protocol==="https:"?"; Secure":"");}catch(e){}})();</script>';
}, 100 );

/**
 * 2) Stamp first touch, last touch, and the full journey onto new orders.
 */
function click_source_attrib_stamp_order( $order ) {
	if ( ! is_object( $order ) || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	$touches = click_source_attrib_get_touches();
	if ( ! $touches ) {
		return;
	}
	$first = (array) $touches[0];
	$last  = (array) end( $touches );
	$order->update_meta_data( '_click_source_first_channel', sanitize_text_field( $first['ch'] ?? '' ) );
	$order->update_meta_data( '_click_source_first_medium', sanitize_text_field( $first['md'] ?? '' ) );
	$order->update_meta_data( '_click_source_first_campaign', sanitize_text_field( $first['cmp'] ?? '' ) );
	$order->update_meta_data( '_click_source_last_channel', sanitize_text_field( $last['ch'] ?? '' ) );
	$order->update_meta_data( '_click_source_last_medium', sanitize_text_field( $last['md'] ?? '' ) );
	$order->update_meta_data( '_click_source_last_campaign', sanitize_text_field( $last['cmp'] ?? '' ) );
	$order->update_meta_data( '_click_source_last_creative', sanitize_text_field( $last['cr'] ?? '' ) );
	$order->update_meta_data( '_click_source_last_link', sanitize_text_field( $last['lk'] ?? '' ) );
	$order->update_meta_data( '_click_source_journey', wc_clean( $touches ) );
}

add_action( 'woocommerce_checkout_create_order', function ( $order ) {
	click_source_attrib_stamp_order( $order );
} );

/**
 * Checkout Block / Store API equivalent of woocommerce_checkout_create_order.
 */
add_action( 'woocommerce_store_api_checkout_update_order_from_request', function ( $order ) {
	click_source_attrib_stamp_order( $order );
}, 10, 1 );

/**
 * Tie attribution to the person only after a real conversion. Written once.
 */
function click_source_attrib_stamp_acquisition( $order ) {
	if ( ! is_object( $order ) || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	$user_id = $order->get_customer_id();
	if ( ! $user_id || get_user_meta( $user_id, '_click_source_acquisition', true ) ) {
		return;
	}
	$acq = array_filter( [
		'ch'  => (string) $order->get_meta( '_click_source_first_channel' ),
		'cmp' => (string) $order->get_meta( '_click_source_first_campaign' ),
		'md'  => (string) $order->get_meta( '_click_source_first_medium' ),
	] );
	if ( ! $acq ) {
		return;
	}
	$acq['date']  = wp_date( 'Y-m-d', null, wp_timezone() );
	$acq['order'] = (int) $order->get_id();
	add_user_meta( $user_id, '_click_source_acquisition', $acq, true );
}

/**
 * 3) "Attribution" column on the WooCommerce orders screen (HPOS and legacy).
 */
add_filter( 'manage_woocommerce_page_wc-orders_columns', 'click_source_attrib_add_column' );
add_filter( 'manage_edit-shop_order_columns', 'click_source_attrib_add_column' );
function click_source_attrib_add_column( $cols ) {
	$cols['click_source_source'] = 'Attribution';
	return $cols;
}

function click_source_attrib_column_value( $order ) {
	if ( ! $order ) {
		return '—';
	}
	$parts = array_filter( [
		$order->get_meta( '_click_source_last_channel' ),
		$order->get_meta( '_click_source_last_medium' ),
		$order->get_meta( '_click_source_last_campaign' ),
		$order->get_meta( '_click_source_last_creative' ),
	] );
	return $parts ? implode( ' / ', $parts ) : '—';
}

add_action( 'manage_woocommerce_page_wc-orders_custom_column', function ( $col, $order ) {
	if ( 'click_source_source' === $col ) {
		echo esc_html( click_source_attrib_column_value( $order ) );
	}
}, 10, 2 );

add_action( 'manage_shop_order_posts_custom_column', function ( $col, $post_id ) {
	if ( 'click_source_source' === $col ) {
		$parts = array_filter( [
			get_post_meta( $post_id, '_click_source_last_channel', true ),
			get_post_meta( $post_id, '_click_source_last_medium', true ),
			get_post_meta( $post_id, '_click_source_last_campaign', true ),
			get_post_meta( $post_id, '_click_source_last_creative', true ),
		] );
		echo esc_html( $parts ? implode( ' / ', $parts ) : '—' );
	}
}, 10, 2 );

/**
 * "Marketing Attribution" panel on the order edit screen (HPOS and legacy):
 * an explicit statement of the channel / campaign / outreach / execution the
 * order converted from, plus first touch and journey stats.
 */
add_action( 'add_meta_boxes', function () {
	$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	add_meta_box( 'click_source_order_attrib', 'Marketing Attribution', 'click_source_order_attrib_box', $screen, 'side' );
	if ( 'shop_order' !== $screen ) {
		add_meta_box( 'click_source_order_attrib', 'Marketing Attribution', 'click_source_order_attrib_box', 'shop_order', 'side' );
	}
} );

function click_source_order_attrib_box( $post_or_order ) {
	$order = ( is_object( $post_or_order ) && is_a( $post_or_order, 'WC_Order' ) )
		? $post_or_order
		: wc_get_order( is_object( $post_or_order ) ? $post_or_order->ID : 0 );
	if ( ! $order ) {
		echo '<p>&mdash;</p>';
		return;
	}
	$last = [
		'Channel'   => (string) $order->get_meta( '_click_source_last_channel' ),
		'Campaign'  => (string) $order->get_meta( '_click_source_last_campaign' ),
		'Outreach'  => (string) $order->get_meta( '_click_source_last_medium' ),
		'Execution' => (string) $order->get_meta( '_click_source_last_creative' ),
		'Link'      => (string) $order->get_meta( '_click_source_last_link' ),
	];
	if ( ! array_filter( $last ) ) {
		echo '<p>No tracked marketing touch &mdash; this order did not convert from a tagged campaign link.</p>';
		return;
	}
	echo '<p><strong>Direct conversion from:</strong></p>';
	echo '<table class="widefat striped">';
	foreach ( $last as $label => $value ) {
		if ( '' === $value ) {
			continue;
		}
		echo '<tr><td style="width:40%"><strong>' . esc_html( $label ) . '</strong></td><td>' . esc_html( $value ) . '</td></tr>';
	}
	echo '</table>';

	$journey = $order->get_meta( '_click_source_journey' );
	$journey = is_array( $journey ) ? array_values( $journey ) : [];
	if ( count( $journey ) > 1 ) {
		$first_parts = array_filter( [
			(string) $order->get_meta( '_click_source_first_channel' ),
			(string) $order->get_meta( '_click_source_first_campaign' ),
			(string) $order->get_meta( '_click_source_first_medium' ),
		] );
		if ( $first_parts ) {
			echo '<p style="margin-bottom:0"><strong>First touch:</strong> ' . esc_html( implode( ' / ', $first_parts ) ) . '</p>';
		}
	}
	$created  = $order->get_date_created();
	$first_ts = $journey ? strtotime( (string) ( ( (array) $journey[0] )['time'] ?? '' ) . ' UTC' ) : false;
	$lag      = ( $created && $first_ts ) ? round( max( 0, $created->getTimestamp() - $first_ts ) / DAY_IN_SECONDS, 1 ) : null;
	echo '<p style="color:#666;margin-bottom:0">' . count( $journey ) . ' touch(es)'
		. ( null !== $lag ? ' &middot; ' . $lag . ' days from first touch to purchase' : '' ) . '</p>';

	$user_id = $order->get_customer_id();
	$acq     = $user_id ? get_user_meta( $user_id, '_click_source_acquisition', true ) : null;
	if ( is_array( $acq ) ) {
		$acq_parts = array_filter( [ $acq['ch'] ?? '', $acq['cmp'] ?? '', $acq['md'] ?? '' ] );
		echo '<p style="margin-bottom:0"><strong>Customer acquired via:</strong> ' . esc_html( implode( ' / ', $acq_parts ) )
			. ( ! empty( $acq['date'] ) ? ' <span style="color:#666">(' . esc_html( $acq['date'] ) . ')</span>' : '' ) . '</p>';
	}
}

/**
 * 4) "Tracking Links" post type — create campaign links in wp-admin, no code.
 */
add_action( 'init', function () {
	register_post_type( 'click_source_link', [
		'labels'          => [
			'name'               => 'Links',
			'singular_name'      => 'Link',
			'menu_name'          => 'Click Source',
			'all_items'          => 'All Links',
			'add_new'            => 'Add New Link',
			'add_new_item'       => 'Add New Link',
			'edit_item'          => 'Edit Link',
			'new_item'           => 'New Link',
			'view_item'          => 'View Link',
			'search_items'       => 'Search Links',
			'not_found'          => 'No links found.',
			'not_found_in_trash' => 'No links found in Trash.',
		],
		'public'          => false,
		'show_ui'         => true,
		'menu_icon'       => 'dashicons-admin-links',
		'menu_position'   => 59, // below the WooCommerce/Marketing cluster; raise or lower to taste
		'supports'        => [ 'title' ],
		'capability_type' => [ 'click_source_link', 'click_source_links' ],
		'map_meta_cap'    => true,
		// Plurals only. Mapping edit_post/read_post/delete_post to
		// manage_woocommerce made WordPress treat that cap as a global
		// meta-cap, so every bare current_user_can( 'manage_woocommerce' )
		// became do_not_allow (1.18.2–1.19.1 lockout).
		'capabilities'    => [
			'edit_posts'             => 'manage_woocommerce',
			'edit_others_posts'      => 'manage_woocommerce',
			'edit_private_posts'     => 'manage_woocommerce',
			'edit_published_posts'   => 'manage_woocommerce',
			'publish_posts'          => 'manage_woocommerce',
			'read_private_posts'     => 'manage_woocommerce',
			'create_posts'           => 'manage_woocommerce',
			'delete_posts'           => 'manage_woocommerce',
			'delete_others_posts'    => 'manage_woocommerce',
			'delete_private_posts'   => 'manage_woocommerce',
			'delete_published_posts' => 'manage_woocommerce',
		],
	] );
	register_taxonomy( 'click_source_link_group', [ 'click_source_link' ], [
		'labels'            => [
			'name'              => 'Link Groups',
			'singular_name'     => 'Link Group',
			'search_items'      => 'Search Link Groups',
			'all_items'         => 'All Link Groups',
			'parent_item'       => 'Parent Link Group',
			'parent_item_colon' => 'Parent Link Group:',
			'edit_item'         => 'Edit Link Group',
			'update_item'       => 'Update Link Group',
			'add_new_item'      => 'Add New Link Group',
			'new_item_name'     => 'New Link Group Name',
			'menu_name'         => 'Groups',
		],
		'hierarchical'      => true,
		'public'            => false,
		'show_ui'           => true,
		'show_admin_column' => true,
		'show_in_rest'      => false,
		'query_var'         => true,
		'rewrite'           => false,
		'capabilities'      => [
			'manage_terms' => 'manage_woocommerce',
			'edit_terms'   => 'manage_woocommerce',
			'delete_terms' => 'manage_woocommerce',
			'assign_terms' => 'manage_woocommerce',
		],
	] );
} );

/**
 * Keep hierarchical group membership explicit: a link in a child group also
 * belongs to every parent group. The recursion guard handles our own additive
 * wp_set_object_terms() call.
 */
function click_source_link_group_expand_terms( $term_ids ) {
	$expanded = array_values( array_filter( array_unique( array_map( 'absint', (array) $term_ids ) ) ) );
	// array_merge inside foreach does not extend this iteration: PHP walks the
	// array as it was at loop entry. That is correct — get_ancestors() already
	// returns the full ancestor chain.
	foreach ( $expanded as $term_id ) {
		$expanded = array_merge( $expanded, get_ancestors( $term_id, 'click_source_link_group', 'taxonomy' ) );
	}
	return array_values( array_unique( array_map( 'intval', $expanded ) ) );
}

function click_source_link_group_set_terms( $object_id, $term_ids, $append = false ) {
	return wp_set_object_terms(
		absint( $object_id ),
		click_source_link_group_expand_terms( $term_ids ),
		'click_source_link_group',
		(bool) $append
	);
}

function click_source_link_group_reset_migration() {
	$lock = click_source_agg_lock( 'group_hierarchy', 5, 60 );
	if ( ! $lock ) {
		update_option( 'click_source_group_hierarchy_reset_pending', time(), false );
		return false;
	}
	$generation = absint( get_option( 'click_source_group_hierarchy_generation', 0 ) ) + 1;
	update_option( 'click_source_group_hierarchy_generation', $generation, false );
	delete_option( 'click_source_group_hierarchy_version' );
	delete_option( 'click_source_group_hierarchy_cursor' );
	delete_option( 'click_source_group_hierarchy_reset_pending' );
	click_source_agg_unlock( $lock );
	return true;
}

function click_source_link_group_sync_ancestors( $object_id ) {
	static $syncing = [];
	$object_id = absint( $object_id );
	if ( ! $object_id || isset( $syncing[ $object_id ] ) || 'click_source_link' !== get_post_type( $object_id ) ) {
		return true;
	}
	$assigned = wp_get_object_terms( $object_id, 'click_source_link_group', [ 'fields' => 'ids' ] );
	if ( is_wp_error( $assigned ) ) {
		return $assigned;
	}
	$missing = array_values( array_diff( click_source_link_group_expand_terms( $assigned ), array_map( 'intval', $assigned ) ) );
	if ( ! $missing ) {
		return true;
	}
	$syncing[ $object_id ] = true;
	$result = wp_set_object_terms( $object_id, $missing, 'click_source_link_group', true );
	unset( $syncing[ $object_id ] );
	return is_wp_error( $result ) ? $result : true;
}

add_action( 'set_object_terms', function ( $object_id, $terms, $tt_ids, $taxonomy ) {
	if ( 'click_source_link_group' === $taxonomy ) {
		$result = click_source_link_group_sync_ancestors( $object_id );
		if ( is_wp_error( $result ) && get_current_user_id() ) {
			set_transient( 'click_source_group_sync_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
			click_source_link_group_reset_migration();
		}
	}
}, 10, 4 );

add_action( 'transition_post_status', function ( $new_status, $old_status, $post ) {
	if ( $post instanceof WP_Post && 'click_source_link' === $post->post_type && $new_status !== $old_status ) {
		click_source_link_group_sync_ancestors( $post->ID );
	}
}, 10, 3 );

function click_source_group_old_ancestors_store( $term_id, $value = null, $clear = false ) {
	static $store = [];
	$term_id = absint( $term_id );
	if ( $clear ) {
		$store = [];
		return [];
	}
	if ( null !== $value ) {
		$store[ $term_id ] = $value;
		return $store[ $term_id ];
	}
	$old = $store[ $term_id ] ?? [];
	unset( $store[ $term_id ] );
	return $old;
}

add_action( 'edit_terms', function ( $term_id, $taxonomy ) {
	if ( 'click_source_link_group' === $taxonomy ) {
		click_source_group_old_ancestors_store( $term_id, get_ancestors( absint( $term_id ), $taxonomy, 'taxonomy' ) );
	}
}, 10, 2 );

add_action( 'shutdown', function () {
	click_source_group_old_ancestors_store( 0, null, true );
} );

add_action( 'edited_click_source_link_group', function ( $term_id ) {
	$term_id       = absint( $term_id );
	$old_ancestors = array_map( 'intval', (array) click_source_group_old_ancestors_store( $term_id ) );
	$new_ancestors = array_map( 'intval', get_ancestors( $term_id, 'click_source_link_group', 'taxonomy' ) );
	if ( $old_ancestors === $new_ancestors ) {
		return;
	}
	click_source_link_group_reset_migration();
	$object_ids = get_objects_in_term( absint( $term_id ), 'click_source_link_group' );
	if ( ! is_wp_error( $object_ids ) ) {
		$object_ids = array_values( (array) $object_ids );
		foreach ( array_slice( $object_ids, 0, 100 ) as $object_id ) {
			click_source_link_group_sync_ancestors( $object_id );
		}
		if ( count( $object_ids ) > 100 && current_user_can( 'manage_woocommerce' ) ) {
			set_transient(
				'click_source_group_sync_notice_' . get_current_user_id(),
				'This group has more than 100 links. The rest will pick up ancestor membership over the next few wp-admin page loads.',
				MINUTE_IN_SECONDS
			);
		}
	}
} );

add_action( 'admin_notices', function () {
	$user_id = get_current_user_id();
	$key     = 'click_source_group_sync_error_' . $user_id;
	$message = get_transient( $key );
	if ( $message ) {
		delete_transient( $key );
		echo '<div class="notice notice-error"><p>Link group hierarchy could not be updated: ' . esc_html( $message ) . '</p></div>';
	}
	$notice = get_transient( 'click_source_group_sync_notice_' . $user_id );
	if ( $notice ) {
		delete_transient( 'click_source_group_sync_notice_' . $user_id );
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}
} );

// Gradually repair links grouped before ancestor synchronization was added.
add_action( 'admin_init', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	if ( '1.9.3' === get_option( 'click_source_group_hierarchy_version' )
		&& ! get_option( 'click_source_group_hierarchy_reset_pending' ) ) {
		return;
	}
	$lock = click_source_agg_lock( 'group_hierarchy', 1, 60 );
	if ( ! $lock ) {
		return;
	}
	global $wpdb;
	try {
		if ( get_option( 'click_source_group_hierarchy_reset_pending' ) ) {
			update_option( 'click_source_group_hierarchy_generation', absint( get_option( 'click_source_group_hierarchy_generation', 0 ) ) + 1, false );
			delete_option( 'click_source_group_hierarchy_version' );
			delete_option( 'click_source_group_hierarchy_cursor' );
			delete_option( 'click_source_group_hierarchy_reset_pending' );
		}
		if ( '1.9.3' === get_option( 'click_source_group_hierarchy_version' ) ) {
			return;
		}
		$cursor = absint( get_option( 'click_source_group_hierarchy_cursor', 0 ) );
		$ids    = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_type = 'click_source_link'
			   AND post_status <> 'auto-draft'
			   AND ID > %d
			 ORDER BY ID ASC
			 LIMIT 100",
			$cursor
		) );
		if ( $wpdb->last_error ) {
			return;
		}
		foreach ( $ids as $post_id ) {
			if ( is_wp_error( click_source_link_group_sync_ancestors( $post_id ) ) ) {
				return;
			}
		}
		if ( count( $ids ) < 100 ) {
			update_option( 'click_source_group_hierarchy_version', '1.9.3', false );
			delete_option( 'click_source_group_hierarchy_cursor' );
		} else {
			update_option( 'click_source_group_hierarchy_cursor', (int) end( $ids ), false );
		}
	} finally {
		click_source_agg_unlock( $lock );
	}
} );

add_action( 'restrict_manage_posts', function ( $post_type ) {
	if ( 'click_source_link' !== $post_type ) {
		return;
	}
	wp_dropdown_categories( [
		'taxonomy'          => 'click_source_link_group',
		'name'              => 'click_source_link_group',
		'value_field'       => 'slug',
		'selected'          => sanitize_title( wp_unslash( $_GET['click_source_link_group'] ?? '' ) ),
		'show_option_all'   => 'All link groups',
		'hide_empty'        => false,
		'hierarchical'      => true,
		'option_none_value' => '',
	] );
} );

/**
 * Distinct values previously used for a link meta field, newest link first.
 * Feeds the Channel / Medium / Campaign dropdowns.
 */
function click_source_link_used_values( $meta_key ) {
	global $wpdb;
	static $memo = [];
	if ( ! in_array( $meta_key, [ '_click_source_ch', '_click_source_md', '_click_source_cmp' ], true ) ) {
		return [];
	}
	if ( isset( $memo[ $meta_key ] ) ) {
		return $memo[ $meta_key ];
	}
	$cache_key = 'click_source_used_' . $meta_key;
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $memo[ $meta_key ] = $cached;
	}
	$values = $wpdb->get_col( $wpdb->prepare(
		"SELECT pm.meta_value
		 FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = %s
		   AND p.post_type = 'click_source_link'
		   AND p.post_status IN ('publish','draft','pending','private')
		   AND pm.meta_value <> ''
		 GROUP BY pm.meta_value
		 ORDER BY MAX(p.post_date) DESC",
		$meta_key
	) );
	$values = is_array( $values ) ? array_values( array_unique( array_map( 'strval', $values ) ) ) : [];
	set_transient( $cache_key, $values, HOUR_IN_SECONDS );
	return $memo[ $meta_key ] = $values;
}

function click_source_link_used_values_invalidate() {
	foreach ( [ '_click_source_ch', '_click_source_md', '_click_source_cmp' ] as $meta_key ) {
		delete_transient( 'click_source_used_' . $meta_key );
	}
}

add_action( 'save_post_click_source_link', 'click_source_link_used_values_invalidate', 99 );

add_action( 'save_post_click_source_link', function ( $post_id ) {
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! metadata_exists( 'post', $post_id, '_click_source_clicks' ) ) {
		add_post_meta( $post_id, '_click_source_clicks', 0, true );
	}
}, 20 );

add_action( 'add_meta_boxes', function () {
	add_meta_box( 'click_source_link_box', 'Link Settings', function ( $post ) {
		$dest   = get_post_meta( $post->ID, '_click_source_dest', true ) ?: home_url( '/shop/' );
		$cr     = get_post_meta( $post->ID, '_click_source_cr', true );
		$clicks = (int) get_post_meta( $post->ID, '_click_source_clicks', true );
		wp_nonce_field( 'click_source_link_save', 'click_source_link_nonce' );

		echo '<p><label>URL stub (the /go/&lt;stub&gt;/ part):<br>';
		echo '<input type="text" name="click_source_slug" style="width:100%" value="' . esc_attr( $post->post_name ) . '" placeholder="auto-generated from title if left blank">';
		echo '</label><span style="color:#666">Stubs are unique — if this one is already taken, a number is appended automatically on save.</span></p>';

		echo '<p><label>Destination URL (where visitors land):<br>';
		echo '<input type="url" name="click_source_dest" style="width:100%" value="' . esc_attr( $dest ) . '"></label></p>';
		if ( click_source_dest_targets_go( $dest ) ) {
			echo '<p style="color:#b32d2e">Destination cannot be a /go/ tracking URL — that would redirect in a loop. Visitors are sent to the shop instead until this is changed.</p>';
		}

		$dropdown = static function ( $field, $label, $meta_key ) use ( $post ) {
			$current = (string) get_post_meta( $post->ID, $meta_key, true );
			$options = click_source_link_used_values( $meta_key );
			if ( '' !== $current && ! in_array( $current, $options, true ) ) {
				array_unshift( $options, $current );
			}
			echo '<p><label>' . esc_html( $label ) . ':<br>';
			echo '<select name="' . esc_attr( $field ) . '" class="click-source-dd" style="width:100%">';
			echo '<option value=""' . selected( $current, '', false ) . '>&mdash; none &mdash;</option>';
			echo click_source_add_new_option_html();
			foreach ( $options as $opt ) {
				echo '<option value="' . esc_attr( $opt ) . '"' . selected( $current, $opt, false ) . '>' . esc_html( $opt ) . '</option>';
			}
			echo '</select>';
			echo '<input type="text" name="' . esc_attr( $field ) . '_new" placeholder="type the new value" style="width:100%;margin-top:4px;display:none">';
			echo '</label></p>';
		};
		$dropdown( 'click_source_ch', 'Channel (e.g. sms, email, tiktok)', '_click_source_ch' );
		$dropdown( 'click_source_cmp', 'Campaign (leave as — none — to use the stub)', '_click_source_cmp' );
		$dropdown( 'click_source_md', 'Medium / outreach (e.g. blast, drip, paid)', '_click_source_md' );

		echo '<p><label>Execution (individual send / variant, e.g. jul21-sms1, aud-a):<br>';
		echo '<input type="text" name="click_source_cr" style="width:100%" value="' . esc_attr( $cr ) . '"></label></p>';

		if ( $post->post_name ) {
			echo '<p><strong>Share this link:</strong><br><code>' . esc_html( home_url( '/go/' . $post->post_name . '/' ) ) . '</code></p>';
			echo '<p><strong>Clicks (lifetime):</strong> ' . $clicks . '</p>';
			$s30  = click_source_link_stats_30d()[ $post->post_name ] ?? [ 'clicks' => 0, 'orders' => 0, 'revenue' => 0.0 ];
			$rate = $s30['clicks'] > 0 ? round( 100 * $s30['orders'] / $s30['clicks'], 1 ) . '%' : '—';
			echo '<p><strong>Last 30 days:</strong> ' . (int) $s30['clicks'] . ' clicks &middot; ' . (int) $s30['orders'] . ' orders &middot; '
				. wp_kses_post( wc_price( $s30['revenue'] ) ) . ' &middot; conv. ' . esc_html( $rate ) . '</p>';
			echo '<p style="color:#666">Order metrics read the report aggregates &mdash; run "Rebuild data" on the Report page if they look empty.</p>';
		} else {
			echo '<p style="color:#666">Save/publish once to generate the shareable link.</p>';
		}

		echo '<script>
		document.querySelectorAll(".click-source-dd").forEach(function (s) {
			var t = s.parentNode.querySelector("input[type=text]");
			function sync() { t.style.display = s.value === "__new__" ? "" : "none"; }
			s.addEventListener("change", sync);
			sync();
		});
		</script>';
	}, 'click_source_link' );
} );

/**
 * Shared "＋ Add new…" option for Channel / Campaign / Medium dropdowns and
 * the link-group parent dropdown. Kept directly under the blank choice.
 */
function click_source_add_new_option_html() {
	return '<option value="__new__">&#65291; Add new&hellip;</option>';
}

/**
 * The link editor's Parent link group menu can create a top-level group.
 * WordPress casts that parent value to an integer when the nested group is
 * saved, so the new parent term is created first and the menu is then set
 * to its id.
 */
function click_source_link_group_parent_dropdown_html( $output, $parsed_args ) {
	if ( ! is_string( $output ) || ! is_array( $parsed_args ) ) {
		return $output;
	}
	if ( 'click_source_link_group' !== ( $parsed_args['taxonomy'] ?? '' ) ) {
		return $output;
	}
	if ( ! in_array( $parsed_args['name'] ?? '', [ 'newclick_source_link_group_parent', 'parent', 'click_source_bulk_parent' ], true ) ) {
		return $output;
	}
	if ( false !== strpos( $output, 'value="__new__"' ) ) {
		return $output;
	}
	$pos = strpos( $output, '</option>' );
	if ( false === $pos ) {
		return $output;
	}
	return substr( $output, 0, $pos + 9 ) . "\n\t" . click_source_add_new_option_html() . substr( $output, $pos + 9 );
}
add_filter( 'wp_dropdown_cats', 'click_source_link_group_parent_dropdown_html', 10, 2 );

/**
 * Top-level link group for this name. Creates one when it does not already exist.
 *
 * @param string $name Group name.
 * @return int|WP_Error Term ID.
 */
function click_source_link_group_ensure_top_level( $name ) {
	$taxonomy = get_taxonomy( 'click_source_link_group' );
	if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->edit_terms ) ) {
		return new WP_Error( 'forbidden', 'You cannot create link groups.' );
	}
	$name = click_source_text_substr( sanitize_text_field( (string) $name ), 0, 200 );
	if ( '' === $name ) {
		return new WP_Error( 'name', 'Enter a parent group name.' );
	}
	$term_id = click_source_link_group_existing_top_level_id( $name );
	if ( ! $term_id ) {
		$term = wp_insert_term( $name, 'click_source_link_group', [ 'parent' => 0 ] );
		if ( is_wp_error( $term ) ) {
			if ( 'term_exists' === $term->get_error_code() ) {
				$data  = $term->get_error_data();
				$maybe = is_array( $data ) ? (int) ( $data['term_id'] ?? 0 ) : (int) $data;
				$found = $maybe ? get_term( $maybe, 'click_source_link_group' ) : null;
				if ( $found && ! is_wp_error( $found ) && 0 === (int) $found->parent ) {
					$term_id = (int) $found->term_id;
				}
			}
			if ( ! $term_id ) {
				return new WP_Error( 'create', wp_strip_all_tags( $term->get_error_message() ) );
			}
		} else {
			$term_id = (int) $term['term_id'];
		}
	}
	$created = get_term( $term_id, 'click_source_link_group' );
	if ( ! $created || is_wp_error( $created ) || 0 !== (int) $created->parent ) {
		return new WP_Error( 'create', 'The parent group could not be created.' );
	}
	return (int) $created->term_id;
}

add_action( 'wp_ajax_click_source_add_link_group_parent', function () {
	check_ajax_referer( 'click_source_add_link_group_parent' );
	$name     = wp_unslash( $_POST['name'] ?? '' );
	$existing = click_source_link_group_existing_top_level_id( click_source_text_substr( sanitize_text_field( (string) $name ), 0, 200 ) );
	$term_id  = click_source_link_group_ensure_top_level( $name );
	if ( is_wp_error( $term_id ) ) {
		$status = 'forbidden' === $term_id->get_error_code() ? 403 : 400;
		wp_send_json_error( [ 'message' => $term_id->get_error_message() ], $status );
	}
	$created = get_term( $term_id, 'click_source_link_group' );
	$payload = [
		'term_id' => (int) $term_id,
		'name'    => ( $created && ! is_wp_error( $created ) ) ? $created->name : '',
		'existed' => (bool) $existing,
	];
	if ( ! $existing && ! empty( $_POST['list_row'] ) && $created && ! is_wp_error( $created ) && function_exists( '_get_list_table' ) ) {
		$list = _get_list_table( 'WP_Terms_List_Table', [ 'screen' => 'edit-click_source_link_group' ] );
		if ( $list ) {
			ob_start();
			$list->single_row( $created );
			$row = ob_get_clean();
			if ( is_string( $row ) && false !== strpos( $row, '<tr' ) ) {
				$payload['row'] = $row;
			}
		}
	}
	wp_send_json_success( $payload );
} );

/**
 * Top-level link group with this name, or 0. Nested groups with the same
 * name are left alone so a new parent is not silently attached under them.
 */
function click_source_link_group_existing_top_level_id( $name ) {
	$existing = term_exists( $name, 'click_source_link_group', 0 );
	if ( is_array( $existing ) && ! empty( $existing['term_id'] ) ) {
		$term_id = (int) $existing['term_id'];
	} elseif ( is_numeric( $existing ) ) {
		$term_id = (int) $existing;
	} else {
		return 0;
	}
	$term = $term_id ? get_term( $term_id, 'click_source_link_group' ) : null;
	if ( ! $term || is_wp_error( $term ) || 0 !== (int) $term->parent ) {
		return 0;
	}
	return (int) $term->term_id;
}

/**
 * True when the proposed parent is the group itself or one of its children.
 */
function click_source_link_group_parent_creates_loop( $term_id, $parent_id ) {
	$term_id   = (int) $term_id;
	$parent_id = (int) $parent_id;
	if ( ! $parent_id ) {
		return false;
	}
	if ( $parent_id === $term_id ) {
		return true;
	}
	$ancestors = get_ancestors( $parent_id, 'click_source_link_group', 'taxonomy' );
	return in_array( $term_id, array_map( 'intval', (array) $ancestors ), true );
}

/**
 * When a parent menu posts "__new__", create that top-level group and replace
 * the posted value with its term id. Returns a WP_Error when the name is empty
 * or the group cannot be created.
 *
 * @param string $field Posted select name.
 * @return true|WP_Error
 */
function click_source_link_group_apply_new_parent( $field ) {
	$raw = wp_unslash( $_POST[ $field ] ?? ( $_REQUEST[ $field ] ?? '' ) );
	if ( '__new__' !== $raw ) {
		return true;
	}
	$created = click_source_link_group_ensure_top_level( wp_unslash( $_POST['click_source_new_parent'] ?? '' ) );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	$_POST[ $field ]    = (string) $created;
	$_REQUEST[ $field ] = (string) $created;
	return true;
}

function click_source_link_group_parent_request_action() {
	$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );
	if ( '' === $action || '-1' === $action ) {
		$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ?? '' ) );
	}
	return $action;
}

add_action( 'load-edit-tags.php', function () {
	if ( 'click_source_link_group' !== sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ?? '' ) ) ) {
		return;
	}
	$action = click_source_link_group_parent_request_action();
	if ( ! in_array( $action, [ 'add-tag', 'editedtag', 'click_source_set_parent' ], true ) ) {
		return;
	}
	if ( 'click_source_set_parent' === $action && empty( $_REQUEST['delete_tags'] ) ) {
		return;
	}
	$field = 'click_source_set_parent' === $action ? 'click_source_bulk_parent' : 'parent';
	$raw   = wp_unslash( $_POST[ $field ] ?? ( $_REQUEST[ $field ] ?? '' ) );
	if ( '__new__' !== $raw && 'editedtag' !== $action ) {
		return;
	}
	if ( 'add-tag' === $action && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce_add-tag'] ?? '' ) ), 'add-tag' ) ) {
		return;
	}
	if ( 'editedtag' === $action && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'update-tag_' . absint( $_POST['tag_ID'] ?? 0 ) ) ) {
		return;
	}
	if ( 'click_source_set_parent' === $action && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ?? '' ) ), 'bulk-tags' ) ) {
		return;
	}
	if ( '__new__' === $raw ) {
		$applied = click_source_link_group_apply_new_parent( $field );
		if ( is_wp_error( $applied ) ) {
			click_source_link_group_parent_error_redirect( $applied->get_error_code() );
		}
	}
	if ( 'editedtag' === $action && click_source_link_group_parent_creates_loop( absint( $_POST['tag_ID'] ?? 0 ), (int) ( $_POST['parent'] ?? 0 ) ) ) {
		click_source_link_group_parent_error_redirect( 'loop' );
	}
} );

function click_source_link_group_parent_error_redirect( $code ) {
	$url = wp_get_referer();
	if ( ! $url ) {
		$url = admin_url( 'edit-tags.php?taxonomy=click_source_link_group&post_type=click_source_link' );
	}
	wp_safe_redirect( add_query_arg( 'click_source_group_parent_error', sanitize_key( $code ), $url ) );
	exit;
}

add_action( 'wp_ajax_add-tag', function () {
	if ( 'click_source_link_group' !== sanitize_key( wp_unslash( $_POST['taxonomy'] ?? '' ) ) ) {
		return;
	}
	if ( '__new__' !== wp_unslash( $_POST['parent'] ?? '' ) ) {
		return;
	}
	check_ajax_referer( 'add-tag', '_wpnonce_add-tag' );
	$applied = click_source_link_group_apply_new_parent( 'parent' );
	if ( is_wp_error( $applied ) ) {
		$response = new WP_Ajax_Response();
		$response->add( [
			'what' => 'taxonomy',
			'data' => $applied,
		] );
		$response->send();
	}
}, 0 );

add_action( 'wp_ajax_inline-save-tax', function () {
	if ( 'click_source_link_group' !== sanitize_key( wp_unslash( $_POST['taxonomy'] ?? '' ) ) || ! isset( $_POST['parent'] ) ) {
		return;
	}
	check_ajax_referer( 'taxinlineeditnonce', '_inline_edit' );
	if ( '__new__' === wp_unslash( $_POST['parent'] ) ) {
		$applied = click_source_link_group_apply_new_parent( 'parent' );
		if ( is_wp_error( $applied ) ) {
			wp_die( esc_html( $applied->get_error_message() ) );
		}
	}
	$term_id = absint( $_POST['tax_ID'] ?? 0 );
	if ( click_source_link_group_parent_creates_loop( $term_id, (int) $_POST['parent'] ) ) {
		wp_die( 'A group cannot be moved inside itself.' );
	}
}, 0 );

add_filter( 'bulk_actions-edit-click_source_link_group', function ( $actions ) {
	$taxonomy = get_taxonomy( 'click_source_link_group' );
	if ( $taxonomy && current_user_can( $taxonomy->cap->edit_terms ) ) {
		$actions['click_source_set_parent'] = 'Move to parent';
	}
	return $actions;
} );

add_filter( 'handle_bulk_actions-edit-click_source_link_group', function ( $redirect, $action, $term_ids ) {
	if ( 'click_source_set_parent' !== $action ) {
		return $redirect;
	}
	$taxonomy = get_taxonomy( 'click_source_link_group' );
	if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->edit_terms ) ) {
		return $redirect;
	}
	$raw = wp_unslash( $_REQUEST['click_source_bulk_parent'] ?? '' );
	if ( '' === $raw || '__new__' === $raw ) {
		return add_query_arg( 'click_source_group_parent_error', '' === $raw ? 'parent' : 'name', $redirect );
	}
	$parent = (int) $raw;
	if ( $parent && ! term_exists( $parent, 'click_source_link_group' ) ) {
		return add_query_arg( 'click_source_group_parent_error', 'missing', $redirect );
	}
	$moved   = 0;
	$skipped = 0;
	foreach ( (array) $term_ids as $term_id ) {
		$term_id = absint( $term_id );
		if ( ! $term_id || ! current_user_can( 'edit_term', $term_id ) || click_source_link_group_parent_creates_loop( $term_id, $parent ) ) {
			$skipped++;
			continue;
		}
		$result = wp_update_term( $term_id, 'click_source_link_group', [ 'parent' => $parent ] );
		if ( is_wp_error( $result ) ) {
			$skipped++;
		} else {
			$moved++;
		}
	}
	return add_query_arg( [
		'click_source_groups_moved'   => $moved,
		'click_source_groups_skipped' => $skipped,
	], $redirect );
}, 10, 3 );

add_action( 'admin_notices', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || empty( $screen->taxonomy ) || 'click_source_link_group' !== $screen->taxonomy ) {
		return;
	}
	if ( isset( $_GET['click_source_groups_moved'] ) ) {
		$moved   = absint( $_GET['click_source_groups_moved'] );
		$skipped = absint( $_GET['click_source_groups_skipped'] ?? 0 );
		$moved_text = 1 === $moved ? '1 group moved.' : sprintf( '%d groups moved.', $moved );
		echo '<div class="notice notice-' . ( $moved ? 'success' : 'warning' ) . ' is-dismissible"><p>' . esc_html( $moved_text );
		if ( $skipped ) {
			$skipped_text = 1 === $skipped
				? '1 skipped because a group cannot sit inside itself.'
				: sprintf( '%d skipped because a group cannot sit inside itself.', $skipped );
			echo ' ' . esc_html( $skipped_text );
		}
		echo '</p></div>';
	}
	$code = sanitize_key( wp_unslash( $_GET['click_source_group_parent_error'] ?? '' ) );
	if ( ! $code ) {
		return;
	}
	$messages = [
		'name'      => 'Enter a parent group name.',
		'parent'    => 'Select a parent group.',
		'missing'   => 'That parent group no longer exists.',
		'loop'      => 'A group cannot be moved inside itself.',
		'forbidden' => 'You cannot create link groups.',
		'create'    => 'The parent group could not be created.',
	];
	echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $messages[ $code ] ?? 'The parent group could not be saved.' ) . '</p></div>';
} );

add_action( 'admin_footer', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || empty( $screen->taxonomy ) || 'click_source_link_group' !== $screen->taxonomy ) {
		return;
	}
	$taxonomy = get_taxonomy( 'click_source_link_group' );
	if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->edit_terms ) ) {
		return;
	}
	$list = 'edit-click_source_link_group' === $screen->id;
	echo '<div id="click-source-group-parent-tools" hidden>';
	if ( $list ) {
		echo '<label class="click-source-quick-parent"><span class="title">Parent Link Group</span>';
		wp_dropdown_categories( [
			'taxonomy'          => 'click_source_link_group',
			'hide_empty'        => false,
			'hierarchical'      => true,
			'name'              => 'parent',
			'id'                => 'click-source-quick-parent',
			'orderby'           => 'name',
			'selected'          => 0,
			'show_option_none'  => '— None —',
			'option_none_value' => '0',
		] );
		echo '</label>';
		echo '<label class="click-source-bulk-parent-wrap">Parent ';
		ob_start();
		wp_dropdown_categories( [
			'taxonomy'          => 'click_source_link_group',
			'hide_empty'        => false,
			'hierarchical'      => true,
			'name'              => 'click_source_bulk_parent',
			'id'                => 'click-source-bulk-parent',
			'orderby'           => 'name',
			'selected'          => '',
			'show_option_none'  => 'Select a parent…',
			'option_none_value' => '',
		] );
		$bulk_parent = ob_get_clean();
		$bulk_parent = str_replace(
			click_source_add_new_option_html(),
			click_source_add_new_option_html() . "\n\t" . '<option value="0">— Top level —</option>',
			$bulk_parent
		);
		echo $bulk_parent;
		echo '</label>';
	}
	echo '</div>';
	echo '<style>
	.click-source-quick-parent{display:block;margin-top:8px}
	.click-source-quick-parent select,.click-source-quick-parent .click-source-new-parent,#addtag .click-source-new-parent,.term-parent-wrap .click-source-new-parent{width:100%;margin-top:4px}
	.click-source-bulk-parent-wrap{margin-left:8px;vertical-align:middle}
	.click-source-bulk-parent-wrap .click-source-new-parent{margin-left:4px;max-width:12rem}
	</style>';
	$group_parent_script = <<<'CLICK_SOURCE_GROUPS'
(function () {
	var parentNonce = CLICK_SOURCE_PARENT_NONCE;

	function trim(value) {
		return String(value || "").replace(/^\s+|\s+$/g, "");
	}
	function fieldFor(select) {
		var next = select.nextElementSibling;
		return next && next.classList.contains("click-source-new-parent") ? next : null;
	}
	function sync(select) {
		var input = fieldFor(select);
		if (!input) {
			return;
		}
		input.style.display = select.value === "__new__" ? "block" : "none";
	}
	function attach(select) {
		if (!select || select.getAttribute("data-click-source-new-parent") || !select.querySelector('option[value="__new__"]')) {
			return;
		}
		select.setAttribute("data-click-source-new-parent", "1");
		var input = document.createElement("input");
		input.type = "text";
		input.className = "click-source-new-parent";
		input.name = "click_source_new_parent";
		input.placeholder = "New parent group name";
		input.maxLength = 200;
		input.autocomplete = "off";
		input.setAttribute("aria-label", "New parent group name");
		input.style.display = "none";
		select.insertAdjacentElement("afterend", input);
	}
	function rememberParent(data) {
		var termId = String(data.term_id);
		if (!/^[0-9]+$/.test(termId)) {
			throw new Error("The parent group could not be created.");
		}
		document.querySelectorAll("select").forEach(function (select) {
			if (select.name !== "parent" && select.name !== "click_source_bulk_parent") {
				return;
			}
			var exists = false;
			var i;
			for (i = 0; i < select.options.length; i++) {
				if (select.options[i].value === termId) {
					exists = true;
					break;
				}
			}
			if (!exists) {
				var option = document.createElement("option");
				option.value = termId;
				option.textContent = data.name || "";
				select.appendChild(option);
			}
		});
		if (!data.existed && data.row && !document.getElementById("tag-" + termId)) {
			var list = document.getElementById("the-list");
			if (list) {
				list.insertAdjacentHTML("afterbegin", data.row);
				var empty = list.querySelector("tr.no-items");
				if (empty) {
					empty.remove();
				}
			}
		}
		return termId;
	}
	function createParent(name) {
		if (!window.ajaxurl) {
			return Promise.reject(new Error("The parent group could not be created."));
		}
		var body = new URLSearchParams();
		body.set("action", "click_source_add_link_group_parent");
		body.set("_ajax_nonce", parentNonce);
		body.set("name", name);
		body.set("list_row", "1");
		return fetch(window.ajaxurl, {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
			body: body.toString()
		}).then(function (response) {
			return response.text().then(function (text) {
				var parsed;
				try {
					parsed = JSON.parse(text);
				} catch (e) {
					throw new Error("The parent group could not be created.");
				}
				if (!parsed || !response.ok || !parsed.success || !parsed.data || !parsed.data.term_id) {
					throw new Error((parsed && parsed.data && parsed.data.message) || "The parent group could not be created.");
				}
				return rememberParent(parsed.data);
			});
		});
	}
	function ensureOption(select, value, label) {
		var i;
		for (i = 0; i < select.options.length; i++) {
			if (select.options[i].value === value) {
				return;
			}
		}
		var option = document.createElement("option");
		option.value = value;
		option.textContent = label;
		select.appendChild(option);
	}

	document.querySelectorAll("select").forEach(attach);
	var tools = document.getElementById("click-source-group-parent-tools");
	var quick = tools ? tools.querySelector(".click-source-quick-parent") : null;
	var quickCol = document.querySelector("#inline-edit .inline-edit-col");
	if (quick && quickCol) {
		quickCol.appendChild(quick);
		var quickSelect = quick.querySelector("select");
		attach(quickSelect);
		if (quickSelect) {
			quickSelect.removeAttribute("id");
		}
	}
	var bulkSource = tools ? tools.querySelector(".click-source-bulk-parent-wrap") : null;
	if (bulkSource) {
		var bulkSelect = bulkSource.querySelector("select");
		if (bulkSelect) {
			bulkSelect.removeAttribute("id");
		}
		document.querySelectorAll(".bulkactions").forEach(function (bar, index) {
			var copy = index ? bulkSource.cloneNode(true) : bulkSource;
			var submit = bar.querySelector("input.button.action, button.button.action");
			if (submit) {
				submit.insertAdjacentElement("beforebegin", copy);
			} else {
				bar.appendChild(copy);
			}
			attach(copy.querySelector("select"));
		});
	}
	if (tools) {
		tools.remove();
	}
	document.querySelectorAll(".click-source-bulk-parent-wrap").forEach(function (wrap) {
		wrap.style.display = "none";
	});

	document.addEventListener("change", function (event) {
		var target = event.target;
		if (!target) {
			return;
		}
		if (target.name === "parent" || target.name === "click_source_bulk_parent") {
			sync(target);
		}
		if (target.name === "action" || target.name === "action2") {
			var bar = target.closest(".bulkactions");
			var wrap = bar ? bar.querySelector(".click-source-bulk-parent-wrap") : null;
			if (wrap) {
				wrap.style.display = target.value === "click_source_set_parent" ? "inline-block" : "none";
			}
		}
	});
	document.querySelectorAll(".click-source-bulk-parent-wrap select").forEach(function (select) {
		select.addEventListener("change", function () {
			var input = fieldFor(select);
			document.querySelectorAll(".click-source-bulk-parent-wrap select").forEach(function (other) {
				if (other !== select) {
					other.value = select.value;
					sync(other);
				}
			});
			document.querySelectorAll(".click-source-bulk-parent-wrap .click-source-new-parent").forEach(function (other) {
				if (other !== input) {
					other.value = input ? input.value : "";
				}
			});
		});
	});
	document.addEventListener("input", function (event) {
		var target = event.target;
		if (!target || !target.closest || target.name !== "click_source_new_parent" || !target.closest(".click-source-bulk-parent-wrap")) {
			return;
		}
		document.querySelectorAll(".click-source-bulk-parent-wrap .click-source-new-parent").forEach(function (other) {
			if (other !== target) {
				other.value = target.value;
			}
		});
	});

	var filter = document.getElementById("posts-filter");
	if (filter) {
		filter.addEventListener("submit", function (event) {
			var top = filter.querySelector('select[name="action"]');
			var bottom = filter.querySelector('select[name="action2"]');
			var actionSelect = top && top.value !== "-1" ? top : (bottom && bottom.value !== "-1" ? bottom : null);
			if (!actionSelect || actionSelect.value !== "click_source_set_parent") {
				return;
			}
			var bar = actionSelect.closest(".bulkactions");
			var select = bar ? bar.querySelector(".click-source-bulk-parent-wrap select") : null;
			var input = select ? fieldFor(select) : null;
			if (!select || select.value === "") {
				event.preventDefault();
				window.alert("Select a parent group.");
				return;
			}
			if (select.value === "__new__" && (!input || !trim(input.value))) {
				event.preventDefault();
				window.alert("Enter a parent group name.");
				if (input) {
					input.style.display = "block";
					input.focus();
				}
				return;
			}
			var chosen = select.value;
			var typed = input ? input.value : "";
			filter.querySelectorAll(".click-source-bulk-parent-wrap select").forEach(function (other) {
				other.value = chosen;
			});
			filter.querySelectorAll(".click-source-bulk-parent-wrap .click-source-new-parent").forEach(function (other) {
				other.value = typed;
			});
		});
	}

	var addButton = document.getElementById("submit");
	var addForm = document.getElementById("addtag");
	if (addButton && addForm) {
		addForm.addEventListener("submit", function (event) {
			var select = addForm.querySelector("select#parent");
			if (select && select.value === "__new__") {
				event.preventDefault();
			}
		});
		document.addEventListener("click", function (event) {
			if (event.target !== addButton && !(event.target.closest && event.target.closest("#submit") === addButton)) {
				return;
			}
			if (addButton.getAttribute("data-click-source-parent-ready") === "1") {
				addButton.removeAttribute("data-click-source-parent-ready");
				return;
			}
			var select = addForm.querySelector("select#parent");
			if (!select || select.value !== "__new__") {
				return;
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			var input = fieldFor(select);
			var parentName = input ? trim(input.value) : "";
			if (!parentName) {
				window.alert("Enter a parent group name.");
				if (input) {
					input.style.display = "block";
					input.focus();
				}
				return;
			}
			addButton.disabled = true;
			createParent(parentName).then(function (termId) {
				select.value = termId;
				if (select.value !== termId) {
					throw new Error("The parent group could not be selected.");
				}
				if (input) {
					input.value = "";
				}
				sync(select);
				addButton.disabled = false;
				addButton.setAttribute("data-click-source-parent-ready", "1");
				addButton.click();
			}).catch(function (err) {
				addButton.disabled = false;
				window.alert(err && err.message ? err.message : "The parent group could not be created.");
			});
		}, true);
	}

	var editForm = document.getElementById("edittag");
	if (editForm) {
		editForm.addEventListener("submit", function (event) {
			var select = editForm.querySelector("select#parent");
			var input = select ? fieldFor(select) : null;
			if (select && select.value === "__new__" && (!input || !trim(input.value))) {
				event.preventDefault();
				window.alert("Enter a parent group name.");
			}
		});
	}

	if (window.inlineEditTax && quickCol) {
		var originalEdit = inlineEditTax.edit;
		inlineEditTax.edit = function (id) {
			var result = originalEdit.apply(this, arguments);
			var termId = typeof id === "object" ? inlineEditTax.getId(id) : id;
			var row = document.getElementById("edit-" + termId);
			var select = row ? row.querySelector('select[name="parent"]') : null;
			var stored = document.querySelector("#inline_" + termId + " .parent");
			if (select && stored) {
				var parentId = String(parseInt(stored.textContent, 10) || 0);
				if (parentId !== "0") {
					ensureOption(select, parentId, "Current parent");
				}
				select.value = parentId;
				var safeId = String(termId).replace(/[^0-9]/g, "");
				var selfOption = safeId ? select.querySelector('option[value="' + safeId + '"]') : null;
				if (selfOption) {
					selfOption.disabled = true;
				}
				sync(select);
			}
			return result;
		};
	}

	document.addEventListener("click", function (event) {
		var button = event.target && event.target.closest ? event.target.closest("tr.inline-editor .save") : null;
		if (!button) {
			return;
		}
		var row = button.closest("tr.inline-editor");
		var select = row ? row.querySelector('select[name="parent"]') : null;
		if (!select || select.value !== "__new__") {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		if (row.getAttribute("data-click-source-saving") === "1") {
			return;
		}
		var input = fieldFor(select);
		var parentName = input ? trim(input.value) : "";
		if (!parentName) {
			window.alert("Enter a parent group name.");
			if (input) {
				input.style.display = "block";
				input.focus();
			}
			return;
		}
		row.setAttribute("data-click-source-saving", "1");
		createParent(parentName).then(function (termId) {
			select.value = termId;
			if (select.value !== termId) {
				throw new Error("The parent group could not be selected.");
			}
			if (input) {
				input.value = "";
			}
			sync(select);
			row.removeAttribute("data-click-source-saving");
			if (window.inlineEditTax) {
				inlineEditTax.save(button);
			}
		}).catch(function (err) {
			row.removeAttribute("data-click-source-saving");
			window.alert(err && err.message ? err.message : "The parent group could not be created.");
		});
	}, true);
	document.addEventListener("keydown", function (event) {
		if (event.key !== "Enter" || !event.target || !event.target.closest) {
			return;
		}
		var row = event.target.closest("tr.inline-editor");
		if (!row) {
			return;
		}
		var select = row.querySelector('select[name="parent"]');
		if (!select || select.value !== "__new__") {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		var save = row.querySelector(".save");
		if (save) {
			save.click();
		}
	}, true);
})();
CLICK_SOURCE_GROUPS;
	$group_parent_script = str_replace(
		'CLICK_SOURCE_PARENT_NONCE',
		wp_json_encode( wp_create_nonce( 'click_source_add_link_group_parent' ) ),
		$group_parent_script
	);
	echo '<script>' . $group_parent_script . '</script>';
}, 30 );

add_action( 'admin_footer', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'click_source_link' !== $screen->id ) {
		return;
	}
	$taxonomy = get_taxonomy( 'click_source_link_group' );
	if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->edit_terms ) ) {
		return;
	}
	echo '<script>
(function () {
	var nonce = ' . wp_json_encode( wp_create_nonce( 'click_source_add_link_group_parent' ) ) . ';
	var adder = document.getElementById("click_source_link_group-add");
	var select = document.getElementById("newclick_source_link_group_parent");
	if (!adder || !select || document.getElementById("click-source-new-parent-name")) {
		return;
	}
	var input = document.createElement("input");
	input.type = "text";
	input.id = "click-source-new-parent-name";
	input.name = "click_source_new_parent_name";
	input.placeholder = "New parent group name";
	input.maxLength = 200;
	input.autocomplete = "off";
	input.setAttribute("aria-label", "New parent group name");
	input.style.cssText = "display:none;width:100%;margin-top:4px";
	var error = document.createElement("span");
	error.id = "click-source-new-parent-error";
	error.setAttribute("role", "alert");
	error.style.cssText = "display:none;color:#b32d2e;margin-top:4px";
	select.insertAdjacentElement("afterend", error);
	select.insertAdjacentElement("afterend", input);

	function currentSelect() {
		return document.getElementById("newclick_source_link_group_parent");
	}
	function showError(message) {
		error.textContent = message || "";
		error.style.display = message ? "block" : "none";
	}
	function sync() {
		var current = currentSelect();
		var custom = !!(current && current.value === "__new__");
		input.style.display = custom ? "block" : "none";
		if (!custom) {
			showError("");
		}
	}
	document.addEventListener("change", function (event) {
		if (event.target && event.target.id === "newclick_source_link_group_parent") {
			sync();
		}
	});
	input.addEventListener("keydown", function (event) {
		if (event.key === "Enter") {
			event.preventDefault();
			var button = document.getElementById("click_source_link_group-add-submit");
			if (button) {
				button.click();
			}
		}
	});
	// Enter in the group-name field is handled by WordPress with a jQuery click,
	// which would save the nested group before this parent exists. Catch it first.
	document.addEventListener("keydown", function (event) {
		if (event.key !== "Enter") {
			return;
		}
		var nameInput = document.getElementById("newclick_source_link_group");
		if (event.target !== nameInput && event.target !== input) {
			return;
		}
		var current = currentSelect();
		if (!current || current.value !== "__new__") {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		var button = document.getElementById("click_source_link_group-add-submit");
		if (button) {
			button.click();
		}
	}, true);
	document.addEventListener("click", function (event) {
		var target = event.target;
		if (!target || !target.closest) {
			return;
		}
		var button = target.closest("#click_source_link_group-add-submit");
		if (!button) {
			return;
		}
		if (button.getAttribute("data-click-source-parent-ready") === "1") {
			button.removeAttribute("data-click-source-parent-ready");
			return;
		}
		var current = currentSelect();
		if (!current || current.value !== "__new__") {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		var nameInput = document.getElementById("newclick_source_link_group");
		var groupName = nameInput ? nameInput.value.replace(/^\\s+|\\s+$/g, "") : "";
		if (!nameInput || !groupName || nameInput.classList.contains("form-input-tip")) {
			showError("Enter the new link group name. The parent is where that group is nested.");
			if (nameInput) {
				nameInput.focus();
			}
			return;
		}
		var parentName = input.value.replace(/^\\s+|\\s+$/g, "");
		if (!parentName) {
			showError("Enter a parent group name, or choose an existing parent.");
			input.focus();
			return;
		}
		showError("");
		button.disabled = true;
		var body = new URLSearchParams();
		body.set("action", "click_source_add_link_group_parent");
		body.set("_ajax_nonce", nonce);
		body.set("name", parentName);
		fetch(window.ajaxurl, {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
			body: body.toString()
		}).then(function (response) {
			return response.text().then(function (text) {
				var parsed;
				try {
					parsed = JSON.parse(text);
				} catch (e) {
					throw new Error("The parent group could not be created.");
				}
				if (!parsed || typeof parsed !== "object" || !response.ok || !parsed.success || !parsed.data || !parsed.data.term_id) {
					throw new Error((parsed && parsed.data && parsed.data.message) || "The parent group could not be created.");
				}
				return parsed.data;
			});
		}).then(function (data) {
			var termId = String(data.term_id);
			if (!/^[0-9]+$/.test(termId)) {
				throw new Error("The parent group could not be created.");
			}
			var dropdown = current.isConnected ? current : currentSelect();
			if (!dropdown) {
				throw new Error("The parent group could not be selected.");
			}
			var option = dropdown.querySelector(\'option[value="\' + termId + \'"]\');
			if (!option) {
				option = document.createElement("option");
				option.value = termId;
				option.textContent = data.name || parentName;
				dropdown.appendChild(option);
			}
			dropdown.value = termId;
			if (dropdown.value !== termId) {
				throw new Error("The parent group could not be selected.");
			}
			input.value = "";
			sync();
			button.disabled = false;
			button.setAttribute("data-click-source-parent-ready", "1");
			button.click();
		}).catch(function (err) {
			button.disabled = false;
			showError(err && err.message ? err.message : "The parent group could not be created.");
		});
	}, true);
	sync();
})();
</script>';
} );

/**
 * Clicks / orders / revenue / conversion columns on the Tracking Links list
 * (trailing 30 days, from the click logs + report aggregates).
 */
add_filter( 'manage_click_source_link_posts_columns', function ( $cols ) {
	$cols['cs_link']    = 'Link';
	$cols['cs_clicks']  = 'Clicks (30d)';
	$cols['cs_orders']  = 'Orders (30d)';
	$cols['cs_revenue'] = 'Revenue (30d)';
	$cols['cs_rate']    = 'Conv. (30d)';
	return $cols;
} );
add_action( 'manage_click_source_link_posts_custom_column', function ( $col, $post_id ) {
	if ( 0 !== strpos( $col, 'mm_' ) ) {
		return;
	}
	$post = get_post( $post_id );
	$s    = click_source_link_stats_30d()[ $post ? $post->post_name : '' ] ?? [ 'clicks' => 0, 'orders' => 0, 'revenue' => 0.0 ];
	switch ( $col ) {
		case 'cs_link':
			if ( ! $post || ! $post->post_name ) {
				echo '—';
				break;
			}
			$url   = home_url( '/go/' . $post->post_name . '/' );
			$money = static function ( $amount ) {
				return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES );
			};
			$rate  = $s['clicks'] > 0 ? round( 100 * $s['orders'] / $s['clicks'], 1 ) . '%' : '—';
			$info  = [
				'URL stub'          => $post->post_name,
				'Share URL'         => $url,
				'Destination'       => (string) get_post_meta( $post->ID, '_click_source_dest', true ),
				'Channel'           => (string) get_post_meta( $post->ID, '_click_source_ch', true ),
				'Outreach (medium)' => (string) get_post_meta( $post->ID, '_click_source_md', true ),
				'Campaign'          => ( (string) get_post_meta( $post->ID, '_click_source_cmp', true ) ) ?: $post->post_name . ' (stub)',
				'Execution'         => (string) get_post_meta( $post->ID, '_click_source_cr', true ),
				'Clicks (lifetime)' => (string) (int) get_post_meta( $post->ID, '_click_source_clicks', true ),
				'Clicks (30d)'      => (string) (int) $s['clicks'],
				'Orders (30d)'      => (string) (int) $s['orders'],
				'Revenue (30d)'     => $money( $s['revenue'] ),
				'Conv. rate (30d)'  => $rate,
			];
			echo '<button type="button" class="button button-small cs-copy" data-url="' . esc_attr( $url ) . '">Copy link</button> ';
			echo '<button type="button" class="button button-small cs-info" data-info="' . esc_attr( wp_json_encode( $info ) ) . '">More info</button>';
			break;
		case 'cs_clicks':
			echo (int) $s['clicks'];
			break;
		case 'cs_orders':
			echo (int) $s['orders'];
			break;
		case 'cs_revenue':
			echo wp_kses_post( wc_price( $s['revenue'] ) );
			break;
		case 'cs_rate':
			echo esc_html( $s['clicks'] > 0 ? round( 100 * $s['orders'] / $s['clicks'], 1 ) . '%' : '—' );
			break;
	}
}, 10, 2 );

/**
 * Copy-link + more-info dialog behavior on the Tracking Links list screen.
 */
add_action( 'admin_footer', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-click_source_link' !== $screen->id ) {
		return;
	}
	echo '<dialog id="click-source-dialog" style="max-width:520px;border:1px solid #c3c4c7;border-radius:4px;padding:20px">';
	echo '<h2 style="margin-top:0">Link</h2>';
	echo '<dl id="click-source-dialog-body" style="margin:0"></dl>';
	echo '<p style="margin-bottom:0;text-align:right"><button type="button" class="button" id="click-source-dialog-close">Close</button></p>';
	echo '</dialog>';
	echo '<script>
	document.addEventListener("click", function (e) {
		var copy = e.target.closest(".cs-copy");
		if (copy) {
			var url = copy.dataset.url;
			var done = function () {
				copy.textContent = "Copied!";
				setTimeout(function () { copy.textContent = "Copy link"; }, 1200);
			};
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(url).then(done);
			} else {
				var ta = document.createElement("textarea");
				ta.value = url;
				document.body.appendChild(ta);
				ta.select();
				document.execCommand("copy");
				document.body.removeChild(ta);
				done();
			}
			return;
		}
		var infoBtn = e.target.closest(".cs-info");
		if (infoBtn) {
			var info = JSON.parse(infoBtn.dataset.info);
			var body = document.getElementById("click-source-dialog-body");
			body.innerHTML = "";
			Object.keys(info).forEach(function (k) {
				var dt = document.createElement("dt");
				dt.textContent = k;
				dt.style.cssText = "font-weight:600;margin-top:8px";
				var dd = document.createElement("dd");
				dd.textContent = info[k] === "" ? "—" : info[k];
				dd.style.cssText = "margin:0;word-break:break-all";
				body.appendChild(dt);
				body.appendChild(dd);
			});
			document.getElementById("click-source-dialog").showModal();
		}
	});
	document.getElementById("click-source-dialog-close").addEventListener("click", function () {
		document.getElementById("click-source-dialog").close();
	});
	</script>';
} );

function click_source_execution_taken( $execution, $exclude_post_id = 0 ) {
	global $wpdb;
	$execution = (string) $execution;
	if ( '' === $execution ) {
		return false;
	}
	$sql  = "SELECT p.ID FROM {$wpdb->posts} p
		INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s
		WHERE p.post_type = 'click_source_link' AND p.post_status NOT IN ('trash','auto-draft')";
	$args = [ '_click_source_cr', $execution ];
	if ( $exclude_post_id ) {
		$sql   .= ' AND p.ID <> %d';
		$args[] = absint( $exclude_post_id );
	}
	$sql .= ' LIMIT 1';
	return (bool) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
}

function click_source_unique_execution( $base, $exclude_post_id = 0 ) {
	global $wpdb;
	$base = (string) $base;
	if ( '' === $base || ! click_source_execution_taken( $base, $exclude_post_id ) ) {
		return $base;
	}
	$taken = $wpdb->get_col( $wpdb->prepare(
		"SELECT pm.meta_value FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = '_click_source_cr'
		   AND pm.meta_value LIKE %s
		   AND p.post_type = 'click_source_link'
		   AND p.post_status NOT IN ('trash','auto-draft')
		   AND p.ID <> %d",
		$wpdb->esc_like( $base . '-copy' ) . '%',
		absint( $exclude_post_id )
	) );
	$taken = array_flip( (array) $taken );
	for ( $n = 2; $n <= 100; $n++ ) {
		$candidate = $base . '-copy' . ( 2 === $n ? '' : $n );
		if ( ! isset( $taken[ $candidate ] ) ) {
			return $candidate;
		}
	}
	return $base . '-' . wp_generate_password( 6, false, false );
}

function click_source_link_save_notice( $message ) {
	$user_id = get_current_user_id();
	if ( $user_id && $message ) {
		set_transient( 'click_source_link_save_notice_' . $user_id, (string) $message, MINUTE_IN_SECONDS );
	}
}

add_action( 'save_post_click_source_link', function ( $post_id ) {
	static $updating = false;
	if ( $updating ) {
		return;
	}
	if ( ! isset( $_POST['click_source_link_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['click_source_link_nonce'] ) ), 'click_source_link_save' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	if ( isset( $_POST['click_source_dest'] ) ) {
		$dest = esc_url_raw( wp_unslash( $_POST['click_source_dest'] ) );
		if ( $dest && click_source_dest_targets_go( $dest ) ) {
			click_source_link_save_notice( 'Destination cannot be a /go/ tracking URL (that would redirect in a loop). The previous destination was kept.' );
		} else {
			update_post_meta( $post_id, '_click_source_dest', $dest );
		}
	}

	// Dropdown fields: "__new__" means "use the companion text input instead".
	$resolve = static function ( $field ) {
		$v = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		if ( '__new__' === $v ) {
			$v = isset( $_POST[ $field . '_new' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field . '_new' ] ) ) : '';
		}
		return $v;
	};
	update_post_meta( $post_id, '_click_source_ch', $resolve( 'click_source_ch' ) );
	update_post_meta( $post_id, '_click_source_md', $resolve( 'click_source_md' ) );
	update_post_meta( $post_id, '_click_source_cmp', $resolve( 'click_source_cmp' ) );
	if ( isset( $_POST['click_source_cr'] ) ) {
		$execution = sanitize_text_field( wp_unslash( $_POST['click_source_cr'] ) );
		if ( $execution && click_source_execution_taken( $execution, $post_id ) ) {
			click_source_link_save_notice( 'Execution must be globally unique. The previous Execution value was kept.' );
		} else {
			update_post_meta( $post_id, '_click_source_cr', $execution );
		}
	}

	// Operator-chosen URL stub; wp_unique_post_slug guards against duplicates
	// (a taken stub gets a numeric suffix rather than colliding).
	if ( ! empty( $_POST['click_source_slug'] ) ) {
		$desired = sanitize_title( wp_unslash( $_POST['click_source_slug'] ) );
		$post    = get_post( $post_id );
		if ( $desired && $post && $desired !== $post->post_name ) {
			$unique   = wp_unique_post_slug( $desired, $post_id, $post->post_status, 'click_source_link', 0 );
			$updating = true;
			wp_update_post( [ 'ID' => $post_id, 'post_name' => $unique ] );
			$updating = false;
		}
	}
} );

add_action( 'admin_notices', function () {
	$key     = 'click_source_link_save_notice_' . get_current_user_id();
	$message = get_transient( $key );
	if ( $message ) {
		delete_transient( $key );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}
} );

function click_source_duplicate_tracking_link( $source_id ) {
	$source = get_post( $source_id );
	if ( ! $source || 'click_source_link' !== $source->post_type || ! current_user_can( 'edit_post', $source_id ) ) {
		return new WP_Error( 'invalid_link', 'Link not found or not editable.' );
	}
	$post_type = get_post_type_object( 'click_source_link' );
	$taxonomy  = get_taxonomy( 'click_source_link_group' );
	if ( ! $post_type || ! current_user_can( $post_type->cap->create_posts ) ) {
		return new WP_Error( 'cannot_create', 'You cannot create links.' );
	}
	if ( $taxonomy && ! current_user_can( $taxonomy->cap->assign_terms ) ) {
		return new WP_Error( 'cannot_group', 'You cannot assign tracking-link groups.' );
	}
	$new_id = wp_insert_post( [
		'post_type'   => 'click_source_link',
		'post_status' => 'draft',
		'post_title'  => $source->post_title . ' (Copy)',
		'post_name'   => sanitize_title( $source->post_name . '-copy' ),
		'post_author' => get_current_user_id(),
	], true );
	if ( is_wp_error( $new_id ) ) {
		return $new_id;
	}
	foreach ( [ '_click_source_dest', '_click_source_ch', '_click_source_md', '_click_source_cmp', '_click_source_cr' ] as $meta_key ) {
		$value = get_post_meta( $source_id, $meta_key, true );
		if ( '_click_source_cr' === $meta_key && '' !== $value ) {
			$value = click_source_unique_execution( (string) $value, $new_id );
		}
		if ( '' !== $value && false === update_post_meta( $new_id, $meta_key, $value ) ) {
			wp_delete_post( $new_id, true );
			return new WP_Error( 'copy_meta_failed', 'The copied link settings could not be saved.' );
		}
	}
	$groups = wp_get_object_terms( $source_id, 'click_source_link_group', [ 'fields' => 'ids' ] );
	if ( ! is_wp_error( $groups ) && $groups ) {
		$assigned = click_source_link_group_set_terms( $new_id, array_map( 'intval', $groups ) );
		if ( is_wp_error( $assigned ) ) {
			wp_delete_post( $new_id, true );
			return $assigned;
		}
	} elseif ( is_wp_error( $groups ) ) {
		wp_delete_post( $new_id, true );
		return $groups;
	}
	click_source_edge_queue_saved_link( $new_id );
	return $new_id;
}

add_filter( 'post_row_actions', function ( $actions, $post ) {
	if ( 'click_source_link' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
		return $actions;
	}
	$post_type = get_post_type_object( 'click_source_link' );
	$taxonomy  = get_taxonomy( 'click_source_link_group' );
	if ( ! $post_type || ! current_user_can( $post_type->cap->create_posts )
		|| ( $taxonomy && ! current_user_can( $taxonomy->cap->assign_terms ) ) ) {
		return $actions;
	}
	$url = wp_nonce_url(
		add_query_arg( [ 'action' => 'click_source_copy_tracking_link', 'post' => $post->ID ], admin_url( 'admin-post.php' ) ),
		'click_source_copy_tracking_link_' . $post->ID
	);
	$actions['click_source_copy'] = '<a href="' . esc_url( $url ) . '">Copy</a>';
	return $actions;
}, 10, 2 );

add_action( 'admin_post_click_source_copy_tracking_link', function () {
	$post_id = absint( $_GET['post'] ?? 0 );
	check_admin_referer( 'click_source_copy_tracking_link_' . $post_id );
	$new_id = click_source_duplicate_tracking_link( $post_id );
	if ( is_wp_error( $new_id ) ) {
		wp_die( esc_html( $new_id->get_error_message() ) );
	}
	wp_safe_redirect( get_edit_post_link( $new_id, 'url' ) );
	exit;
} );

add_filter( 'bulk_actions-edit-click_source_link', function ( $actions ) {
	$post_type = get_post_type_object( 'click_source_link' );
	if ( $post_type && current_user_can( $post_type->cap->create_posts ) ) {
		$actions['click_source_copy'] = 'Copy links';
	}
	return $actions;
} );
add_filter( 'handle_bulk_actions-edit-click_source_link', function ( $redirect, $action, $post_ids ) {
	if ( 'click_source_copy' !== $action ) {
		return $redirect;
	}
	$copied = 0;
	$failed = 0;
	foreach ( $post_ids as $post_id ) {
		if ( ! is_wp_error( click_source_duplicate_tracking_link( (int) $post_id ) ) ) {
			$copied++;
		} else {
			$failed++;
		}
	}
	return add_query_arg( [ 'click_source_copied' => $copied, 'click_source_copy_failed' => $failed ], $redirect );
}, 10, 3 );

add_action( 'admin_notices', function () {
	if ( ! isset( $_GET['click_source_copied'] ) ) {
		return;
	}
	$copied = absint( $_GET['click_source_copied'] );
	$failed = absint( $_GET['click_source_copy_failed'] ?? 0 );
	$message = sprintf( '%d link(s) copied as drafts.', $copied );
	if ( $failed ) {
		$message .= ' ' . sprintf( '%d copy operation(s) failed.', $failed );
	}
	echo '<div class="notice ' . ( $failed ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
} );

/**
 * Group-first browser for the main Tracking Links screen. The standard
 * WordPress table remains available in a collapsed management section.
 */
add_action( 'admin_footer', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-click_source_link' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$terms = get_terms( [
		'taxonomy'   => 'click_source_link_group',
		'hide_empty' => false,
	] );
	if ( is_wp_error( $terms ) ) {
		$terms = [];
	}
	$children = [];
	foreach ( $terms as $term ) {
		$children[ (int) $term->parent ][] = $term;
	}
	$render_group = function ( $term, $depth = 0 ) use ( &$render_group, $children ) {
		if ( $depth > 20 ) {
			return;
		}
		$child_terms  = $children[ (int) $term->term_id ] ?? [];
		echo '<details class="click-source-group-node" data-term-id="' . (int) $term->term_id . '" style="margin-left:' . (int) ( $depth * 18 ) . 'px">';
		echo '<summary><strong>' . esc_html( $term->name ) . '</strong> <span>(' . (int) $term->count . ' published link' . ( 1 === (int) $term->count ? '' : 's' ) . ')</span></summary>';
		echo '<div class="click-source-group-contents">';
		echo '<div class="click-source-group-direct" data-loaded="0"><p class="description">Open to load this group&rsquo;s links.</p></div>';
		foreach ( $child_terms as $child ) {
			$render_group( $child, $depth + 1 );
		}
		echo '</div></details>';
	};
	$render_group_options = function ( $parent = 0, $depth = 0 ) use ( &$render_group_options, $children ) {
		if ( $depth > 20 ) {
			return;
		}
		foreach ( $children[ (int) $parent ] ?? [] as $term ) {
			echo '<option value="' . (int) $term->term_id . '">' . esc_html( str_repeat( '— ', $depth ) . $term->name ) . '</option>';
			$render_group_options( $term->term_id, $depth + 1 );
		}
	};

	echo '<div id="click-source-group-browser" style="display:none">';
	echo '<div class="click-source-group-browser-head"><h2>Link Groups</h2><div>';
	echo '<a class="button" href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=click_source_link_group&post_type=click_source_link' ) ) . '">Manage groups</a> ';
	echo '<a class="button button-primary" href="' . esc_url( admin_url( 'edit.php?post_type=click_source_link&page=click-source-bulk-outreach' ) ) . '">Bulk Create Outreach</a>';
	echo '</div></div>';
	echo '<div class="click-source-group-assign"><strong>Quick group assignment:</strong> <button type="button" class="button" id="click-source-select-visible">Select visible links</button> <select id="click-source-assign-group"><option value="">Select a group…</option>';
	$render_group_options();
	echo '</select> <button type="button" class="button" id="click-source-assign-selected">Add selected links to group</button> <span id="click-source-assign-status"></span></div>';
	if ( $terms ) {
		foreach ( $children[0] ?? [] as $root_term ) {
			$render_group( $root_term );
		}
	} else {
		echo '<p>No link groups yet. Create one with <strong>Manage groups</strong>, or use <strong>Bulk Create Outreach</strong>.</p>';
	}
	$ungrouped_count = click_source_ungrouped_published_link_count();
	$ungrouped_count_html = '';
	if ( null !== $ungrouped_count ) {
		$ungrouped_count_html = ' <span>(' . (int) $ungrouped_count . ' published link' . ( 1 === $ungrouped_count ? '' : 's' ) . ')</span>';
	}
	echo '<details class="click-source-group-node click-source-ungrouped" data-term-id="0"><summary><strong>Ungrouped</strong>' . $ungrouped_count_html . '</summary><div class="click-source-group-contents">';
	echo '<div class="click-source-group-direct" data-loaded="0"><p class="description">Open to load ungrouped links.</p></div>';
	echo '</div></details>';
	echo '</div>';
	echo '<style>
	#click-source-group-browser{margin:14px 0 18px;padding:16px;background:#fff;border:1px solid #c3c4c7}
	.click-source-group-browser-head{display:flex;justify-content:space-between;align-items:center;gap:12px}
	.click-source-group-browser-head h2{margin:0}
	.click-source-group-assign{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:14px 0;padding:10px;background:#f0f6fc;border:1px solid #c5d9ed}
	.click-source-group-assign select{min-width:240px}
	.click-source-group-node{margin-top:8px;border:1px solid #dcdcde;background:#f9f9f9}
	.click-source-group-node>summary{cursor:pointer;padding:10px 12px}
	.click-source-group-node>summary span{color:#646970;font-weight:400}
	.click-source-group-contents{padding:0 10px 10px}
	.click-source-group-link{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:9px 10px;margin-top:6px;background:#fff;border-left:3px solid #2271b1}
	.click-source-group-info{flex:1}
	.click-source-group-meta{color:#646970;font-size:12px;margin-top:2px}
	.click-source-link-status{display:inline-block;padding:1px 5px;border-radius:3px;background:#f0f0f1;color:#50575e;font-size:11px;text-transform:uppercase}
	.click-source-group-actions{white-space:nowrap}
	#click-source-flat-links>summary{cursor:pointer;padding:10px 0;font-size:1.15em;font-weight:600}
	@media(max-width:782px){.click-source-group-browser-head,.click-source-group-link{align-items:flex-start;flex-direction:column}.click-source-group-actions{white-space:normal}.click-source-group-assign{align-items:stretch;flex-direction:column}}
	</style>';
	echo '<script>
	(function(){
		var browser=document.getElementById("click-source-group-browser");
		var form=document.getElementById("posts-filter");
		if(!browser||!form){return;}
		var nonce=' . wp_json_encode( wp_create_nonce( 'click_source_group_links' ) ) . ';
		var assignNonce=' . wp_json_encode( wp_create_nonce( 'click_source_assign_links_group' ) ) . ';
		var draftNonce=' . wp_json_encode( wp_create_nonce( 'click_source_link_to_draft' ) ) . ';
		function renderLink(item){
			var row=document.createElement("div");row.className="click-source-group-link";
			var checkbox=document.createElement("input");checkbox.type="checkbox";checkbox.className="click-source-group-select";checkbox.value=item.id;checkbox.setAttribute("aria-label","Select "+(item.title||"link"));row.appendChild(checkbox);
			var info=document.createElement("div");info.className="click-source-group-info";
			var title=document.createElement("strong");title.textContent=item.title||"(untitled)";info.appendChild(title);
			var status=document.createElement("span");status.className="click-source-link-status";status.textContent=item.status;info.appendChild(document.createTextNode(" "));info.appendChild(status);
			var meta=document.createElement("div");meta.className="click-source-group-meta";meta.textContent="/go/"+item.stub+"/"+(item.path?" · "+item.path:"");info.appendChild(meta);
			var actions=document.createElement("div");actions.className="click-source-group-actions";
			var copy=document.createElement("button");copy.type="button";copy.className="button button-small cs-copy";copy.dataset.url=item.url;copy.textContent="Copy link";actions.appendChild(copy);actions.appendChild(document.createTextNode(" "));
			if(item.status!=="draft"){
				var draft=document.createElement("button");draft.type="button";draft.className="button button-small";draft.textContent="Move to draft";
				draft.addEventListener("click",function(){
					if(!window.confirm("Move \""+(item.title||"this link")+"\" to draft? Its /go/ link will stop redirecting until it is published again.")){return;}
					draft.disabled=true;draft.textContent="Moving…";
					var fd=new FormData();fd.append("action","click_source_link_to_draft");fd.append("_ajax_nonce",draftNonce);fd.append("post_id",item.id);
					fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json();}).then(function(res){
						if(!res||!res.success){throw new Error(res&&res.data?res.data:"Could not move link to draft");}
						status.textContent="draft";item.status="draft";draft.remove();
					}).catch(function(error){draft.disabled=false;draft.textContent="Move to draft";window.alert(error.message);});
				});
				actions.appendChild(draft);actions.appendChild(document.createTextNode(" "));
			}
			var edit=document.createElement("a");edit.className="button button-small";edit.href=item.edit_url;edit.textContent="Edit";actions.appendChild(edit);
			row.appendChild(info);row.appendChild(actions);return row;
		}
		function loadPage(details,page){
			var target=details.querySelector(":scope > .click-source-group-contents > .click-source-group-direct");
			if(!target){return;}
			target.dataset.loaded="loading";
			if(page===1){target.innerHTML="<p class=\"description\">Loading links…</p>";}
			else{var loadingButton=target.querySelector(".click-source-load-more");if(loadingButton){loadingButton.disabled=true;loadingButton.textContent="Loading…";}}
			var fd=new FormData();fd.append("action","click_source_group_links");fd.append("_ajax_nonce",nonce);fd.append("term_id",details.dataset.termId);fd.append("page",page);
			fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json();}).then(function(res){
				if(!res||!res.success){throw new Error(res&&res.data?res.data:"Could not load links");}
				if(page===1){target.innerHTML="";}
				else{var old=target.querySelector(".click-source-load-more");if(old){old.remove();}}
				res.data.items.forEach(function(item){target.appendChild(renderLink(item));});
				if(!target.children.length){target.innerHTML="<p class=\"description\">This group has no direct links.</p>";}
				if(page<res.data.total_pages){
					var more=document.createElement("button");more.type="button";more.className="button click-source-load-more";more.textContent="Load more";
					more.addEventListener("click",function(){loadPage(details,page+1);});target.appendChild(more);
				}
				target.dataset.loaded="1";
			}).catch(function(error){
				target.dataset.loaded=page===1?"0":"1";
				if(page===1){target.innerHTML="";var p=document.createElement("p");p.className="description";p.textContent=error.message+" — close and reopen to retry.";target.appendChild(p);}
				else{var button=target.querySelector(".click-source-load-more");if(button){button.disabled=false;button.textContent="Load more";window.alert(error.message);}}
			});
		}
		browser.querySelectorAll(".click-source-group-node").forEach(function(details){
			details.addEventListener("toggle",function(){
				var target=details.querySelector(":scope > .click-source-group-contents > .click-source-group-direct");
				if(details.open&&target&&target.dataset.loaded==="0"){loadPage(details,1);}
			});
		});
		var assignButton=document.getElementById("click-source-assign-selected");
		document.getElementById("click-source-select-visible").addEventListener("click",function(){
			var selected=0;
			browser.querySelectorAll(".click-source-group-select").forEach(function(box){box.checked=false;});
			browser.querySelectorAll(".click-source-group-select").forEach(function(box){
				if(box.getClientRects().length&&selected<100){box.checked=true;selected++;}
			});
			document.getElementById("click-source-assign-status").textContent=selected+" visible link(s) selected"+(selected===100?" (maximum per assignment)":"")+".";
		});
		assignButton.addEventListener("click",function(){
			var group=document.getElementById("click-source-assign-group").value;
			var selected=Array.prototype.slice.call(browser.querySelectorAll(".click-source-group-select:checked"));
			var status=document.getElementById("click-source-assign-status");
			if(!group){status.textContent="Select a destination group.";return;}
			if(!selected.length){status.textContent="Select at least one visible link.";return;}
			var ids=[];selected.forEach(function(box){if(ids.indexOf(box.value)===-1){ids.push(box.value);}});
			if(ids.length>100){status.textContent="Assign at most 100 links at a time.";return;}
			assignButton.disabled=true;status.textContent="Assigning…";
			var fd=new FormData();fd.append("action","click_source_assign_links_group");fd.append("_ajax_nonce",assignNonce);fd.append("term_id",group);
			ids.forEach(function(id){fd.append("post_ids[]",id);});
			fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json();}).then(function(res){
				if(!res||!res.success){throw new Error(res&&res.data?res.data:"Could not assign links");}
				var assignedIds=res.data.assigned_ids.map(String);
				selected.forEach(function(box){if(assignedIds.indexOf(box.value)!==-1){box.checked=false;}});
				var targetDetails=browser.querySelector(".click-source-group-node[data-term-id=\""+group+"\"]");
				if(targetDetails){var direct=targetDetails.querySelector(":scope > .click-source-group-contents > .click-source-group-direct");if(direct){direct.dataset.loaded="0";if(targetDetails.open){loadPage(targetDetails,1);}}}
				var ungrouped=browser.querySelector(".click-source-ungrouped");
				if(ungrouped&&assignedIds.length){var ungroupedDirect=ungrouped.querySelector(":scope > .click-source-group-contents > .click-source-group-direct");ungroupedDirect.dataset.loaded="0";if(ungrouped.open){loadPage(ungrouped,1);}}
				status.textContent=res.data.assigned+" link(s) added"+(res.data.failed?" · "+res.data.failed+" failed":"")+".";
			}).catch(function(error){status.textContent=error.message;}).then(function(){assignButton.disabled=false;});
		});
		form.parentNode.insertBefore(browser,form);
		browser.style.display="";
		var flat=document.createElement("details");
		flat.id="click-source-flat-links";
		var summary=document.createElement("summary");
		summary.textContent="All links — flat management table";
		form.parentNode.insertBefore(flat,form);
		flat.appendChild(summary);
		flat.appendChild(form);
	})();
	</script>';
} );

/**
 * Published links with no group. Null when the count query fails.
 */
function click_source_ungrouped_published_link_count() {
	global $wpdb;
	$count = $wpdb->get_var(
		"SELECT COUNT(*)
		 FROM {$wpdb->posts} p
		 WHERE p.post_type = 'click_source_link'
		   AND p.post_status = 'publish'
		   AND NOT EXISTS (
		     SELECT 1
		     FROM {$wpdb->term_relationships} tr
		     INNER JOIN {$wpdb->term_taxonomy} tt
		       ON tt.term_taxonomy_id = tr.term_taxonomy_id
		     WHERE tr.object_id = p.ID
		       AND tt.taxonomy = 'click_source_link_group'
		   )"
	);
	if ( $wpdb->last_error ) {
		return null;
	}
	return (int) $count;
}

/**
 * Every nested group under this one. Used so a link stored on both a parent
 * and a subgroup is listed only in the subgroup.
 */
function click_source_link_group_descendant_ids( $term_id ) {
	$term_id = absint( $term_id );
	if ( ! $term_id ) {
		return [];
	}
	$children = get_term_children( $term_id, 'click_source_link_group' );
	if ( is_wp_error( $children ) || ! is_array( $children ) ) {
		return [];
	}
	return array_values( array_unique( array_filter( array_map( 'absint', $children ) ) ) );
}

add_action( 'wp_ajax_click_source_group_links', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_group_links' );
	$term_id = absint( $_POST['term_id'] ?? 0 );
	$page    = max( 1, absint( $_POST['page'] ?? 1 ) );
	if ( $term_id && ! term_exists( $term_id, 'click_source_link_group' ) ) {
		wp_send_json_error( 'This link group no longer exists.' );
	}
	$tax_query = $term_id
		? [
			'relation' => 'AND',
			[ 'taxonomy' => 'click_source_link_group', 'field' => 'term_id', 'terms' => [ $term_id ], 'include_children' => false ],
		]
		: [ [ 'taxonomy' => 'click_source_link_group', 'operator' => 'NOT EXISTS' ] ];
	// Ancestor sync also stores the link on every parent. List it only in the
	// subgroup, not again in those parents.
	if ( $term_id ) {
		$descendants = click_source_link_group_descendant_ids( $term_id );
		if ( $descendants ) {
			$tax_query[] = [
				'taxonomy'         => 'click_source_link_group',
				'field'            => 'term_id',
				'terms'            => $descendants,
				'operator'         => 'NOT IN',
				'include_children' => false,
			];
		}
	}
	$query = new WP_Query( [
		'post_type'      => 'click_source_link',
		'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
		'posts_per_page' => 100,
		'paged'          => $page,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'perm'           => 'readable',
		'tax_query'      => $tax_query,
	] );
	$items = [];
	foreach ( $query->posts as $link ) {
		if ( ! current_user_can( 'edit_post', $link->ID ) ) {
			continue;
		}
		$parts = array_filter( [
			(string) get_post_meta( $link->ID, '_click_source_ch', true ),
			(string) get_post_meta( $link->ID, '_click_source_cmp', true ),
			(string) get_post_meta( $link->ID, '_click_source_md', true ),
			(string) get_post_meta( $link->ID, '_click_source_cr', true ),
		] );
		$items[] = [
			'id'       => (int) $link->ID,
			'title'    => get_the_title( $link ) ?: '(untitled)',
			'status'   => $link->post_status,
			'stub'     => $link->post_name,
			'path'     => implode( ' / ', $parts ),
			'url'      => home_url( '/go/' . $link->post_name . '/' ),
			'edit_url' => get_edit_post_link( $link->ID, 'url' ),
		];
	}
	wp_send_json_success( [
		'items'       => $items,
		'page'        => $page,
		'total_pages' => (int) $query->max_num_pages,
	] );
} );

add_action( 'wp_ajax_click_source_assign_links_group', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_assign_links_group' );
	$term_id  = absint( $_POST['term_id'] ?? 0 );
	$post_ids = array_values( array_filter( array_unique( array_map( 'absint', (array) ( $_POST['post_ids'] ?? [] ) ) ) ) );
	if ( ! $term_id || ! term_exists( $term_id, 'click_source_link_group' ) ) {
		wp_send_json_error( 'Select a valid link group.' );
	}
	if ( ! $post_ids ) {
		wp_send_json_error( 'Select at least one link.' );
	}
	if ( count( $post_ids ) > 100 ) {
		wp_send_json_error( 'Assign at most 100 links at a time.' );
	}
	$assigned = 0;
	$failed   = 0;
	$assigned_ids = [];
	$failed_ids   = [];
	foreach ( $post_ids as $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'click_source_link' !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			$failed++;
			$failed_ids[] = $post_id;
			continue;
		}
		$result = click_source_link_group_set_terms( $post_id, [ $term_id ], true );
		if ( is_wp_error( $result ) ) {
			$failed++;
			$failed_ids[] = $post_id;
		} else {
			$assigned++;
			$assigned_ids[] = $post_id;
		}
	}
	wp_send_json_success( [
		'assigned' => $assigned,
		'failed' => $failed,
		'assigned_ids' => $assigned_ids,
		'failed_ids' => $failed_ids,
	] );
} );

add_action( 'wp_ajax_click_source_link_to_draft', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_link_to_draft' );
	$post_id = absint( $_POST['post_id'] ?? 0 );
	$post    = get_post( $post_id );
	if ( ! $post || 'click_source_link' !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_send_json_error( 'This link cannot be edited.' );
	}
	if ( 'draft' !== $post->post_status ) {
		$result = wp_update_post( [ 'ID' => $post_id, 'post_status' => 'draft' ], true );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
	}
	wp_send_json_success( [ 'post_id' => $post_id, 'status' => 'draft' ] );
} );

/**
 * 5) /go/<slug>/ — count the click (lifetime + per-day log), record the touch
 *    on the store domain, then redirect to the destination with the link's
 *    params (campaign falls back to the stub).
 */
function click_source_strip_home_path( $path ) {
	$path      = trim( (string) $path, '/' );
	$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
		return substr( $path, strlen( $home_path ) + 1 );
	}
	if ( $home_path && $path === $home_path ) {
		return '';
	}
	return $path;
}

function click_source_go_slug_from_request() {
	if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof WP_Query ) {
		$slug = sanitize_title( (string) get_query_var( 'click_source_go' ) );
		if ( $slug ) {
			return $slug;
		}
	}
	$path = click_source_strip_home_path( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) );
	if ( 'go' !== $path && 0 !== strpos( $path, 'go/' ) ) {
		return '';
	}
	$rest = explode( '/', substr( $path, 3 ), 2 );
	return sanitize_title( $rest[0] ?? '' );
}

function click_source_go_link_by_slug( $slug ) {
	$slug = sanitize_title( (string) $slug );
	if ( ! $slug ) {
		return null;
	}
	if ( function_exists( 'post_type_exists' ) && post_type_exists( 'click_source_link' ) ) {
		$link = get_page_by_path( $slug, OBJECT, 'click_source_link' );
		return ( $link && 'publish' === $link->post_status ) ? $link : null;
	}
	global $wpdb;
	$id = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status = %s LIMIT 1",
		$slug,
		'click_source_link',
		'publish'
	) );
	if ( $id < 1 ) {
		return null;
	}
	$link = get_post( $id );
	return ( $link && 'publish' === $link->post_status ) ? $link : null;
}

function click_source_dest_targets_go( $dest ) {
	$parts     = wp_parse_url( (string) $dest );
	$dest_host = strtolower( (string) ( $parts['host'] ?? '' ) );
	$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$site_root = preg_replace( '/^www\./', '', $site_host );
	$dest_root = preg_replace( '/^www\./', '', $dest_host );
	if ( $dest_host && $site_root
		&& $dest_root !== $site_root
		&& substr( $dest_host, -strlen( '.' . $site_root ) ) !== '.' . $site_root ) {
		return false;
	}
	$path = click_source_strip_home_path( (string) ( $parts['path'] ?? '' ) );
	return 'go' === $path || 0 === strpos( $path, 'go/' );
}

function click_source_register_go_rewrite() {
	add_rewrite_tag( '%click_source_go%', '([^/]+)' );
	add_rewrite_rule( '^go/([^/]+)/?$', 'index.php?click_source_go=$matches[1]', 'top' );
}

function click_source_activate_go_rewrite() {
	click_source_register_go_rewrite();
	flush_rewrite_rules( false );
	update_option( 'click_source_go_rewrite_version', CLICK_SOURCE_GO_REWRITE_VERSION );
}

add_action( 'init', function () {
	click_source_register_go_rewrite();
	if ( CLICK_SOURCE_GO_REWRITE_VERSION !== get_option( 'click_source_go_rewrite_version' ) ) {
		$lock = click_source_agg_lock( 'rewrite_flush', 0, 30 );
		if ( $lock ) {
			try {
				if ( CLICK_SOURCE_GO_REWRITE_VERSION !== get_option( 'click_source_go_rewrite_version' ) ) {
					flush_rewrite_rules( false );
					update_option( 'click_source_go_rewrite_version', CLICK_SOURCE_GO_REWRITE_VERSION );
				}
			} finally {
				click_source_agg_unlock( $lock );
			}
		}
	}
}, 1 );

add_filter( 'query_vars', function ( $vars ) {
	$vars[] = 'click_source_go';
	return $vars;
} );

add_action( 'parse_query', function ( $query ) {
	if ( $query instanceof WP_Query && $query->is_main_query() && ! is_admin() && $query->get( 'click_source_go' ) ) {
		$query->is_404     = false;
		$query->is_home    = false;
		$query->is_page    = false;
		$query->is_archive = false;
	}
} );

function click_source_click_log_trim( $log ) {
	$log    = is_array( $log ) ? $log : [];
	$cutoff = ( new DateTimeImmutable( 'today', wp_timezone() ) )
		->modify( '-' . ( CLICK_SOURCE_CLICK_LOG_RETENTION_DAYS - 1 ) . ' days' )
		->format( 'Y-m-d' );
	foreach ( array_keys( $log ) as $day ) {
		if ( ! is_string( $day ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || $day < $cutoff ) {
			unset( $log[ $day ] );
		}
	}
	ksort( $log );
	return count( $log ) > CLICK_SOURCE_CLICK_LOG_RETENTION_DAYS
		? array_slice( $log, -CLICK_SOURCE_CLICK_LOG_RETENTION_DAYS, null, true )
		: $log;
}

function click_source_increment_post_meta_counter( $post_id, $meta_key ) {
	global $wpdb;
	$post_id  = absint( $post_id );
	$meta_key = (string) $meta_key;
	if ( ! $post_id || '' === $meta_key ) {
		return;
	}
	$updated = $wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s LIMIT 1",
		$post_id,
		$meta_key
	) );
	if ( $updated ) {
		wp_cache_delete( $post_id, 'post_meta' );
		return;
	}
	$init_lock = click_source_agg_lock( 'meta_init_' . $post_id . '_' . md5( $meta_key ), 1, 5 );
	try {
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s LIMIT 1",
			$post_id,
			$meta_key
		) );
		if ( ! $updated && ! add_post_meta( $post_id, $meta_key, 1, true ) ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s LIMIT 1",
				$post_id,
				$meta_key
			) );
		}
	} finally {
		if ( $init_lock ) {
			click_source_agg_unlock( $init_lock );
		}
	}
	wp_cache_delete( $post_id, 'post_meta' );
}

function click_source_increment_lifetime_clicks( $post_id ) {
	click_source_increment_post_meta_counter( $post_id, '_click_source_clicks' );
}

function click_source_take_missed_clicks( $post_id ) {
	global $wpdb;
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return 0;
	}
	$n = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
		$post_id,
		'_click_source_clicks_missed'
	) );
	if ( $n < 1 ) {
		return 0;
	}
	$updated = $wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->postmeta} SET meta_value = meta_value - %d WHERE post_id = %d AND meta_key = %s AND meta_value >= %d LIMIT 1",
		$n,
		$post_id,
		'_click_source_clicks_missed',
		$n
	) );
	if ( ! $updated ) {
		return 0;
	}
	wp_cache_delete( $post_id, 'post_meta' );
	return $n;
}

function click_source_add_missed_clicks( $post_id, $count ) {
	global $wpdb;
	$post_id = absint( $post_id );
	$count   = (int) $count;
	if ( ! $post_id || $count < 1 ) {
		return;
	}
	$updated = $wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + %d WHERE post_id = %d AND meta_key = %s LIMIT 1",
		$count,
		$post_id,
		'_click_source_clicks_missed'
	) );
	if ( $updated ) {
		wp_cache_delete( $post_id, 'post_meta' );
		return;
	}
	$init_lock = click_source_agg_lock( 'meta_init_' . $post_id . '_' . md5( '_click_source_clicks_missed' ), 1, 5 );
	try {
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + %d WHERE post_id = %d AND meta_key = %s LIMIT 1",
			$count,
			$post_id,
			'_click_source_clicks_missed'
		) );
		if ( ! $updated && ! add_post_meta( $post_id, '_click_source_clicks_missed', $count, true ) ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + %d WHERE post_id = %d AND meta_key = %s LIMIT 1",
				$count,
				$post_id,
				'_click_source_clicks_missed'
			) );
		}
		wp_cache_delete( $post_id, 'post_meta' );
	} finally {
		if ( $init_lock ) {
			click_source_agg_unlock( $init_lock );
		}
	}
}

function click_source_flush_click_log( $post_id, $extra = 0 ) {
	$post_id = absint( $post_id );
	$add     = (int) $extra + click_source_take_missed_clicks( $post_id );
	if ( ! $post_id || $add < 1 ) {
		return;
	}
	if ( click_source_clicks_use_table() ) {
		if ( ! click_source_clicks_add( $post_id, $add ) ) {
			click_source_add_missed_clicks( $post_id, $add );
			click_source_schedule_click_drain( $post_id );
		}
		return;
	}
	$log = click_source_click_log_trim( get_post_meta( $post_id, '_click_source_clicks_log', true ) );
	$day = wp_date( 'Y-m-d', null, wp_timezone() );
	$log[ $day ] = (int) ( $log[ $day ] ?? 0 ) + $add;
	update_post_meta( $post_id, '_click_source_clicks_log', $log );
}

function click_source_edge_private_enabled() {
	return '1' === (string) get_option( 'click_source_edge_private_runner', '0' );
}

function click_source_edge_private_context() {
	return defined( 'WP_CLI' ) && WP_CLI && ! empty( $GLOBALS['click_source_edge_private_context'] );
}

function click_source_edge_private_hook( $hook ) {
	return in_array( $hook, array( 'click_source_edge_process_outbox', 'click_source_edge_import_clicks', 'click_source_edge_reconcile_links' ), true );
}

function click_source_edge_private_fingerprint() {
	$config = click_source_edge_config();
	return hash( 'sha256', $config['endpoint'] . '|' . $config['store'] . '|' . $config['secret'] );
}

/** Private periodic sync only: no Action Scheduler claims or order callbacks. */
function click_source_edge_private_tick() {
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! click_source_edge_private_enabled() || ! click_source_edge_sync_enabled()
		|| '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return new WP_Error( 'click_source_private_unavailable', 'Private sync is not ready.' );
	}
	$lock = click_source_agg_lock( 'edge_private_runner', 0, 120 );
	if ( ! $lock ) {
		return new WP_Error( 'click_source_private_busy', 'Another private sync runner holds the lock.' );
	}
	$jobs = array();
	$GLOBALS['click_source_edge_private_context'] = true;
	$GLOBALS['click_source_edge_private_deadline'] = microtime( true ) + 20;
	try {
		$now = time();
		$attempt = (int) get_option( 'click_source_edge_private_import_attempt', 0 );
		if ( $attempt > $now + 60 || $now - $attempt >= 300 ) {
			update_option( 'click_source_edge_private_import_attempt', $now, false );
			if ( (int) get_option( 'click_source_edge_private_import_attempt', 0 ) !== $now ) {
				throw new RuntimeException( 'Could not persist private import cadence.' );
			}
			click_source_edge_import_clicks();
			$jobs[] = 'clicks';
		}
		if ( microtime( true ) < $GLOBALS['click_source_edge_private_deadline'] ) {
			$state = (array) get_option( 'click_source_edge_private_reconcile', array() );
			if ( ( $state['fingerprint'] ?? '' ) !== click_source_edge_private_fingerprint() ) {
				$state = array( 'cursor' => 0, 'due' => 0 );
			}
			if ( (int) ( $state['due'] ?? 0 ) <= $now ) {
				click_source_edge_reconcile_links( absint( $state['cursor'] ?? 0 ) );
				$jobs[] = 'reconcile';
			}
		}
		if ( microtime( true ) < $GLOBALS['click_source_edge_private_deadline'] ) {
			click_source_edge_process_outbox();
			$jobs[] = 'outbox';
		}
		return $jobs;
	} finally {
		unset( $GLOBALS['click_source_edge_private_context'], $GLOBALS['click_source_edge_private_deadline'] );
		click_source_agg_unlock( $lock );
	}
}

function click_source_schedule_single( $hook, $args, $delay, $force = false ) {
	$hook  = (string) $hook;
	$args  = array_values( (array) $args );
	$delay = max( 1, (int) $delay );
	if ( click_source_edge_private_hook( $hook ) && click_source_edge_private_enabled() ) {
		// Outbox rows preserve link updates/retries; imports are periodic.
		// Only the private runner may advance the reconciliation cursor.
		if ( 'click_source_edge_reconcile_links' === $hook && click_source_edge_private_context() ) {
			$state = array( 'cursor' => absint( $args[0] ?? 0 ), 'due' => time() + $delay, 'fingerprint' => click_source_edge_private_fingerprint() );
			update_option( 'click_source_edge_private_reconcile', $state, false );
			if ( get_option( 'click_source_edge_private_reconcile' ) !== $state ) {
				throw new RuntimeException( 'Could not persist private reconciliation cursor.' );
			}
		}
		return true;
	}
	if ( ! $force && function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook, $args, CLICK_SOURCE_AS_GROUP ) ) {
		return false;
	}
	if ( ! $force && ! function_exists( 'as_has_scheduled_action' ) && wp_next_scheduled( $hook, $args ) ) {
		return false;
	}
	if ( function_exists( 'as_schedule_single_action' ) ) {
		$action_id = as_schedule_single_action( time() + $delay, $hook, $args, CLICK_SOURCE_AS_GROUP );
		if ( is_numeric( $action_id ) && (int) $action_id > 0 ) {
			return true;
		}
	}
	if ( $force || ! wp_next_scheduled( $hook, $args ) ) {
		$scheduled = wp_schedule_single_event( time() + $delay, $hook, $args );
		return ! is_wp_error( $scheduled ) && false !== $scheduled;
	}
	return false;
}

function click_source_schedule_click_drain( $post_id, $force = false ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return;
	}
	$key      = 'click_source_click_drain_' . $post_id;
	$attempts = (int) get_transient( $key );
	if ( $attempts >= CLICK_SOURCE_CLICK_DRAIN_MAX ) {
		return;
	}
	if ( click_source_schedule_single( 'click_source_drain_click_misses', [ $post_id ], 15, $force ) ) {
		set_transient( $key, $attempts + 1, HOUR_IN_SECONDS );
	}
}

function click_source_drain_click_misses( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return;
	}
	if ( click_source_clicks_use_table() ) {
		click_source_flush_click_log( $post_id, 0 );
		if ( (int) get_post_meta( $post_id, '_click_source_clicks_missed', true ) > 0 ) {
			click_source_schedule_click_drain( $post_id, true );
		}
		return;
	}
	$lock = click_source_agg_lock( 'click_' . $post_id, 5, 15 );
	if ( ! $lock ) {
		click_source_schedule_click_drain( $post_id, true );
		return;
	}
	try {
		click_source_flush_click_log( $post_id, 0 );
		if ( (int) get_post_meta( $post_id, '_click_source_clicks_missed', true ) > 0 ) {
			click_source_schedule_click_drain( $post_id, true );
		}
	} finally {
		click_source_agg_unlock( $lock );
	}
}

add_action( 'click_source_drain_click_misses', 'click_source_drain_click_misses' );

/**
 * Sign and send a control-plane request to the standalone redirect service.
 */
function click_source_edge_request( $method, $path, $body = '' ) {
	$config = click_source_edge_config();
	if ( ! $config['valid'] || ! $config['sync_requested'] ) {
		return new WP_Error( 'click_source_edge_not_configured', 'Redirect service sync is not configured.' );
	}
	$method = strtoupper( (string) $method );
	$path   = '/' . ltrim( (string) $path, '/' );
	$body   = (string) $body;
	$url    = $config['endpoint'] . $path;
	$parts  = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
		return new WP_Error( 'click_source_edge_bad_url', 'Redirect service endpoint is invalid.' );
	}
	$path_and_query = (string) $parts['path'];
	if ( isset( $parts['query'] ) && '' !== (string) $parts['query'] ) {
		$path_and_query .= '?' . $parts['query'];
	}
	$timestamp = (string) time();
	$canonical = $timestamp . "\n" . $method . "\n" . $path_and_query . "\n" . hash( 'sha256', $body );
	$signature = hash_hmac( 'sha256', $canonical, $config['secret'] );
	$args = array(
		'method'              => $method,
		'timeout'             => click_source_edge_private_context() ? 2 : 8,
		'redirection'         => 0,
		'limit_response_size' => 2 * MB_IN_BYTES,
		'headers'             => array(
			'accept'         => 'application/json',
			'content-type'   => 'application/json',
			'x-cs-timestamp' => $timestamp,
			'x-cs-signature' => $signature,
		),
		'user-agent'          => 'Click-Source/2.0.4',
	);
	if ( '' !== $body ) {
		$args['body'] = $body;
	}
	return wp_remote_request( $url, $args );
}

function click_source_edge_response_error( $response ) {
	if ( is_wp_error( $response ) ) {
		return $response->get_error_message();
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$error  = is_array( $body ) && isset( $body['error'] ) ? sanitize_text_field( (string) $body['error'] ) : '';
	return 'HTTP ' . $status . ( $error ? ': ' . $error : '' );
}

function click_source_edge_link_payload( $post, $slug, $status = '' ) {
	if ( ! $post instanceof WP_Post || 'click_source_link' !== $post->post_type ) {
		return new WP_Error( 'click_source_edge_bad_link', 'Link was not found.' );
	}
	$slug = sanitize_title( (string) $slug );
	if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) || strlen( $slug ) > 100 ) {
		return new WP_Error( 'click_source_edge_bad_slug', 'The tracking-link stub must contain only letters, numbers and hyphens and be no longer than 100 characters.' );
	}
	$status = $status ? (string) $status : ( 'publish' === $post->post_status ? 'active' : 'disabled' );
	$dest   = trim( (string) get_post_meta( $post->ID, '_click_source_dest', true ) );
	if ( ! $dest || click_source_dest_targets_go( $dest ) ) {
		$dest = home_url( '/shop/' );
	}
	$modified = ( $status === 'disabled' && $slug !== $post->post_name ) ? '' : (string) $post->post_modified_gmt;
	$modified_ts = $modified && '0000-00-00 00:00:00' !== $modified ? strtotime( $modified . ' UTC' ) : time();
	$data = array(
		'linkId'     => (int) $post->ID,
		'status'     => 'active' === $status ? 'active' : 'disabled',
		'destination' => esc_url_raw( $dest ),
		'channel'    => (string) get_post_meta( $post->ID, '_click_source_ch', true ),
		'outreach'   => (string) get_post_meta( $post->ID, '_click_source_md', true ),
		'campaign'   => (string) get_post_meta( $post->ID, '_click_source_cmp', true ),
		'execution'  => (string) get_post_meta( $post->ID, '_click_source_cr', true ),
		'modifiedAt' => gmdate( 'c', $modified_ts ?: time() ),
	);
	$revision_basis  = $slug . '|' . wp_json_encode( $data );
	$data['revision'] = 'wp-' . (int) $post->ID . '-' . substr( hash( 'sha256', $revision_basis ), 0, 20 );
	return $data;
}

function click_source_edge_enqueue_payload( $slug, $payload ) {
	global $wpdb;
	$config = click_source_edge_config();
	if ( ! $config['valid'] || ! $config['sync_requested'] ) {
		return false;
	}
	if ( '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return false;
	}
	$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
	if ( false === $json ) {
		return false;
	}
	$now   = gmdate( 'Y-m-d H:i:s' );
	$table = click_source_table( 'edge_outbox' );
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$table} (store_id,slug,payload,attempts,available_at,last_error,updated_at)
		 VALUES (%s,%s,%s,0,%s,'',%s)
		 ON DUPLICATE KEY UPDATE payload=VALUES(payload),attempts=0,available_at=VALUES(available_at),last_error='',updated_at=VALUES(updated_at)",
		$config['store'],
		$slug,
		$json,
		$now,
		$now
	) );
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return false;
	}
	click_source_schedule_single( 'click_source_edge_process_outbox', array(), 5 );
	return true;
}

function click_source_edge_enqueue_link( $post_id, $slug = '', $status = '' ) {
	if ( ! click_source_edge_sync_enabled() ) {
		return false;
	}
	$post = get_post( absint( $post_id ) );
	if ( ! $post || 'click_source_link' !== $post->post_type ) {
		return false;
	}
	$slug    = $slug ? sanitize_title( $slug ) : (string) $post->post_name;
	$payload = click_source_edge_link_payload( $post, $slug, $status );
	if ( is_wp_error( $payload ) ) {
		update_post_meta( $post->ID, '_click_source_edge_sync_error', $payload->get_error_message() );
		return false;
	}
	return click_source_edge_enqueue_payload( $slug, $payload );
}

function click_source_edge_queue_saved_link( $post_id ) {
	if ( ! click_source_edge_sync_enabled() || wp_is_post_revision( $post_id ) ) {
		return;
	}
	$post = get_post( absint( $post_id ) );
	if ( ! $post || 'auto-draft' === $post->post_status || ! $post->post_name ) {
		return;
	}
	$last_slug = sanitize_title( (string) get_post_meta( $post_id, '_click_source_edge_last_slug', true ) );
	$old_ok    = ! $last_slug || $last_slug === $post->post_name || click_source_edge_enqueue_link( $post_id, $last_slug, 'disabled' );
	$current_ok = click_source_edge_enqueue_link( $post_id );
	if ( $old_ok && $current_ok ) {
		update_post_meta( $post_id, '_click_source_edge_last_slug', $post->post_name );
	}
}

function click_source_edge_disable_deleted_link( $post_id ) {
	if ( 'click_source_link' === get_post_type( $post_id ) ) {
		$post = get_post( $post_id );
		if ( $post && $post->post_name ) {
			click_source_edge_enqueue_link( $post_id, $post->post_name, 'disabled' );
		}
	}
}

add_action( 'save_post_click_source_link', 'click_source_edge_queue_saved_link', 200 );
add_action( 'before_delete_post', 'click_source_edge_disable_deleted_link', 5 );

function click_source_edge_process_outbox() {
	if ( click_source_edge_private_enabled() && ! click_source_edge_private_context() ) {
		return;
	}
	if ( ! click_source_edge_sync_enabled() || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return;
	}
	$lock = click_source_agg_lock( 'edge_outbox', 0, 120 );
	if ( ! $lock ) {
		click_source_schedule_single( 'click_source_edge_process_outbox', array(), 30 );
		return;
	}
	try {
		click_source_edge_process_outbox_batch();
	} finally {
		click_source_agg_unlock( $lock );
	}
}

function click_source_edge_process_outbox_batch() {
	global $wpdb;
	if ( ! click_source_edge_sync_enabled() || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return;
	}
	$config = click_source_edge_config();
	$table  = click_source_table( 'edge_outbox' );
	$now    = gmdate( 'Y-m-d H:i:s' );
	$rows   = $wpdb->get_results( $wpdb->prepare(
		"SELECT store_id,slug,payload,attempts FROM {$table} WHERE store_id=%s AND available_at<=%s ORDER BY available_at ASC LIMIT 10",
		$config['store'],
		$now
	) );
	if ( ! click_source_wpdb_ok() ) {
		return;
	}
	foreach ( (array) $rows as $row ) {
		if ( click_source_edge_private_context() && microtime( true ) >= $GLOBALS['click_source_edge_private_deadline'] ) {
			break; // Unsent rows remain durable for the next bounded timer tick.
		}
		$path = '/v1/stores/' . rawurlencode( $row->store_id ) . '/links/' . rawurlencode( $row->slug );
		$response = click_source_edge_request( 'PUT', $path, (string) $row->payload );
		$decoded  = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$success  = ! is_wp_error( $response )
			&& (int) wp_remote_retrieve_response_code( $response ) >= 200
			&& (int) wp_remote_retrieve_response_code( $response ) < 300
			&& is_array( $decoded )
			&& ! empty( $decoded['ok'] );
		if ( $success ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$table} WHERE store_id=%s AND slug=%s AND payload=%s",
				$row->store_id,
				$row->slug,
				$row->payload
			) );
			$payload = json_decode( (string) $row->payload, true );
			$link_id = is_array( $payload ) ? absint( $payload['linkId'] ?? 0 ) : 0;
			if ( $link_id && 'click_source_link' === get_post_type( $link_id ) ) {
				update_post_meta( $link_id, '_click_source_edge_synced_at', gmdate( 'c' ) );
				delete_post_meta( $link_id, '_click_source_edge_sync_error' );
			}
			continue;
		}
		$attempts = min( 20, (int) $row->attempts + 1 );
		$delay    = min( HOUR_IN_SECONDS, 30 * ( 2 ** min( 7, $attempts - 1 ) ) );
		$error    = click_source_text_substr( click_source_edge_response_error( $response ), 0, 1000 );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET attempts=%d,available_at=%s,last_error=%s,updated_at=%s WHERE store_id=%s AND slug=%s AND payload=%s",
			$attempts,
			gmdate( 'Y-m-d H:i:s', time() + $delay ),
			$error,
			$now,
			$row->store_id,
			$row->slug,
			$row->payload
		) );
		$payload = json_decode( (string) $row->payload, true );
		$link_id = is_array( $payload ) ? absint( $payload['linkId'] ?? 0 ) : 0;
		if ( $link_id && 'click_source_link' === get_post_type( $link_id ) ) {
			update_post_meta( $link_id, '_click_source_edge_sync_error', $error );
		}
	}
	$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(available_at) FROM {$table} WHERE store_id=%s", $config['store'] ) );
	if ( $next && click_source_wpdb_ok() ) {
		$delay = max( 5, min( HOUR_IN_SECONDS, strtotime( $next . ' UTC' ) - time() ) );
		click_source_schedule_single( 'click_source_edge_process_outbox', array(), $delay, true );
	}
}

add_action( 'click_source_edge_process_outbox', 'click_source_edge_process_outbox' );

function click_source_edge_reconcile_links( $cursor = 0 ) {
	if ( click_source_edge_private_enabled() && ! click_source_edge_private_context() ) {
		return;
	}
	global $wpdb;
	if ( ! click_source_edge_sync_enabled() ) {
		return;
	}
	$cursor = absint( $cursor );
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type='click_source_link' AND post_status NOT IN ('auto-draft','inherit') AND ID>%d ORDER BY ID ASC LIMIT 100",
		$cursor
	) );
	if ( ! click_source_wpdb_ok() ) {
		click_source_schedule_single( 'click_source_edge_reconcile_links', array( $cursor ), 300, true );
		return;
	}
	foreach ( (array) $ids as $post_id ) {
		click_source_edge_queue_saved_link( absint( $post_id ) );
	}
	if ( count( (array) $ids ) >= 100 ) {
		click_source_schedule_single( 'click_source_edge_reconcile_links', array( (int) end( $ids ) ), 10, true );
		return;
	}
	$config = click_source_edge_config();
	update_option( 'click_source_edge_config_fingerprint', hash( 'sha256', $config['endpoint'] . '|' . $config['store'] . '|' . $config['secret'] ), false );
	update_option( 'click_source_edge_links_reconciled_at', gmdate( 'c' ), false );
	click_source_schedule_single( 'click_source_edge_reconcile_links', array( 0 ), DAY_IN_SECONDS, true );
}

add_action( 'click_source_edge_reconcile_links', 'click_source_edge_reconcile_links' );

function click_source_edge_apply_click_snapshot( $store, $link_id, $day, $new_clicks ) {
	global $wpdb;
	$edge_table   = click_source_table( 'edge_clicks' );
	$clicks_table = click_source_table( 'clicks' );
	$old_clicks = $wpdb->get_var( $wpdb->prepare(
		"SELECT clicks FROM {$edge_table} WHERE store_id=%s AND link_id=%d AND day=%s FOR UPDATE",
		$store,
		$link_id,
		$day
	) );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	$old_clicks = null === $old_clicks ? 0 : (int) $old_clicks;
	$delta      = (int) $new_clicks - $old_clicks;
	if ( 0 === $delta ) {
		return true;
	}
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$edge_table} (store_id,link_id,day,clicks,updated_at) VALUES (%s,%d,%s,%d,%s)
		 ON DUPLICATE KEY UPDATE clicks=VALUES(clicks),updated_at=VALUES(updated_at)",
		$store,
		$link_id,
		$day,
		$new_clicks,
		gmdate( 'Y-m-d H:i:s' )
	) );
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return false;
	}
	$local = $wpdb->get_var( $wpdb->prepare(
		"SELECT clicks FROM {$clicks_table} WHERE link_id=%d AND day=%s FOR UPDATE",
		$link_id,
		$day
	) );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	$local  = null === $local ? 0 : (int) $local;
	$target = max( 0, $local + $delta );
	$result = $wpdb->query( $wpdb->prepare(
		"INSERT INTO {$clicks_table} (link_id,day,clicks) VALUES (%d,%s,%d) ON DUPLICATE KEY UPDATE clicks=VALUES(clicks)",
		$link_id,
		$day,
		$target
	) );
	if ( false === $result || ! click_source_wpdb_ok() ) {
		return false;
	}
	$meta = $wpdb->get_row( $wpdb->prepare(
		"SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_click_source_clicks' ORDER BY meta_id ASC LIMIT 1 FOR UPDATE",
		$link_id
	) );
	if ( ! click_source_wpdb_ok() ) {
		return false;
	}
	$lifetime = max( 0, (int) ( $meta ? $meta->meta_value : 0 ) + $delta );
	if ( $meta ) {
		$result = $wpdb->update( $wpdb->postmeta, array( 'meta_value' => (string) $lifetime ), array( 'meta_id' => (int) $meta->meta_id ), array( '%s' ), array( '%d' ) );
	} else {
		$result = $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $link_id, 'meta_key' => '_click_source_clicks', 'meta_value' => (string) $lifetime ), array( '%d', '%s', '%s' ) );
	}
	return false !== $result && click_source_wpdb_ok();
}

function click_source_edge_import_clicks() {
	if ( click_source_edge_private_enabled() && ! click_source_edge_private_context() ) {
		return;
	}
	global $wpdb;
	if ( ! click_source_edge_sync_enabled() || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return;
	}
	$config = click_source_edge_config();
	$to     = gmdate( 'Y-m-d' );
	$from   = gmdate( 'Y-m-d', time() - ( 7 * DAY_IN_SECONDS ) );
	$path   = '/v1/stores/' . rawurlencode( $config['store'] ) . '/clicks?from=' . rawurlencode( $from ) . '&to=' . rawurlencode( $to );
	$response = click_source_edge_request( 'GET', $path );
	$decoded  = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$valid = ! is_wp_error( $response )
		&& 200 === (int) wp_remote_retrieve_response_code( $response )
		&& is_array( $decoded )
		&& 1 === (int) ( $decoded['schemaVersion'] ?? 0 )
		&& $config['store'] === (string) ( $decoded['store'] ?? '' )
		&& isset( $decoded['snapshots'] )
		&& is_array( $decoded['snapshots'] );
	if ( ! $valid ) {
		update_option( 'click_source_edge_clicks_error', click_source_text_substr( click_source_edge_response_error( $response ), 0, 1000 ), false );
		click_source_schedule_single( 'click_source_edge_import_clicks', array(), 300, true );
		return;
	}
	$candidates = array();
	foreach ( $decoded['snapshots'] as $snapshot ) {
		$link_id = absint( is_array( $snapshot ) ? ( $snapshot['linkId'] ?? 0 ) : 0 );
		$day     = is_array( $snapshot ) ? (string) ( $snapshot['day'] ?? '' ) : '';
		$clicks  = is_array( $snapshot ) && isset( $snapshot['clicks'] ) && is_numeric( $snapshot['clicks'] ) ? (int) $snapshot['clicks'] : -1;
		if ( ! $link_id || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || $day < $from || $day > $to || $clicks < 0 ) {
			continue;
		}
		$candidates[ $link_id . '|' . $day ] = array( $link_id, $day, $clicks );
	}
	$valid_ids = array();
	$link_ids  = array_values( array_unique( array_map( static function ( $row ) {
		return (int) $row[0];
	}, $candidates ) ) );
	foreach ( array_chunk( $link_ids, 500 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$query = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='click_source_link' AND ID IN ({$placeholders})", $chunk );
		foreach ( (array) $wpdb->get_col( $query ) as $link_id ) {
			$valid_ids[ (int) $link_id ] = true;
		}
		if ( ! click_source_wpdb_ok() ) {
			update_option( 'click_source_edge_clicks_error', 'Could not validate edge click link IDs.', false );
			click_source_schedule_single( 'click_source_edge_import_clicks', array(), 300, true );
			return;
		}
	}
	$edge_table = click_source_table( 'edge_clicks' );
	$existing = $wpdb->get_results( $wpdb->prepare(
		"SELECT link_id,day,clicks FROM {$edge_table} WHERE store_id=%s AND day BETWEEN %s AND %s",
		$config['store'],
		$from,
		$to
	) );
	if ( ! click_source_wpdb_ok() ) {
		update_option( 'click_source_edge_clicks_error', 'Could not read previous edge click snapshots.', false );
		click_source_schedule_single( 'click_source_edge_import_clicks', array(), 300, true );
		return;
	}
	$previous = array();
	foreach ( (array) $existing as $row ) {
		$previous[ (int) $row->link_id . '|' . (string) $row->day ] = (int) $row->clicks;
	}
	$rows = array();
	foreach ( $candidates as $key => $row ) {
		if ( isset( $valid_ids[ $row[0] ] ) && ( ! isset( $previous[ $key ] ) || $previous[ $key ] !== $row[2] ) ) {
			$rows[] = $row;
		}
	}
	if ( ! $rows ) {
		update_option( 'click_source_edge_clicks_synced_at', gmdate( 'c' ), false );
		delete_option( 'click_source_edge_clicks_error' );
		click_source_schedule_single( 'click_source_edge_import_clicks', array(), 300, true );
		return;
	}
	$lock = click_source_agg_lock( 'edge_clicks_import', 2, 180 );
	if ( ! $lock ) {
		click_source_schedule_single( 'click_source_edge_import_clicks', array(), 60, true );
		return;
	}
	$ok       = true;
	$affected = array();
	try {
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			$ok = false;
		} else {
			foreach ( $rows as $row ) {
				if ( ! click_source_edge_apply_click_snapshot( $config['store'], $row[0], $row[1], $row[2] ) ) {
					$ok = false;
					break;
				}
				$affected[ $row[0] ] = true;
			}
			if ( $ok && false !== $wpdb->query( 'COMMIT' ) ) {
				update_option( 'click_source_edge_clicks_synced_at', gmdate( 'c' ), false );
				delete_option( 'click_source_edge_clicks_error' );
			} else {
				$wpdb->query( 'ROLLBACK' );
				$ok = false;
			}
		}
	} finally {
		foreach ( array_keys( $affected ) as $link_id ) {
			wp_cache_delete( $link_id, 'post_meta' );
		}
		click_source_agg_unlock( $lock );
	}
	if ( ! $ok ) {
		update_option( 'click_source_edge_clicks_error', 'Database transaction failed while importing edge click snapshots.', false );
	}
	click_source_schedule_single( 'click_source_edge_import_clicks', array(), 300, true );
}

add_action( 'click_source_edge_import_clicks', 'click_source_edge_import_clicks' );

function click_source_edge_bootstrap() {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! click_source_edge_sync_enabled() || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return;
	}
	$config      = click_source_edge_config();
	$fingerprint = hash( 'sha256', $config['endpoint'] . '|' . $config['store'] . '|' . $config['secret'] );
	if ( ! hash_equals( (string) get_option( 'click_source_edge_config_fingerprint', '' ), $fingerprint ) ) {
		click_source_schedule_single( 'click_source_edge_reconcile_links', array( 0 ), 5 );
	}
	click_source_schedule_single( 'click_source_edge_import_clicks', array(), 10 );
}

add_action( 'admin_init', 'click_source_edge_bootstrap', 20 );

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$config = click_source_edge_config();
	if ( ( $config['sync_requested'] || $config['redirects_requested'] ) && ! $config['valid'] ) {
		echo '<div class="notice notice-error"><p>' . esc_html( 'Click Source edge mode is requested but its endpoint, store, or secret is invalid. WordPress /go handling remains active.' ) . '</p></div>';
		return;
	}
	if ( $config['redirects_requested'] && ! $config['sync_requested'] ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( 'Click Source edge redirects require edge sync to be enabled first. WordPress /go handling remains active.' ) . '</p></div>';
		return;
	}
	if ( ! click_source_edge_sync_enabled() || '1' !== (string) get_option( 'click_source_schema_edge', '' ) ) {
		return;
	}
	global $wpdb;
	$table  = click_source_table( 'edge_outbox' );
	$failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE attempts>0" );
	$link_errors = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value<>''",
		'_click_source_edge_sync_error'
	) );
	if ( $failed > 0 || $link_errors > 0 ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( 'Click Source has %d edge update(s) waiting to retry and %d link(s) with a sync error. WordPress reporting remains available.', $failed, $link_errors ) ) . '</p></div>';
	}
} );

function click_source_should_count_click() {
	$ua = strtolower( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
	foreach ( [ 'bot', 'crawler', 'spider', 'preview', 'slurp', 'proofpoint', 'barracuda', 'mimecast', 'safelinks' ] as $needle ) {
		if ( false !== strpos( $ua, $needle ) ) {
			return false;
		}
	}
	$purpose = strtolower( implode( ' ', array_filter( [
		(string) ( $_SERVER['HTTP_PURPOSE'] ?? '' ),
		(string) ( $_SERVER['HTTP_X_PURPOSE'] ?? '' ),
		(string) ( $_SERVER['HTTP_SEC_PURPOSE'] ?? '' ),
	] ) ) );
	if ( $purpose && ( false !== strpos( $purpose, 'prefetch' ) || false !== strpos( $purpose, 'preview' ) ) ) {
		return false;
	}
	return true;
}

function click_source_record_click( $post_id ) {
	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return;
	}
	click_source_increment_lifetime_clicks( $post_id );
	if ( click_source_clicks_use_table() ) {
		if ( ! click_source_clicks_add( $post_id, 1 ) ) {
			click_source_increment_post_meta_counter( $post_id, '_click_source_clicks_missed' );
			click_source_schedule_click_drain( $post_id );
			return;
		}
		$missed = click_source_take_missed_clicks( $post_id );
		if ( $missed > 0 && ! click_source_clicks_add( $post_id, $missed ) ) {
			click_source_add_missed_clicks( $post_id, $missed );
			click_source_schedule_click_drain( $post_id );
		}
		return;
	}
	$click_lock = click_source_agg_lock( 'click_' . $post_id, 0 );
	if ( ! $click_lock ) {
		click_source_increment_post_meta_counter( $post_id, '_click_source_clicks_missed' );
		click_source_schedule_click_drain( $post_id );
		return;
	}
	try {
		click_source_flush_click_log( $post_id, 1 );
	} finally {
		click_source_agg_unlock( $click_lock );
	}
}

if ( ! click_source_edge_redirects_enabled() ) {
	add_action( 'template_redirect', 'click_source_handle_go_request' );
	add_action( 'plugins_loaded', 'click_source_maybe_handle_go_early', defined( 'PHP_INT_MIN' ) ? PHP_INT_MIN : -99999 );
}

function click_source_maybe_handle_go_early() {
	if ( ! function_exists( 'wp_safe_redirect' ) ) {
		return;
	}
	if ( is_admin() ) {
		return;
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return;
	}
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return;
	}
	click_source_handle_go_request();
}

/**
 * Parse the raw query string of a /go/ request into the parameters that may
 * ride along to the destination (2.0.8). Pure string work: no DB, no HTTP.
 *
 * Takes the raw string (from REQUEST_URI) rather than $_GET so that params a
 * web-server rewrite injects (e.g. nginx `?q=/go/slug/`) are never forwarded,
 * keys keep their exact spelling (PHP mangles `.`/`[]` in $_GET), and the
 * early plugins_loaded handler and the template_redirect fallback see the
 * same bytes regardless of wp_magic_quotes().
 *
 * Rules: key must match ^[A-Za-z0-9_.\-]{1,64}$ with no trailing newline (so
 * `gclid[]` and `ch%0A` are skipped), attribution keys in CLICK_SOURCE_GO_DROP_PARAMS
 * are skipped (case-insensitive, compared after folding `.`/space to `_` the
 * way PHP builds $_GET, so `click.source.go` is dropped like `click_source_go`),
 * values with control bytes or longer than CLICK_SOURCE_GO_FORWARD_MAX_VALUE_CHARS
 * are skipped rather than truncated (a cut click ID is useless), and the first
 * occurrence of a repeated key wins.
 *
 * @param string $query Raw query string, with or without the leading "?".
 * @return array<string,string> Decoded key => value, in request order.
 */
function click_source_go_forward_params( $query ) {
	if ( ! is_string( $query ) ) {
		return [];
	}
	$query = ltrim( $query, '?' );
	if ( '' === $query ) {
		return [];
	}
	$drop = array_map( 'strtolower', CLICK_SOURCE_GO_DROP_PARAMS );
	$out  = [];
	foreach ( explode( '&', $query ) as $pair ) {
		if ( '' === $pair ) {
			continue;
		}
		$eq    = strpos( $pair, '=' );
		$key   = urldecode( false === $eq ? $pair : substr( $pair, 0, $eq ) );
		$value = false === $eq ? '' : urldecode( substr( $pair, $eq + 1 ) );
		// /D: "$" must not match before a trailing "\n". Without it "ch\n" passes,
		// misses the drop list, and wp_sanitize_redirect() strips the %0A so the
		// landing page sees a plain "ch=" that overrides the link's own value.
		if ( ! preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/D', $key ) ) {
			continue;
		}
		// Compare the key the way PHP will spell it in $_GET on the landing page
		// ("." and " " fold to "_"): "click.source.go" would otherwise be forwarded,
		// arrive as the public click_source_go query var, re-trigger the /go/ handler
		// and loop, counting a click per hop.
		$folded = strtolower( strtr( $key, '. ', '__' ) );
		if ( isset( $out[ $key ] ) || in_array( $folded, $drop, true ) ) {
			continue;
		}
		if ( strlen( $value ) > CLICK_SOURCE_GO_FORWARD_MAX_VALUE_CHARS || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			continue;
		}
		$out[ $key ] = $value;
	}
	return $out;
}

/**
 * Build the final /go/ Location URL (2.0.8).
 *
 * Precedence: the link's own ch/md/cmp/cr always win (same add_query_arg call
 * as every release before 2.0.8, so a request with no query string produces a
 * byte-identical URL); parameters already present on the destination are kept
 * and never replaced; filtered incoming parameters are appended only when
 * their key is not already set. At most CLICK_SOURCE_GO_FORWARD_MAX_PARAMS are
 * appended and the appended text is capped at
 * CLICK_SOURCE_GO_FORWARD_MAX_TOTAL_CHARS; anything past either limit is dropped.
 * Keys and values are rawurlencoded, so nothing forwarded can alter the host
 * or path; wp_safe_redirect still validates the destination host.
 *
 * @param string $dest      Destination URL (already looped/validated by the handler).
 * @param array  $link_args Link's own attribution args (ch/md/cmp/cr).
 * @param string $query     Raw incoming query string.
 * @return string
 */
function click_source_go_redirect_url( $dest, $link_args, $query = '' ) {
	$url     = add_query_arg( (array) $link_args, (string) $dest );
	$forward = click_source_go_forward_params( $query );
	if ( ! $forward ) {
		return $url;
	}
	$fragment = '';
	$hash     = strpos( $url, '#' );
	if ( false !== $hash ) {
		$fragment = substr( $url, $hash );
		$url      = substr( $url, 0, $hash );
	}
	$existing = [];
	$current  = (string) wp_parse_url( $url, PHP_URL_QUERY );
	if ( '' !== $current ) {
		wp_parse_str( $current, $existing );
	}
	$pairs = [];
	$total = 0;
	foreach ( $forward as $key => $value ) {
		$key = (string) $key;
		// parse_str() folds "." and " " in keys to "_"; compare the same way so an
		// incoming key can never shadow a destination/link param on the landing page.
		if ( isset( $existing[ strtr( $key, '. ', '__' ) ] ) ) {
			continue;
		}
		$pair = rawurlencode( $key ) . '=' . rawurlencode( $value );
		if ( count( $pairs ) >= CLICK_SOURCE_GO_FORWARD_MAX_PARAMS || $total + strlen( $pair ) + 1 > CLICK_SOURCE_GO_FORWARD_MAX_TOTAL_CHARS ) {
			break;
		}
		$pairs[] = $pair;
		$total  += strlen( $pair ) + 1;
	}
	if ( ! $pairs ) {
		return $url . $fragment;
	}
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . implode( '&', $pairs ) . $fragment;
}

function click_source_handle_go_request() {
	if ( ! empty( $GLOBALS['click_source_go_handled'] ) ) {
		return;
	}
	$slug = click_source_go_slug_from_request();
	if ( ! $slug ) {
		return;
	}
	$GLOBALS['click_source_go_handled'] = true;
	$link = click_source_go_link_by_slug( $slug );
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	if ( function_exists( 'nocache_headers' ) ) {
		nocache_headers();
	}
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	if ( ! $link ) {
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
	if ( click_source_should_count_click() ) {
		click_source_record_click( $link->ID );
	}

	$dest = get_post_meta( $link->ID, '_click_source_dest', true ) ?: home_url( '/shop/' );
	if ( click_source_dest_targets_go( $dest ) ) {
		$dest = home_url( '/shop/' );
	}
	$args = array_filter( [
		'ch'  => get_post_meta( $link->ID, '_click_source_ch', true ),
		'md'  => get_post_meta( $link->ID, '_click_source_md', true ),
		'cmp' => ( (string) get_post_meta( $link->ID, '_click_source_cmp', true ) ) ?: $slug,
		'cr'  => get_post_meta( $link->ID, '_click_source_cr', true ),
	] );
	// Set the attribution cookie right now, while we're on the store domain.
	// The visitor can wander an off-site/subdomain funnel and come back through
	// any plain link — the cookie is already waiting for checkout.
	click_source_attrib_record_touch( array_merge( $args, [ 'lk' => $slug ] ) );
	$GLOBALS['click_source_in_go_redirect'] = true;
	// 2.0.8: carry the visitor's own query params (gclid, gbraid, wbraid, fbclid…)
	// on to the destination so ad platforms can match the conversion. Attribution
	// keys are never forwarded; the link stays the only source of ch/md/cmp/cr.
	$incoming = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY );
	wp_safe_redirect( click_source_go_redirect_url( $dest, $args, $incoming ), 302 );
	exit;
}

/**
 * Let /go/ destinations point at subdomains of this site's own root domain
 * (e.g. a funnel on offers.example.com when the store is example.com).
 * wp_safe_redirect blocks all other hosts, which stays intact for anything
 * that isn't ours.
 */
add_filter( 'allowed_redirect_hosts', function ( $hosts, $dest_host ) {
	$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$root = preg_replace( '/^www\./', '', $site );
	if ( $dest_host && $root
		&& ( $dest_host === $root || substr( $dest_host, -strlen( '.' . $root ) ) === '.' . $root ) ) {
		$hosts[] = $dest_host;
	}
	if ( ! empty( $GLOBALS['click_source_in_go_redirect'] ) ) {
		$extra = (array) apply_filters(
			'click_source_extra_go_hosts',
			(array) get_option( 'click_source_extra_go_hosts', [] )
		);
		$dest_lc = strtolower( (string) $dest_host );
		foreach ( $extra as $host ) {
			$host = strtolower( trim( (string) $host ) );
			if ( $host && $host === $dest_lc ) {
				$hosts[] = $dest_host;
				break;
			}
		}
	}
	return $hosts;
}, 10, 2 );

/**
 * 6a) Live-updating daily aggregates. Each counted order (Processing/Completed)
 * is added to a small per-day option row the moment its status changes, and
 * subtracted if it later leaves those statuses (cancel/refund). The report
 * reads these day rows instead of loading every order, so it opens fast and is
 * always current. "Rebuild data" on the report backfills a range from history.
 */
function click_source_attrib_day( $timestamp ) {
	return wp_date( 'Y-m-d', (int) $timestamp, wp_timezone() );
}

/**
 * Report AJAX posts Y-m-d strings; collectors pass Unix timestamps.
 * (int) "2026-08-01" is 2026, which wp_date treats as 1970.
 */
function click_source_attrib_sql_day( $value ) {
	$value = (string) $value;
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
		return $value;
	}
	return click_source_attrib_day( $value );
}

function click_source_attrib_days( $from, $to ) {
	$tz      = wp_timezone();
	$current = ( new DateTimeImmutable( '@' . (int) $from ) )->setTimezone( $tz )->setTime( 0, 0 );
	$last    = ( new DateTimeImmutable( '@' . (int) $to ) )->setTimezone( $tz )->setTime( 0, 0 );
	$days    = [];
	while ( $current <= $last ) {
		$days[]  = $current->format( 'Y-m-d' );
		$current = $current->modify( '+1 day' );
	}
	return $days;
}

function click_source_attrib_day_bounds( $day ) {
	static $cache = [];
	$day = (string) $day;
	if ( isset( $cache[ $day ] ) ) {
		return $cache[ $day ];
	}
	$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
	$errors = DateTimeImmutable::getLastErrors();
	if ( ! $start || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) || $start->format( 'Y-m-d' ) !== $day ) {
		return $cache[ $day ] = [ 0, 0 ];
	}
	return $cache[ $day ] = [ $start->getTimestamp(), $start->modify( '+1 day' )->getTimestamp() - 1 ];
}

function click_source_agg_empty_day( $generation = '' ) {
	return [
		'generation' => $generation ?: wp_generate_password( 20, false, false ),
		'tracked'   => [ 'orders' => 0, 'revenue' => 0.0 ],
		'untracked' => [ 'orders' => 0, 'revenue' => 0.0 ],
		'combos'    => [],
	];
}

function click_source_agg_generation( $agg ) {
	return (string) ( $agg['generation'] ?? 'legacy' );
}

function click_source_agg_combo_key( $parts ) {
	return 'j:' . base64_encode( wp_json_encode( array_values( $parts ) ) );
}

function click_source_agg_combo_parts( $key ) {
	static $cache = [];
	$key = (string) $key;
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	if ( count( $cache ) >= CLICK_SOURCE_COMBO_PARTS_CACHE ) {
		$cache = [];
	}
	if ( 0 === strpos( $key, 'j:' ) ) {
		$parts = json_decode( base64_decode( substr( $key, 2 ), true ), true );
		if ( is_array( $parts ) ) {
			return $cache[ $key ] = array_pad( array_map( 'strval', $parts ), 5, '' );
		}
	}
	return $cache[ $key ] = array_pad( explode( '|', $key ), 5, '' );
}

/**
 * Atomic, cross-request mutex. Prefers MySQL GET_LOCK; falls back to an
 * options-table lock whose payload uses integer expiry and token-matched delete
 * so float serialization cannot leak the mutex.
 */
function click_source_db_supports_get_lock() {
	static $supported = null;
	if ( null !== $supported ) {
		return $supported;
	}
	$cached = get_option( 'click_source_get_lock_supported', '' );
	if ( '1' === $cached || '0' === $cached ) {
		return $supported = ( '1' === $cached );
	}
	global $wpdb;
	$wpdb->hide_errors();
	$probe_name = click_source_lock_key( 'lock_probe' );
	$probe      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $probe_name ) );
	$error      = (string) $wpdb->last_error;
	if ( '1' === (string) $probe ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $probe_name ) );
	}
	$wpdb->show_errors();
	$supported = ( '' === $error && null !== $probe );
	update_option( 'click_source_get_lock_supported', $supported ? '1' : '0' );
	return $supported;
}

function click_source_lock_key( $day ) {
	global $wpdb;
	$scope = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . (string) $wpdb->prefix . '|' . home_url();
	return 'click_source_' . md5( $scope . '|' . (string) $day );
}

function click_source_agg_lock( $day, $wait_seconds = 3, $lease_seconds = 15 ) {
	global $wpdb;
	$wait_seconds  = max( 0, (int) $wait_seconds );
	$lease_seconds = max( 1, (int) $lease_seconds );
	if ( click_source_db_supports_get_lock() ) {
		$key = click_source_lock_key( $day );
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, $wait_seconds ) );
		if ( '1' === (string) $got ) {
			return [ 'get_lock', $key ];
		}
		return false;
	}
	$name     = 'click_source_agg_lock_' . sanitize_key( $day );
	$token    = wp_generate_uuid4();
	$deadline = microtime( true ) + $wait_seconds;
	do {
		$value = [ 'token' => $token, 'expires' => time() + $lease_seconds ];
		if ( add_option( $name, $value, '', false ) ) {
			return [ $name, $token ];
		}
		$current = get_option( $name );
		if ( is_array( $current ) && (int) ( $current['expires'] ?? 0 ) < time() ) {
			$expired_token = (string) ( $current['token'] ?? '' );
			if ( $expired_token ) {
				$wpdb->query( $wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
					$name,
					'%' . $wpdb->esc_like( $expired_token ) . '%'
				) );
				wp_cache_delete( $name, 'options' );
			}
		}
		if ( $wait_seconds <= 0 ) {
			break;
		}
		usleep( 50000 );
	} while ( microtime( true ) < $deadline );
	return false;
}

function click_source_agg_unlock( $lock ) {
	global $wpdb;
	if ( ! is_array( $lock ) || count( $lock ) < 2 ) {
		return;
	}
	if ( 'get_lock' === $lock[0] ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock[1] ) );
		return;
	}
	list( $name, $token ) = $lock;
	$token = (string) $token;
	if ( ! $name || ! $token ) {
		return;
	}
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
		$name,
		'%' . $wpdb->esc_like( $token ) . '%'
	) );
	wp_cache_delete( $name, 'options' );
}

function click_source_agg_order_snapshot( $order ) {
	$created = $order->get_date_created();
	if ( ! $created ) {
		return [];
	}
	$created->setTimezone( wp_timezone() );
	$day   = $created->date( 'Y-m-d' );
	$parts = [
		(string) $order->get_meta( '_click_source_last_channel' ),
		(string) $order->get_meta( '_click_source_last_medium' ),
		(string) $order->get_meta( '_click_source_last_campaign' ),
		(string) $order->get_meta( '_click_source_last_creative' ),
		(string) $order->get_meta( '_click_source_last_link' ),
	];
	$tracked = '' !== implode( '', $parts );
	return [
		'day'     => $day,
		'key'     => click_source_agg_combo_key( $parts ),
		'tracked' => $tracked,
		'total'   => (float) $order->get_total(),
	];
}

function click_source_agg_sync_sig( $counted, $snapshot ) {
	$snapshot = is_array( $snapshot ) ? array_diff_key( $snapshot, [ 'generation' => 1 ] ) : [];
	return md5( (string) wp_json_encode( [ (bool) $counted, $snapshot ] ) );
}

function click_source_agg_snapshots_equal( $left, $right ) {
	if ( ! is_array( $left ) || ! is_array( $right ) ) {
		return false;
	}
	return (string) ( $left['day'] ?? '' ) === (string) ( $right['day'] ?? '' )
		&& (string) ( $left['key'] ?? '' ) === (string) ( $right['key'] ?? '' )
		&& (bool) ( $left['tracked'] ?? false ) === (bool) ( $right['tracked'] ?? false )
		&& abs( (float) ( $left['total'] ?? 0 ) - (float) ( $right['total'] ?? 0 ) ) < 0.00001;
}

function click_source_agg_contribute( &$agg, $snapshot, $sign ) {
	$bucket                    = ! empty( $snapshot['tracked'] ) ? 'tracked' : 'untracked';
	$agg[ $bucket ]['orders']  = max( 0, (int) $agg[ $bucket ]['orders'] + $sign );
	$agg[ $bucket ]['revenue'] = max( 0.0, (float) $agg[ $bucket ]['revenue'] + $sign * (float) $snapshot['total'] );
	if ( ! empty( $snapshot['tracked'] ) ) {
		$key      = (string) $snapshot['key'];
		$overflow = click_source_agg_combo_key( [ '(overflow)', '', '', '', '' ] );
		if ( $sign > 0
			&& ! isset( $agg['combos'][ $key ] )
			&& count( $agg['combos'] ) >= CLICK_SOURCE_MAX_COMBOS_PER_DAY ) {
			$key = $overflow;
		} elseif ( $sign < 0 && ! isset( $agg['combos'][ $key ] ) && isset( $agg['combos'][ $overflow ] ) ) {
			$key = $overflow;
		}
		$c            = $agg['combos'][ $key ] ?? [ 'orders' => 0, 'revenue' => 0.0 ];
		$c['orders']  = max( 0, (int) $c['orders'] + $sign );
		$c['revenue'] = max( 0.0, (float) $c['revenue'] + $sign * (float) $snapshot['total'] );
		if ( $c['orders'] > 0 ) {
			$agg['combos'][ $key ] = $c;
		} else {
			unset( $agg['combos'][ $key ] );
		}
	}
}

/**
 * True during the shopper's Place Order request (classic AJAX or Checkout Block).
 */
function click_source_is_customer_checkout_request() {
	$ajax = isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
	if ( 'checkout' === $ajax && wp_doing_ajax() ) {
		return true;
	}
	$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
	return false !== strpos( $uri, '/wc/store' ) && false !== strpos( $uri, 'checkout' );
}

function click_source_is_payment_callback_request() {
	if ( isset( $_GET['wc-api'] ) && '' !== (string) wp_unslash( $_GET['wc-api'] ) ) {
		return true;
	}
	$uri = strtolower( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
	return false !== strpos( $uri, '/wc-api/' ) || false !== strpos( $uri, 'wc-api=' );
}

function click_source_agg_should_defer() {
	return click_source_is_customer_checkout_request() || click_source_is_payment_callback_request();
}

function click_source_agg_sync_wait_seconds() {
	return click_source_agg_should_defer() ? 0 : 3;
}

function click_source_schedule_agg_retry( $order_id, $force = false ) {
	$order_id = absint( $order_id );
	if ( ! $order_id ) {
		return;
	}
	$key      = 'click_source_agg_retry_' . $order_id;
	$attempts = (int) get_transient( $key );
	if ( $attempts >= CLICK_SOURCE_AGG_RETRY_MAX ) {
		return;
	}
	$delay = ( 0 === $attempts ) ? 1 : min( 300, 30 * ( 1 << min( $attempts, 4 ) ) );
	if ( ! click_source_schedule_single( 'click_source_retry_agg_sync', [ $order_id ], $delay, $force ) ) {
		return;
	}
	set_transient( $key, $attempts + 1, HOUR_IN_SECONDS );
}

function click_source_retry_agg_sync( $order_id ) {
	$order_id = absint( $order_id );
	$order    = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
	if ( ! $order ) {
		return;
	}
	$counted = in_array( $order->get_status(), [ 'processing', 'completed' ], true );
	if ( ! click_source_agg_sync_order( $order, $counted, false, true ) ) {
		click_source_schedule_agg_retry( $order_id, true );
	}
}

add_action( 'click_source_retry_agg_sync', 'click_source_retry_agg_sync' );

/**
 * Synchronize one order with its daily aggregate. The stored snapshot makes
 * rebuilds and repeated hooks idempotent; day generations make a reset safe
 * while live status changes continue. Checkout and wc-api requests enqueue a
 * background retry instead of bumping tables; lock misses do the same.
 */
function click_source_agg_sync_order( $order, $counted, $legacy_exit = false, $from_retry = false ) {
	static $done    = [];
	static $syncing = [];
	if ( ! is_object( $order ) || ! is_a( $order, 'WC_Order' ) ) {
		return false;
	}
	$order_id = absint( $order->get_id() );
	if ( ! $order_id || isset( $syncing[ $order_id ] ) ) {
		return true;
	}
	// Same-request skip is by written state, not "already synced once".
	$sig = click_source_agg_sync_sig( $counted, click_source_agg_order_snapshot( $order ) );
	if ( isset( $done[ $order_id ] ) && $done[ $order_id ] === $sig ) {
		return true;
	}
	if ( ! $from_retry && click_source_agg_should_defer() ) {
		click_source_schedule_agg_retry( $order_id );
		return false;
	}
	$syncing[ $order_id ] = true;
	$wait = click_source_agg_sync_wait_seconds();
	$order_lock = click_source_agg_lock( 'order_' . $order_id, $wait, 20 );
	if ( ! $order_lock ) {
		unset( $syncing[ $order_id ] );
		if ( ! $from_retry ) {
			click_source_schedule_agg_retry( $order_id );
		}
		return false;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		click_source_agg_unlock( $order_lock );
		unset( $syncing[ $order_id ] );
		return false;
	}
	$order->read_meta_data( true );
	if ( $counted && ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
		$counted = false;
	}
	$desired = click_source_agg_order_snapshot( $order );
	$old     = $order->get_meta( '_click_source_agg_snapshot' );
	$old     = is_array( $old ) ? $old : [];
	$days    = array_values( array_unique( array_filter( [
		$old['day'] ?? '',
		$desired['day'] ?? '',
	] ) ) );
	sort( $days, SORT_STRING );

	if ( click_source_agg_use_table() ) {
		global $wpdb;
		$ok = true;
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( $old ) {
				$old_gen = click_source_agg_table_generation( $old['day'] );
				if ( ! click_source_wpdb_ok() ) {
					$ok = false;
				} elseif ( (string) ( $old['generation'] ?? 'legacy' ) === $old_gen ) {
					$ok = click_source_agg_table_bump( $old['day'], $old, -1 );
				}
			} elseif ( $legacy_exit && $desired ) {
				$legacy        = $desired;
				$legacy['key'] = implode( '|', click_source_agg_combo_parts( $desired['key'] ) );
				$ok            = click_source_agg_table_bump( $desired['day'], $legacy, -1 );
			}
			if ( $ok && $counted && $desired ) {
				$gen = click_source_agg_table_ensure_generation( $desired['day'] );
				if ( '' === $gen || 'legacy' === $gen ) {
					$ok = false;
				} else {
					$desired['generation'] = $gen;
					$ok                    = click_source_agg_table_bump( $desired['day'], $desired, 1 );
					if ( $ok ) {
						$order->update_meta_data( '_click_source_agg_snapshot', $desired );
					}
				}
			} elseif ( $ok ) {
				$order->delete_meta_data( '_click_source_agg_snapshot' );
			}
			if ( $ok ) {
				$order->save_meta_data();
				$ok = click_source_wpdb_ok();
			}
			if ( $ok ) {
				$wpdb->query( 'COMMIT' );
				$ok = click_source_wpdb_ok();
			}
			if ( ! $ok ) {
				$wpdb->query( 'ROLLBACK' );
				if ( ! $from_retry ) {
					click_source_schedule_agg_retry( $order_id );
				}
				return false;
			}
			$done[ $order_id ] = click_source_agg_sync_sig( $counted, $desired );
			delete_transient( 'click_source_agg_retry_' . $order_id );
			return true;
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			if ( ! $from_retry ) {
				click_source_schedule_agg_retry( $order_id );
			}
			return false;
		} finally {
			click_source_agg_unlock( $order_lock );
			unset( $syncing[ $order_id ] );
		}
	}

	$locks = [];
	foreach ( $days as $day ) {
		$lock = click_source_agg_lock( $day, $wait );
		if ( ! $lock ) {
			foreach ( array_reverse( $locks ) as $held ) {
				click_source_agg_unlock( $held );
			}
			click_source_agg_unlock( $order_lock );
			unset( $syncing[ $order_id ] );
			if ( ! $from_retry ) {
				click_source_schedule_agg_retry( $order_id );
			}
			return false;
		}
		$locks[] = $lock;
	}

	try {
		$aggs = [];
		foreach ( $days as $day ) {
			$agg          = get_option( 'click_source_agg_' . $day );
			$aggs[ $day ] = is_array( $agg ) ? $agg : click_source_agg_empty_day();
		}
		if ( $old && isset( $aggs[ $old['day'] ] )
			&& (string) ( $old['generation'] ?? 'legacy' ) === click_source_agg_generation( $aggs[ $old['day'] ] ) ) {
			click_source_agg_contribute( $aggs[ $old['day'] ], $old, -1 );
		} elseif ( ! $old && $legacy_exit && $desired && isset( $aggs[ $desired['day'] ] ) ) {
			$legacy = $desired;
			$legacy['key'] = implode( '|', click_source_agg_combo_parts( $desired['key'] ) );
			click_source_agg_contribute( $aggs[ $desired['day'] ], $legacy, -1 );
		}
		if ( $counted && $desired ) {
			$desired['generation'] = click_source_agg_generation( $aggs[ $desired['day'] ] );
			click_source_agg_contribute( $aggs[ $desired['day'] ], $desired, 1 );
			$order->update_meta_data( '_click_source_agg_snapshot', $desired );
		} else {
			$order->delete_meta_data( '_click_source_agg_snapshot' );
		}
		// Snapshot first so a crash before the option write self-heals on the
		// next sync (subtract then add) instead of double-counting.
		$order->save_meta_data();
		foreach ( $aggs as $day => $agg ) {
			update_option( 'click_source_agg_' . $day, $agg, false );
		}
		$done[ $order_id ] = click_source_agg_sync_sig( $counted, $desired );
		delete_transient( 'click_source_agg_retry_' . $order_id );
		return true;
	} finally {
		foreach ( array_reverse( $locks ) as $lock ) {
			click_source_agg_unlock( $lock );
		}
		click_source_agg_unlock( $order_lock );
		unset( $syncing[ $order_id ] );
	}
}

add_action( 'woocommerce_order_status_changed', function ( $order_id, $from_status, $to_status, $order ) {
	$counted = [ 'processing', 'completed' ];
	$was     = in_array( $from_status, $counted, true );
	$now     = in_array( $to_status, $counted, true );
	$order = $order ?: wc_get_order( $order_id );
	if ( ! is_object( $order ) || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	if ( $was !== $now ) {
		click_source_agg_sync_order( $order, $now, $was && ! $now );
	} elseif ( $now ) {
		$snapshot = $order->get_meta( '_click_source_agg_snapshot' );
		$current  = click_source_agg_order_snapshot( $order );
		$has_agg  = false;
		if ( $current ) {
			if ( click_source_agg_use_table() ) {
				$has_agg = 'legacy' !== click_source_agg_table_generation( $current['day'] );
			} else {
				$agg     = get_option( 'click_source_agg_' . $current['day'] );
				$has_agg = is_array( $agg ) && 'legacy' !== click_source_agg_generation( $agg );
			}
		}
		if ( $snapshot || $has_agg ) {
			click_source_agg_sync_order( $order, true );
		}
	}
	if ( $now ) {
		click_source_attrib_stamp_acquisition( $order );
	}
}, 10, 4 );

add_action( 'woocommerce_before_trash_order', 'click_source_agg_remove_order', 10, 2 );
add_action( 'woocommerce_before_delete_order', 'click_source_agg_remove_order', 10, 2 );
add_action( 'wp_trash_post', function ( $post_id ) {
	if ( 'shop_order' === get_post_type( $post_id ) ) {
		click_source_agg_remove_order( $post_id );
	}
} );
add_action( 'before_delete_post', function ( $post_id ) {
	if ( 'shop_order' === get_post_type( $post_id ) ) {
		click_source_agg_remove_order( $post_id );
	}
} );

function click_source_agg_remove_order( $order_id, $order = null ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return;
	}
	$order = ( is_object( $order ) && is_a( $order, 'WC_Order' ) ) ? $order : wc_get_order( $order_id );
	if ( $order ) {
		click_source_agg_sync_order( $order, false );
	}
}

add_action( 'woocommerce_after_order_object_save', function ( $order ) {
	static $syncing = [];
	if ( ! is_object( $order ) || ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	$order_id = absint( $order->get_id() );
	if ( ! $order_id || isset( $syncing[ $order_id ] ) ) {
		return;
	}
	if ( ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
		return;
	}
	$old     = $order->get_meta( '_click_source_agg_snapshot' );
	$current = click_source_agg_order_snapshot( $order );
	if ( click_source_agg_snapshots_equal( $old, $current ) ) {
		return;
	}
	if ( ! is_array( $old ) || ! $old ) {
		$has_agg = false;
		if ( $current ) {
			if ( click_source_agg_use_table() ) {
				$has_agg = 'legacy' !== click_source_agg_table_generation( $current['day'] );
			} else {
				$agg     = get_option( 'click_source_agg_' . $current['day'] );
				$has_agg = is_array( $agg ) && 'legacy' !== click_source_agg_generation( $agg );
			}
		}
		if ( ! $has_agg ) {
			return;
		}
	}
	$syncing[ $order_id ] = true;
	try {
		click_source_agg_sync_order( $order, true );
	} finally {
		unset( $syncing[ $order_id ] );
	}
}, 15, 1 );

/**
 * Backfill/rebuild the daily aggregates for a range from order history.
 * Runs in 12-second slices; large ranges resume automatically.
 */
add_action( 'wp_ajax_click_source_rebuild_step', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_rebuild_step' );
	$rebuild_lock = click_source_agg_lock( 'rebuild_global', 1, 20 );
	if ( ! $rebuild_lock ) {
		wp_send_json_error( 'Another rebuild step is already running — retry shortly.' );
	}
	register_shutdown_function( 'click_source_agg_unlock', $rebuild_lock );

	list( $from, $to ) = click_source_attrib_range( $_POST );
	// A fresh in-progress rebuild resumes its own stored range (so an
	// interrupted run picks up where it left off); anything stale (>24h) or
	// absent starts clean by wiping the requested range first.
	$state  = get_option( 'click_source_rebuild_state' );
	$resume = is_array( $state ) && isset( $state['phase'], $state['last_id'], $state['max_id'] )
		&& ( time() - (int) ( $state['started'] ?? 0 ) ) <= DAY_IN_SECONDS;
	if ( ! $resume && click_source_attrib_range_was_clamped() ) {
		wp_send_json_error( 'Custom rebuild ranges are limited to 365 days.' );
	}
	if ( $resume ) {
		$from = (int) $state['from'];
		$to   = (int) $state['to'];
	} else {
		$bounds = click_source_counted_order_bounds( $from, $to );
		if ( is_wp_error( $bounds ) ) {
			wp_send_json_error( $bounds->get_error_message() );
		}
		$state = [
			'from' => $from, 'to' => $to, 'phase' => 'reset', 'days' => click_source_attrib_days( $from, $to ),
			'reset_pos' => 0, 'last_id' => 0, 'max_id' => (int) $bounds['max_id'],
			'total' => (int) $bounds['total'], 'processed' => 0, 'started' => time(),
		];
	}

	if ( 'reset' === $state['phase'] ) {
		$days = (array) $state['days'];
		$stop = min( count( $days ), (int) $state['reset_pos'] + 25 );
		while ( (int) $state['reset_pos'] < $stop ) {
			$day  = $days[ (int) $state['reset_pos'] ];
			$lock = click_source_agg_lock( $day );
			if ( ! $lock ) {
				wp_send_json_error( 'Could not lock report data — retry the rebuild.' );
			}
			if ( click_source_agg_use_table() ) {
				click_source_agg_table_reset_day( $day );
			} else {
				update_option( 'click_source_agg_' . $day, click_source_agg_empty_day(), false );
			}
			click_source_agg_unlock( $lock );
			$state['reset_pos']++;
		}
		if ( (int) $state['reset_pos'] >= count( $days ) ) {
			$state['phase'] = 'orders';
			unset( $state['days'] );
		}
		update_option( 'click_source_rebuild_state', $state, false );
		if ( $state != get_option( 'click_source_rebuild_state' ) ) {
			wp_send_json_error( 'Could not save rebuild progress — retry.' );
		}
		wp_send_json_success( [ 'done' => false, 'processed' => 0, 'phase' => $state['phase'] ] );
	}

	$batch_size = 10;
	$ids = click_source_counted_order_ids_after(
		(int) $state['last_id'],
		(int) $state['max_id'],
		$from,
		$to,
		$batch_size
	);
	if ( is_wp_error( $ids ) ) {
		wp_send_json_error( $ids->get_error_message() );
	}
	foreach ( $ids as $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			if ( ! click_source_agg_sync_order( $order, true ) ) {
				wp_send_json_error( 'Could not synchronize an order — retry this rebuild step.' );
			}
		}
		$state['processed']++;
		$state['last_id'] = max( (int) $state['last_id'], (int) $order_id );
	}
	$finished = count( $ids ) < $batch_size;
	if ( $finished ) {
		delete_option( 'click_source_rebuild_state' );
	} else {
		update_option( 'click_source_rebuild_state', $state, false );
		if ( $state != get_option( 'click_source_rebuild_state' ) ) {
			wp_send_json_error( 'Could not save rebuild progress — retry.' );
		}
	}
	wp_send_json_success( [ 'done' => $finished, 'processed' => (int) ( $state['processed'] ?? 0 ) ] );
} );

/**
 * Load a range of click_source_agg_* options in one query and seed the options cache
 * so subsequent get_option() calls do not round-trip.
 */
function click_source_prime_agg_days( array $days ) {
	global $wpdb;
	if ( ! $days ) {
		return;
	}
	$names   = [];
	$missing = [];
	foreach ( $days as $day ) {
		$name = 'click_source_agg_' . $day;
		$names[] = $name;
		if ( false === wp_cache_get( $name, 'options' ) ) {
			$notoptions = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
				continue;
			}
			$missing[] = $name;
		}
	}
	if ( ! $missing ) {
		return;
	}
	$placeholders = implode( ',', array_fill( 0, count( $missing ), '%s' ) );
	$rows         = $wpdb->get_results( $wpdb->prepare(
		"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)",
		$missing
	) );
	$found = [];
	foreach ( (array) $rows as $row ) {
		$found[ $row->option_name ] = true;
		wp_cache_set( $row->option_name, $row->option_value, 'options' );
	}
	$notoptions = wp_cache_get( 'notoptions', 'options' );
	if ( ! is_array( $notoptions ) ) {
		$notoptions = [];
	}
	foreach ( $missing as $name ) {
		if ( isset( $found[ $name ] ) ) {
			unset( $notoptions[ $name ] );
		} else {
			$notoptions[ $name ] = true;
		}
	}
	wp_cache_set( 'notoptions', $notoptions, 'options' );
}

function click_source_attrib_collect_agg_day( &$data, $agg ) {
	foreach ( [ 'tracked', 'untracked' ] as $bucket ) {
		$data[ $bucket ]['orders']  += (int) ( $agg[ $bucket ]['orders'] ?? 0 );
		$data[ $bucket ]['revenue'] += (float) ( $agg[ $bucket ]['revenue'] ?? 0 );
	}
	foreach ( (array) ( $agg['combos'] ?? [] ) as $key => $c ) {
		list( $ch, $md, $cmp, $cr, $lk ) = click_source_agg_combo_parts( $key );
		click_source_attrib_collect_combo( $data, $ch, $md, $cmp, $cr, $lk, (int) ( $c['orders'] ?? 0 ), (float) ( $c['revenue'] ?? 0 ) );
	}
}

function click_source_attrib_collect_combo( &$data, $ch, $md, $cmp, $cr, $lk, $orders, $revenue, $with_trees = true, $with_groups = true ) {
	if ( $with_groups ) {
		$dims = [ 'Channel' => $ch, 'Outreach' => $md, 'Campaign' => $cmp, 'Execution' => $cr, 'Link' => $lk ];
		foreach ( $dims as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$g = $data['groups'][ $label ][ $value ] ?? [ 'orders' => 0, 'revenue' => 0.0, 'direct_orders' => 0, 'direct_revenue' => 0.0 ];
			$g['orders']  += $orders;
			$g['revenue'] += $revenue;
			$g['direct_orders']  = (int) ( $g['direct_orders'] ?? 0 ) + $orders;
			$g['direct_revenue'] = (float) ( $g['direct_revenue'] ?? 0 ) + $revenue;
			$data['groups'][ $label ][ $value ] = $g;
		}
	}
	if ( ! $with_trees ) {
		return;
	}
	click_source_attrib_tree_insert( $data['trees']['Channel'], [ $ch, $cmp, $md, $cr ], $orders, $revenue, 0 );
	click_source_attrib_tree_insert( $data['trees']['Campaign'], [ $cmp, $md, $cr ], $orders, $revenue, 0 );
	click_source_attrib_tree_insert( $data['trees']['Outreach'], [ $md, $cr ], $orders, $revenue, 0 );
}

function click_source_attrib_collect_groups_from_table( &$data, $from_day, $to_day ) {
	global $wpdb;
	$combos_t = click_source_table( 'agg_combos' );
	$map      = [
		'Channel'   => 'channel',
		'Outreach'  => 'medium',
		'Campaign'  => 'campaign',
		'Execution' => 'creative',
		'Link'      => 'link',
	];
	$limit = (int) CLICK_SOURCE_MAX_GROUP_VALUES;
	foreach ( $map as $label => $col ) {
		$found = $wpdb->get_results( $wpdb->prepare(
			"SELECT `{$col}` AS value, SUM(orders) AS orders, SUM(revenue) AS revenue
			 FROM {$combos_t}
			 WHERE day BETWEEN %s AND %s AND `{$col}` <> ''
			 GROUP BY `{$col}`
			 ORDER BY revenue DESC
			 LIMIT %d",
			$from_day,
			$to_day,
			$limit + 1
		) );
		$n = 0;
		foreach ( (array) $found as $row ) {
			$n++;
			if ( $n > $limit ) {
				$data['group_truncated'][ $label ] = true;
				break;
			}
			$value = (string) $row->value;
			$data['groups'][ $label ][ $value ] = [
				'orders'         => (int) $row->orders,
				'revenue'        => (float) $row->revenue,
				'direct_orders'  => (int) $row->orders,
				'direct_revenue' => (float) $row->revenue,
			];
		}
	}
}

function click_source_attrib_collect_agg_from_table( &$data, $from_day, $to_day, $with_trees = true ) {
	global $wpdb;
	$days_t   = click_source_table( 'agg_days' );
	$combos_t = click_source_table( 'agg_combos' );
	$totals   = $wpdb->get_row( $wpdb->prepare(
		"SELECT COALESCE(SUM(tracked_orders),0) AS tracked_orders,
		        COALESCE(SUM(tracked_revenue),0) AS tracked_revenue,
		        COALESCE(SUM(untracked_orders),0) AS untracked_orders,
		        COALESCE(SUM(untracked_revenue),0) AS untracked_revenue
		 FROM {$days_t}
		 WHERE day BETWEEN %s AND %s",
		$from_day,
		$to_day
	) );
	if ( $totals ) {
		$data['tracked']['orders']    += (int) $totals->tracked_orders;
		$data['tracked']['revenue']   += (float) $totals->tracked_revenue;
		$data['untracked']['orders']  += (int) $totals->untracked_orders;
		$data['untracked']['revenue'] += (float) $totals->untracked_revenue;
	}
	click_source_attrib_collect_groups_from_table( $data, $from_day, $to_day );
	if ( ! $with_trees ) {
		return;
	}
	$limit = (int) CLICK_SOURCE_MAX_REPORT_COMBOS;
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT channel, medium, campaign, creative, link,
		        SUM(orders) AS orders, SUM(revenue) AS revenue
		 FROM {$combos_t}
		 WHERE day BETWEEN %s AND %s
		 GROUP BY channel, medium, campaign, creative, link
		 ORDER BY revenue DESC
		 LIMIT %d",
		$from_day,
		$to_day,
		$limit + 1
	) );
	$n = 0;
	foreach ( (array) $rows as $row ) {
		$n++;
		if ( $n > $limit ) {
			$data['trees_truncated'] = true;
			break;
		}
		click_source_attrib_collect_combo(
			$data,
			(string) $row->channel,
			(string) $row->medium,
			(string) $row->campaign,
			(string) $row->creative,
			(string) $row->link,
			(int) $row->orders,
			(float) $row->revenue,
			true,
			false
		);
	}
}

/**
 * Fast collector for the report page: sums the per-day aggregate rows for the
 * range (never loads orders). Same output shape as the live collector, minus
 * per-order rows.
 */
function click_source_attrib_collect_agg( $from, $to, $with_trees = true ) {
	$data = [
		'from'             => click_source_attrib_day( $from ),
		'to'               => click_source_attrib_day( $to ),
		'tracked'          => [ 'orders' => 0, 'revenue' => 0.0 ],
		'untracked'        => [ 'orders' => 0, 'revenue' => 0.0 ],
		'groups'           => [ 'Channel' => [], 'Campaign' => [], 'Outreach' => [], 'Execution' => [], 'Link' => [] ],
		'trees'            => [ 'Channel' => [], 'Campaign' => [], 'Outreach' => [] ],
		'group_truncated'  => [],
		'trees_truncated'  => false,
	];

	$days = click_source_attrib_days( $from, $to );
	if ( click_source_agg_use_table() ) {
		click_source_attrib_collect_agg_from_table( $data, $data['from'], $data['to'], $with_trees );
	} else {
		click_source_prime_agg_days( $days );
		foreach ( $days as $day ) {
			$agg = get_option( 'click_source_agg_' . $day );
			if ( ! is_array( $agg ) ) {
				continue;
			}
			click_source_attrib_collect_agg_day( $data, $agg );
			unset( $agg );
		}
	}

	$link_rows = click_source_attrib_link_rows( $from, $to );
	if ( $with_trees ) {
		foreach ( $link_rows as $lr ) {
			if ( ! $lr['clicks'] ) {
				continue;
			}
			click_source_attrib_tree_insert( $data['trees']['Channel'], [ $lr['ch'], $lr['cmp'], $lr['md'], $lr['cr'] ], 0, 0.0, $lr['clicks'] );
			click_source_attrib_tree_insert( $data['trees']['Campaign'], [ $lr['cmp'], $lr['md'], $lr['cr'] ], 0, 0.0, $lr['clicks'] );
			click_source_attrib_tree_insert( $data['trees']['Outreach'], [ $lr['md'], $lr['cr'] ], 0, 0.0, $lr['clicks'] );
		}
	}

	click_source_attrib_merge_clicks( $data['groups'], $link_rows );
	foreach ( $data['groups'] as $label => $rows ) {
		uasort( $rows, function ( $a, $b ) {
			return ( (float) ( $b['direct_revenue'] ?? $b['revenue'] ?? 0 ) ) <=> ( (float) ( $a['direct_revenue'] ?? $a['revenue'] ?? 0 ) );
		} );
		$data['groups'][ $label ] = $rows;
	}
	return $data;
}

/**
 * 6) Report — Tracking Links → Report.
 */
add_action( 'admin_menu', function () {
	add_submenu_page(
		'edit.php?post_type=click_source_link',
		'Attribution Report',
		'Report',
		'manage_woocommerce',
		'click-source-report',
		'click_source_attrib_render_report'
	);
	add_submenu_page(
		'edit.php?post_type=click_source_link',
		'Bulk Create Outreach',
		'Bulk Create Outreach',
		'manage_woocommerce',
		'click-source-bulk-outreach',
		'click_source_render_bulk_outreach'
	);
} );

function click_source_bulk_outreach_dropdown( $name, $label, $meta_key, $required = true ) {
	$options = click_source_link_used_values( $meta_key );
	echo '<p><label><strong>' . esc_html( $label ) . ( $required ? ' *' : '' ) . '</strong><br>';
	echo '<select name="' . esc_attr( $name ) . '" class="click-source-bulk-dd" style="width:100%"' . ( $required ? ' required' : '' ) . '>';
	echo '<option value="">&mdash; select &mdash;</option>';
	echo click_source_add_new_option_html();
	foreach ( $options as $option ) {
		echo '<option value="' . esc_attr( $option ) . '">' . esc_html( $option ) . '</option>';
	}
	echo '</select>';
	echo '<input type="text" name="' . esc_attr( $name ) . '_new" maxlength="191" placeholder="type the new value" style="width:100%;margin-top:4px;display:none">';
	echo '</label></p>';
}

function click_source_render_bulk_outreach() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$error = isset( $_GET['bulk_error'] ) ? sanitize_text_field( wp_unslash( $_GET['bulk_error'] ) ) : '';
	echo '<div class="wrap"><h1>Bulk Create Outreach</h1>';
	echo '<p>Create several links in one nested group with shared Channel, Campaign, and Outreach. The destination can be set once for the whole outreach, per execution, or both (row overrides default).</p>';
	if ( $error ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="click_source_bulk_create_outreach">';
	wp_nonce_field( 'click_source_bulk_create_outreach' );
	echo '<div style="max-width:1000px;background:#fff;border:1px solid #c3c4c7;padding:16px">';
	echo '<h2 style="margin-top:0">Shared outreach settings</h2>';
	echo '<div style="display:grid;grid-template-columns:repeat(3,minmax(180px,1fr));gap:12px">';
	click_source_bulk_outreach_dropdown( 'bulk_channel', 'Channel', '_click_source_ch' );
	click_source_bulk_outreach_dropdown( 'bulk_campaign', 'Campaign', '_click_source_cmp' );
	click_source_bulk_outreach_dropdown( 'bulk_medium', 'Outreach', '_click_source_md' );
	echo '</div>';
	echo '<p><label><strong>Default destination URL</strong><br><input type="url" name="bulk_destination" value="' . esc_attr( home_url( '/shop/' ) ) . '" style="width:100%"></label><br><span style="color:#646970">Used by every link below that leaves its own Destination URL blank. Required unless each row sets one.</span></p>';
	echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">';
	echo '<p><label><strong>Existing nested group</strong><br>';
	wp_dropdown_categories( [
		'taxonomy'          => 'click_source_link_group',
		'hide_empty'        => false,
		'hierarchical'      => true,
		'show_option_none'  => '— create a new group below —',
		'option_none_value' => 0,
		'name'              => 'bulk_group_id',
		'id'                => 'click-source-bulk-group',
	] );
	echo '</label></p>';
	echo '<p><label><strong>New group name</strong><br><input type="text" name="bulk_new_group" maxlength="191" style="width:100%" placeholder="e.g. August SMS Launch"></label></p>';
	echo '<p><label><strong>Parent for new group</strong><br>';
	wp_dropdown_categories( [
		'taxonomy'          => 'click_source_link_group',
		'hide_empty'        => false,
		'hierarchical'      => true,
		'show_option_none'  => '— top level —',
		'option_none_value' => 0,
		'name'              => 'bulk_parent_group',
	] );
	echo '</label></p>';
	echo '<p><label><strong>Created link status</strong><br><select name="bulk_status" style="width:100%"><option value="publish">Published</option><option value="draft">Draft</option></select></label></p>';
	echo '</div>';
	echo '<p style="color:#646970">Choose an existing group, or enter a new group name and optionally nest it under a parent. Every link below will be assigned to that group.</p>';
	echo '<h2>Links</h2>';
	echo '<p style="color:#646970">Destination URL per row is optional; a blank row uses the default destination above.</p>';
	$row_html = '<tr><td><input type="text" name="bulk_title[]" maxlength="191" required style="width:100%"></td><td><input type="text" name="bulk_slug[]" maxlength="191" required style="width:100%"></td><td><input type="text" name="bulk_execution[]" maxlength="191" required style="width:100%"></td><td><input type="url" name="bulk_destination_row[]" placeholder="default" style="width:100%"></td><td><button type="button" class="button click-source-remove-row" aria-label="Remove row">&times;</button></td></tr>';
	echo '<table class="widefat striped" id="click-source-bulk-links"><thead><tr><th>Link title *</th><th>URL stub *</th><th>Execution *</th><th>Destination URL</th><th style="width:48px"></th></tr></thead><tbody>';
	for ( $i = 0; $i < 3; $i++ ) {
		echo $row_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
	}
	echo '</tbody></table>';
	echo '<p><button type="button" class="button" id="click-source-add-row">Add another link</button></p>';
	echo '<p><button type="submit" class="button button-primary">Create outreach links</button></p>';
	echo '</div></form>';
	echo '<template id="click-source-bulk-row">' . $row_html . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
	echo '<script>
	document.querySelectorAll(".click-source-bulk-dd").forEach(function(select){
		var input=select.parentNode.querySelector("input[type=text]");
		function sync(){var custom=select.value==="__new__";input.style.display=custom?"":"none";input.required=custom;}
		select.addEventListener("change",sync);sync();
	});
	var body=document.querySelector("#click-source-bulk-links tbody");
	document.getElementById("click-source-add-row").addEventListener("click",function(){
		if(body.rows.length>=100){return;}
		body.appendChild(document.getElementById("click-source-bulk-row").content.cloneNode(true));
	});
	body.addEventListener("click",function(event){
		var button=event.target.closest(".click-source-remove-row");
		if(button&&body.rows.length>1){button.closest("tr").remove();}
	});
	</script></div>';
}

function click_source_bulk_outreach_error( $message ) {
	wp_safe_redirect( add_query_arg( [
		'post_type'  => 'click_source_link',
		'page'       => 'click-source-bulk-outreach',
		'bulk_error' => $message,
	], admin_url( 'edit.php' ) ) );
	exit;
}

add_action( 'admin_post_click_source_bulk_create_outreach', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'click_source_bulk_create_outreach' );
	$post_type = get_post_type_object( 'click_source_link' );
	$taxonomy  = get_taxonomy( 'click_source_link_group' );
	if ( ! $post_type || ! current_user_can( $post_type->cap->create_posts ) ) {
		wp_die( 'You cannot create links.' );
	}
	if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
		wp_die( 'You cannot assign tracking-link groups.' );
	}
	$resolve = static function ( $field ) {
		$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ?? '' ) );
		if ( '__new__' === $value ) {
			$value = sanitize_text_field( wp_unslash( $_POST[ $field . '_new' ] ?? '' ) );
		}
		return click_source_text_substr( $value, 0, 191 );
	};
	$channel  = $resolve( 'bulk_channel' );
	$campaign = $resolve( 'bulk_campaign' );
	$medium   = $resolve( 'bulk_medium' );
	$dest     = esc_url_raw( wp_unslash( $_POST['bulk_destination'] ?? '' ) );
	$status   = 'draft' === sanitize_key( wp_unslash( $_POST['bulk_status'] ?? '' ) ) ? 'draft' : 'publish';
	if ( 'publish' === $status && ! current_user_can( $post_type->cap->publish_posts ) ) {
		wp_die( 'You cannot publish links.' );
	}
	if ( ! $channel || ! $campaign || ! $medium ) {
		click_source_bulk_outreach_error( 'Channel, Campaign, and Outreach are required.' );
	}
	if ( $dest && click_source_dest_targets_go( $dest ) ) {
		click_source_bulk_outreach_error( 'Default destination cannot be a /go/ tracking URL — that would redirect in a loop.' );
	}

	$group_id  = absint( $_POST['bulk_group_id'] ?? 0 );
	$new_group = click_source_text_substr( sanitize_text_field( wp_unslash( $_POST['bulk_new_group'] ?? '' ) ), 0, 191 );
	if ( $new_group ) {
		if ( ! current_user_can( $taxonomy->cap->manage_terms ) ) {
			wp_die( 'You cannot create tracking-link groups.' );
		}
		$parent = absint( $_POST['bulk_parent_group'] ?? 0 );
		if ( $parent && ! term_exists( $parent, 'click_source_link_group' ) ) {
			click_source_bulk_outreach_error( 'The selected parent group no longer exists.' );
		}
		$term = wp_insert_term( $new_group, 'click_source_link_group', [ 'parent' => $parent ] );
		if ( is_wp_error( $term ) ) {
			if ( 'term_exists' === $term->get_error_code() ) {
				$group_id = (int) $term->get_error_data();
			} else {
				click_source_bulk_outreach_error( $term->get_error_message() );
			}
		} else {
			$group_id = (int) $term['term_id'];
		}
	}
	if ( ! $group_id || ! term_exists( $group_id, 'click_source_link_group' ) ) {
		click_source_bulk_outreach_error( 'Choose an existing group or enter a new group name.' );
	}

	$titles     = array_values( (array) wp_unslash( $_POST['bulk_title'] ?? [] ) );
	$slugs      = array_values( (array) wp_unslash( $_POST['bulk_slug'] ?? [] ) );
	$executions = array_values( (array) wp_unslash( $_POST['bulk_execution'] ?? [] ) );
	$row_dests  = array_values( (array) wp_unslash( $_POST['bulk_destination_row'] ?? [] ) );
	$count      = min( 100, count( $titles ), count( $slugs ), count( $executions ) );
	if ( ! $count ) {
		click_source_bulk_outreach_error( 'Add at least one link.' );
	}
	$rows = [];
	$seen_executions = [];
	for ( $i = 0; $i < $count; $i++ ) {
		$title     = click_source_text_substr( sanitize_text_field( $titles[ $i ] ), 0, 191 );
		$slug      = sanitize_title( $slugs[ $i ] );
		$execution = click_source_text_substr( sanitize_text_field( $executions[ $i ] ), 0, 191 );
		if ( ! $title || ! $slug || ! $execution ) {
			click_source_bulk_outreach_error( 'Every row requires a Link title, URL stub, and Execution.' );
		}
		if ( isset( $seen_executions[ $execution ] ) || click_source_execution_taken( $execution ) ) {
			click_source_bulk_outreach_error( 'Each Execution must be globally unique. "' . $execution . '" is already used.' );
		}
		$seen_executions[ $execution ] = true;
		// Per-execution destination (2.0.8); blank falls back to the shared default.
		$row_dest = is_scalar( $row_dests[ $i ] ?? null ) ? esc_url_raw( trim( (string) $row_dests[ $i ] ) ) : '';
		if ( ! $row_dest ) {
			$row_dest = $dest;
		}
		if ( ! $row_dest ) {
			click_source_bulk_outreach_error( 'Row "' . $title . '" has no Destination URL and no default destination is set.' );
		}
		if ( click_source_dest_targets_go( $row_dest ) ) {
			click_source_bulk_outreach_error( 'Row "' . $title . '": destination cannot be a /go/ tracking URL — that would redirect in a loop.' );
		}
		$rows[] = [ 'title' => $title, 'slug' => $slug, 'execution' => $execution, 'dest' => $row_dest ];
	}

	$created = 0;
	$failed  = 0;
	foreach ( $rows as $row ) {
		$meta_values = array(
			'_click_source_dest' => $row['dest'],
			'_click_source_ch'   => $channel,
			'_click_source_md'   => $medium,
			'_click_source_cmp'  => $campaign,
			'_click_source_cr'   => $row['execution'],
		);
		$post_id = wp_insert_post( [
			'post_type'   => 'click_source_link',
			'post_status' => $status,
			'post_title'  => $row['title'],
			'post_name'   => $row['slug'],
			'post_author' => get_current_user_id(),
			'meta_input'  => $meta_values,
		], true );
		if ( is_wp_error( $post_id ) ) {
			$failed++;
			continue;
		}
		$meta_ok = true;
		foreach ( $meta_values as $meta_key => $meta_value ) {
			if ( (string) get_post_meta( $post_id, $meta_key, true ) !== (string) $meta_value ) {
				$meta_ok = false;
				break;
			}
		}
		$assigned = $meta_ok ? click_source_link_group_set_terms( $post_id, [ $group_id ] ) : new WP_Error( 'meta_failed' );
		if ( ! $meta_ok || is_wp_error( $assigned ) ) {
			wp_delete_post( $post_id, true );
			$failed++;
			continue;
		}
		click_source_edge_queue_saved_link( $post_id );
		$created++;
	}
	wp_safe_redirect( add_query_arg( [
		'post_type'       => 'click_source_link',
		'cs_bulk_created' => $created,
		'cs_bulk_failed'  => $failed,
	], admin_url( 'edit.php' ) ) );
	exit;
} );

add_action( 'admin_notices', function () {
	if ( ! isset( $_GET['cs_bulk_created'] ) ) {
		return;
	}
	$created = absint( $_GET['cs_bulk_created'] );
	$failed  = absint( $_GET['cs_bulk_failed'] ?? 0 );
	$message = sprintf( '%d grouped outreach link(s) created.', $created );
	if ( $failed ) {
		$message .= ' ' . sprintf( '%d link(s) failed and were rolled back.', $failed );
	}
	echo '<div class="notice ' . ( $failed ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
} );

add_action( 'admin_footer', function () {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit-click_source_link' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$url = admin_url( 'edit.php?post_type=click_source_link&page=click-source-bulk-outreach' );
	echo '<script>
	(function(){
		var heading=document.querySelector(".wrap .wp-heading-inline");
		if(!heading){return;}
		var addNew=heading.nextElementSibling;
		var button=document.createElement("a");
		button.className="page-title-action";
		button.href=' . wp_json_encode( $url ) . ';
		button.textContent="Bulk Create Outreach";
		var anchor=(addNew&&addNew.classList.contains("page-title-action"))?addNew:heading;
		anchor.insertAdjacentElement("afterend",button);
	})();
	</script>';
} );

/**
 * One row per active or draft tracking link: its dimensions and clicks within the
 * window (from the per-day click log).
 */
function click_source_attrib_link_rows( $from, $to ) {
	global $wpdb;
	$rows     = [];
	$from_day = click_source_attrib_day( $from );
	$to_day   = click_source_attrib_day( $to );
	$by_id    = [];

	if ( click_source_clicks_use_table() ) {
		$clicks_t = click_source_table( 'clicks' );
		$found    = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.link_id, p.post_name, SUM(c.clicks) AS clicks
			 FROM {$clicks_t} c
			 INNER JOIN {$wpdb->posts} p ON p.ID = c.link_id
			 WHERE c.day BETWEEN %s AND %s
			   AND p.post_type = 'click_source_link'
			   AND p.post_status IN ('publish','draft','pending','private')
			 GROUP BY c.link_id, p.post_name",
			$from_day,
			$to_day
		) );
		foreach ( (array) $found as $row ) {
			$by_id[ (int) $row->link_id ] = [
				'slug'   => (string) $row->post_name,
				'clicks' => (int) $row->clicks,
			];
		}
	}

	if ( '1' !== (string) get_option( 'click_source_clicks_migrate_done', '' ) ) {
		$posts = $wpdb->get_results(
			"SELECT p.ID, p.post_name FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_click_source_clicks_log'
			 WHERE p.post_type = 'click_source_link'
			   AND p.post_status IN ('publish','draft','pending','private')
			 LIMIT 200",
			OBJECT_K
		);
		if ( $posts ) {
			$ids = array_map( 'intval', array_keys( $posts ) );
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				update_meta_cache( 'post', $chunk );
				foreach ( $chunk as $id ) {
					$link = $posts[ $id ] ?? null;
					if ( ! $link ) {
						continue;
					}
					$log    = get_post_meta( $id, '_click_source_clicks_log', true );
					$clicks = 0;
					if ( is_array( $log ) ) {
						foreach ( $log as $day => $count ) {
							if ( is_string( $day ) && $day >= $from_day && $day <= $to_day ) {
								$clicks += (int) $count;
							}
						}
					}
					wp_cache_delete( $id, 'post_meta' );
					if ( $clicks ) {
						$by_id[ $id ]['slug']    = (string) $link->post_name;
						$by_id[ $id ]['clicks']  = (int) ( $by_id[ $id ]['clicks'] ?? 0 ) + $clicks;
					}
				}
			}
		}
	}

	if ( ! $by_id ) {
		return $rows;
	}
	$ids = array_keys( $by_id );
	foreach ( array_chunk( $ids, 200 ) as $chunk ) {
		update_meta_cache( 'post', $chunk );
		foreach ( $chunk as $id ) {
			$slug   = (string) ( $by_id[ $id ]['slug'] ?? '' );
			$clicks = (int) ( $by_id[ $id ]['clicks'] ?? 0 );
			if ( ! $clicks || '' === $slug ) {
				continue;
			}
			$ch  = (string) get_post_meta( $id, '_click_source_ch', true );
			$md  = (string) get_post_meta( $id, '_click_source_md', true );
			$cmp = (string) get_post_meta( $id, '_click_source_cmp', true );
			$cr  = (string) get_post_meta( $id, '_click_source_cr', true );
			wp_cache_delete( $id, 'post_meta' );
			$rows[] = [
				'slug'   => $slug,
				'ch'     => $ch,
				'md'     => $md,
				'cmp'    => $cmp ?: $slug,
				'cr'     => $cr,
				'clicks' => $clicks,
			];
		}
	}
	return $rows;
}

/**
 * Merge windowed tracking-link clicks into the report's dimension groups.
 */
function click_source_attrib_merge_clicks( &$groups, $link_rows ) {
	foreach ( $link_rows as $lr ) {
		if ( ! $lr['clicks'] ) {
			continue;
		}
		$dims = [
			'Channel'   => $lr['ch'],
			'Outreach'  => $lr['md'],
			'Campaign'  => $lr['cmp'],
			'Execution' => $lr['cr'],
			'Link'      => $lr['slug'],
		];
		foreach ( $dims as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$g = $groups[ $label ][ $value ] ?? [ 'orders' => 0, 'revenue' => 0.0, 'direct_orders' => 0, 'direct_revenue' => 0.0 ];
			$g['clicks'] = ( $g['clicks'] ?? 0 ) + $lr['clicks'];
			$groups[ $label ][ $value ] = $g;
		}
	}
}

/**
 * Add an orders/revenue/clicks contribution along a path in a drill-down tree.
 */
function click_source_attrib_tree_insert( &$root, $path, $orders, $revenue, $clicks ) {
	$node =& $root;
	foreach ( $path as $part ) {
		$part = '' === (string) $part ? '(none)' : (string) $part;
		if ( ! isset( $node[ $part ] ) ) {
			$node[ $part ] = [
				'orders' => 0, 'revenue' => 0.0, 'direct_orders' => 0, 'direct_revenue' => 0.0,
				'clicks' => 0, 'children' => [],
			];
		}
		$node[ $part ]['orders']  += $orders;
		$node[ $part ]['revenue'] += $revenue;
		$node[ $part ]['direct_orders']  += $orders;
		$node[ $part ]['direct_revenue'] += $revenue;
		$node[ $part ]['clicks']  += $clicks;
		$node =& $node[ $part ]['children'];
	}
}

/**
 * Per-link stats for the trailing 30 days (clicks from the click logs,
 * orders/revenue from the daily aggregates). Computed once per request —
 * feeds the Tracking Links list columns and each link's edit screen.
 */
function click_source_link_stats_30d() {
	global $wpdb;
	static $stats = null;
	if ( null !== $stats ) {
		return $stats;
	}
	list( $from, $to ) = click_source_attrib_range( [ 'days' => 30 ] );
	$stats = [];
	foreach ( click_source_attrib_link_rows( $from, $to ) as $lr ) {
		$stats[ $lr['slug'] ] = [ 'clicks' => $lr['clicks'], 'orders' => 0, 'revenue' => 0.0 ];
	}
	$days = click_source_attrib_days( $from, $to );
	if ( click_source_agg_use_table() ) {
		$combos_t = click_source_table( 'agg_combos' );
		$found    = $wpdb->get_results( $wpdb->prepare(
			"SELECT link, SUM(orders) AS orders, SUM(revenue) AS revenue
			 FROM {$combos_t}
			 WHERE day BETWEEN %s AND %s AND link <> ''
			 GROUP BY link",
			click_source_attrib_day( $from ),
			click_source_attrib_day( $to )
		) );
		foreach ( (array) $found as $row ) {
			$lk = (string) $row->link;
			if ( ! isset( $stats[ $lk ] ) ) {
				$stats[ $lk ] = [ 'clicks' => 0, 'orders' => 0, 'revenue' => 0.0 ];
			}
			$stats[ $lk ]['orders']  += (int) $row->orders;
			$stats[ $lk ]['revenue'] += (float) $row->revenue;
		}
		return $stats;
	}
	click_source_prime_agg_days( $days );
	foreach ( $days as $day ) {
		$agg = get_option( 'click_source_agg_' . $day );
		if ( ! is_array( $agg ) ) {
			continue;
		}
		foreach ( (array) ( $agg['combos'] ?? [] ) as $key => $c ) {
			$lk = click_source_agg_combo_parts( $key )[4];
			if ( '' === $lk ) {
				continue;
			}
			if ( ! isset( $stats[ $lk ] ) ) {
				$stats[ $lk ] = [ 'clicks' => 0, 'orders' => 0, 'revenue' => 0.0 ];
			}
			$stats[ $lk ]['orders']  += (int) ( $c['orders'] ?? 0 );
			$stats[ $lk ]['revenue'] += (float) ( $c['revenue'] ?? 0 );
		}
	}
	return $stats;
}

/**
 * Detect an automatic discount-rule deal (e.g. BOGO via Woo Discount Rules,
 * which tags the order items it touched with `wdr` meta keys). Coupons typed
 * at checkout are reported separately via the order's coupon codes.
 */
function click_source_attrib_order_deals_for_ids( array $order_ids ) {
	global $wpdb;
	$order_ids = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
	if ( ! $order_ids ) {
		return [];
	}
	$items        = $wpdb->prefix . 'woocommerce_order_items';
	$meta         = $wpdb->prefix . 'woocommerce_order_itemmeta';
	$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
	$like_wdr     = $wpdb->esc_like( 'wdr' ) . '%';
	$like_wdr2    = $wpdb->esc_like( '_wdr' ) . '%';
	$found        = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT oi.order_id
		 FROM {$items} oi
		 INNER JOIN {$meta} im ON im.order_item_id = oi.order_item_id
		 WHERE oi.order_id IN ($placeholders)
		   AND (im.meta_key LIKE %s OR im.meta_key LIKE %s)",
		array_merge( $order_ids, [ $like_wdr, $like_wdr2 ] )
	) );
	$map = [];
	foreach ( (array) $found as $id ) {
		$map[ (int) $id ] = 'discount-rule';
	}
	return $map;
}

function click_source_attrib_order_deal( $order ) {
	foreach ( $order->get_items() as $item ) {
		foreach ( $item->get_meta_data() as $meta ) {
			$key = (string) $meta->key;
			if ( 0 === strpos( $key, '_wdr' ) || 0 === strpos( $key, 'wdr' ) ) {
				return 'discount-rule';
			}
		}
	}
	return '';
}

/**
 * Resolve the reporting window from request params: explicit from/to dates
 * (YYYY-MM-DD) win; otherwise a rolling ?days= window (default 30, max 365).
 * Returns [ from_timestamp, to_timestamp ].
 */
function click_source_attrib_range( $params ) {
	$GLOBALS['click_source_attrib_range_clamped'] = false;
	$tz       = wp_timezone();
	$from_day = ! empty( $params['from'] ) ? sanitize_text_field( (string) $params['from'] ) : '';
	$to_day   = ! empty( $params['to'] ) ? sanitize_text_field( (string) $params['to'] ) : '';
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from_day ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to_day ) ) {
		$from_date = DateTimeImmutable::createFromFormat( '!Y-m-d', $from_day, $tz );
		$from_err  = DateTimeImmutable::getLastErrors();
		$to_date   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to_day, $tz );
		$to_err    = DateTimeImmutable::getLastErrors();
		$from_ok   = $from_date && ( ! is_array( $from_err ) || ( 0 === $from_err['warning_count'] && 0 === $from_err['error_count'] ) ) && $from_date->format( 'Y-m-d' ) === $from_day;
		$to_ok     = $to_date && ( ! is_array( $to_err ) || ( 0 === $to_err['warning_count'] && 0 === $to_err['error_count'] ) ) && $to_date->format( 'Y-m-d' ) === $to_day;
		if ( $from_ok && $to_ok && $from_date <= $to_date ) {
			$latest_to = $from_date->modify( '+' . ( CLICK_SOURCE_MAX_REPORT_DAYS - 1 ) . ' days' );
			if ( $to_date > $latest_to ) {
				$to_date = $latest_to;
				$GLOBALS['click_source_attrib_range_clamped'] = true;
			}
			return [ $from_date->getTimestamp(), $to_date->modify( '+1 day' )->getTimestamp() - 1 ];
		}
	}
	$days = ! empty( $params['days'] ) ? min( CLICK_SOURCE_MAX_REPORT_DAYS, max( 1, absint( $params['days'] ) ) ) : 30;
	// Snap rolling windows to site-local day boundaries so the same "last N days"
	// resolves identically all day — the rebuild's continue step depends on
	// the range being stable between clicks.
	$today = new DateTimeImmutable( 'today', $tz );
	return [
		$today->modify( '-' . ( $days - 1 ) . ' days' )->getTimestamp(),
		$today->modify( '+1 day' )->getTimestamp() - 1,
	];
}

function click_source_attrib_range_was_clamped() {
	return ! empty( $GLOBALS['click_source_attrib_range_clamped'] );
}

/**
 * Build one detail row for the streaming CSV export and paginated REST API.
 */
function click_source_attrib_order_row( $order, $deal = null ) {
	$created = $order->get_date_created();
	$journey = $order->get_meta( '_click_source_journey' );
	$journey = is_array( $journey ) ? array_values( $journey ) : [];
	$days_to_convert = '';
	if ( $journey && $created ) {
		$first_ts = strtotime( (string) ( ( (array) $journey[0] )['time'] ?? '' ) . ' UTC' );
		if ( $first_ts ) {
			$days_to_convert = round( max( 0, $created->getTimestamp() - $first_ts ) / DAY_IN_SECONDS, 1 );
		}
	}
	return [
		'order_id'       => $order->get_id(),
		'customer_id'    => (int) $order->get_customer_id(),
		'customer_email' => (string) $order->get_billing_email(),
		'date'           => $created ? $created->date( 'Y-m-d H:i' ) : '',
		'status'         => $order->get_status(),
		'total'          => (float) $order->get_total(),
		'coupon_codes'   => implode( '|', $order->get_coupon_codes() ),
		'discount_total' => (float) $order->get_discount_total(),
		'deal_applied'   => null !== $deal ? (string) $deal : click_source_attrib_order_deal( $order ),
		'first_channel'  => (string) $order->get_meta( '_click_source_first_channel' ),
		'first_campaign' => (string) $order->get_meta( '_click_source_first_campaign' ),
		'first_outreach' => (string) $order->get_meta( '_click_source_first_medium' ),
		'last_channel'   => (string) $order->get_meta( '_click_source_last_channel' ),
		'last_campaign'  => (string) $order->get_meta( '_click_source_last_campaign' ),
		'last_outreach'  => (string) $order->get_meta( '_click_source_last_medium' ),
		'last_execution' => (string) $order->get_meta( '_click_source_last_creative' ),
		'last_link'      => (string) $order->get_meta( '_click_source_last_link' ),
		'touches'        => count( $journey ),
		'days_to_convert' => $days_to_convert,
		'journey'        => wp_json_encode( $journey ),
	];
}

function click_source_attrib_tree_dims( $tree ) {
	if ( 'Channel' === $tree ) {
		return [ 'channel', 'campaign', 'medium', 'creative' ];
	}
	if ( 'Campaign' === $tree ) {
		return [ 'campaign', 'medium', 'creative' ];
	}
	if ( 'Outreach' === $tree ) {
		return [ 'medium', 'creative' ];
	}
	return [];
}

function click_source_attrib_meta_for_dim( $dim ) {
	$map = [
		'channel'  => '_click_source_ch',
		'medium'   => '_click_source_md',
		'campaign' => '_click_source_cmp',
		'creative' => '_click_source_cr',
	];
	return $map[ $dim ] ?? '';
}

function click_source_attrib_report_branch_clicks( $from_day, $to_day, $dims, $path, $next ) {
	global $wpdb;
	if ( ! click_source_clicks_use_table() ) {
		return [];
	}
	$clicks_t = click_source_table( 'clicks' );
	$joins    = [];
	$args     = [];
	$alias    = 0;
	foreach ( $path as $i => $value ) {
		$key = click_source_attrib_meta_for_dim( $dims[ $i ] );
		if ( ! $key ) {
			return [];
		}
		$a       = 'pm' . $alias++;
		$joins[] = "INNER JOIN {$wpdb->postmeta} {$a} ON {$a}.post_id = c.link_id AND {$a}.meta_key = %s AND {$a}.meta_value = %s";
		$args[]  = $key;
		$args[]  = $value;
	}
	$next_key = click_source_attrib_meta_for_dim( $next );
	if ( ! $next_key ) {
		return [];
	}
	$n       = 'pmn';
	$joins[] = "INNER JOIN {$wpdb->postmeta} {$n} ON {$n}.post_id = c.link_id AND {$n}.meta_key = %s AND {$n}.meta_value <> ''";
	$args[]  = $next_key;
	$sql     = "SELECT {$n}.meta_value AS name, SUM(c.clicks) AS clicks
		 FROM {$clicks_t} c
		 " . implode( "\n", $joins ) . "
		 WHERE c.day BETWEEN %s AND %s
		 GROUP BY {$n}.meta_value";
	$args[]  = $from_day;
	$args[]  = $to_day;
	$out     = [];
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ) ) as $row ) {
		$out[ (string) $row->name ] = (int) $row->clicks;
	}
	return $out;
}

function click_source_attrib_report_branch_html( $from, $to, $tree, $path ) {
	global $wpdb;
	$dims = click_source_attrib_tree_dims( $tree );
	$path = array_values( array_map( 'strval', (array) $path ) );
	if ( ! $dims || count( $path ) >= count( $dims ) || ! click_source_agg_use_table() ) {
		return '<p class="description">No further breakdown.</p>';
	}
	$next     = $dims[ count( $path ) ];
	$from_day = click_source_attrib_sql_day( $from );
	$to_day   = click_source_attrib_sql_day( $to );
	$combos_t = click_source_table( 'agg_combos' );
	$where    = [ 'day BETWEEN %s AND %s' ];
	$args     = [ $from_day, $to_day ];
	foreach ( $path as $i => $value ) {
		$where[] = '`' . $dims[ $i ] . '` = %s';
		$args[]  = $value;
	}
	$where[] = '`' . $next . '` <> \'\'';
	$limit   = (int) CLICK_SOURCE_MAX_BRANCH_ROWS;
	$args[]  = $limit + 1;
	$sql     = "SELECT `{$next}` AS name, SUM(orders) AS orders, SUM(revenue) AS revenue
		 FROM {$combos_t}
		 WHERE " . implode( ' AND ', $where ) . "
		 GROUP BY `{$next}`
		 ORDER BY revenue DESC
		 LIMIT %d";
	$found   = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
	$clicks  = click_source_attrib_report_branch_clicks( $from_day, $to_day, $dims, $path, $next );
	$deeper  = count( $path ) + 1 < count( $dims );
	$html    = '';
	$n       = 0;
	foreach ( (array) $found as $row ) {
		$n++;
		if ( $n > $limit ) {
			$html .= '<p class="description">Showing top ' . $limit . ' rows.</p>';
			break;
		}
		$name          = (string) $row->name;
		$orders        = (int) $row->orders;
		$revenue       = (float) $row->revenue;
		$click_n       = (int) ( $clicks[ $name ] ?? 0 );
		$rate          = $click_n > 0 ? round( 100 * $orders / $click_n, 1 ) . '%' : '—';
		$aov           = $orders > 0 ? wp_kses_post( wc_price( $revenue / $orders ) ) : '—';
		$line          = '<strong>' . esc_html( $name ) . '</strong> &mdash; ' . ( $click_n ? $click_n . ' clicks' : 'clicks &mdash;' )
			. ' &middot; direct ' . $orders . ' / ' . wp_kses_post( wc_price( $revenue ) ) . ' / ' . esc_html( $rate )
			. ' &middot; AOV ' . $aov;
		if ( $deeper ) {
			$child_path = array_merge( $path, [ $name ] );
			$html      .= '<details class="click-source-branch" data-tree="' . esc_attr( $tree ) . '" data-path="' . esc_attr( wp_json_encode( $child_path ) ) . '" style="margin:2px 0">';
			$html      .= '<summary style="cursor:pointer">' . $line . '</summary>';
			$html      .= '<div class="click-source-branch-body" data-loaded="0" style="margin-left:18px"></div></details>';
		} else {
			$html .= '<div style="margin:2px 0 2px 14px">' . $line . '</div>';
		}
	}
	return $html ?: '<p class="description">No further breakdown.</p>';
}

add_action( 'wp_ajax_click_source_report_branch', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_report_branch' );
	$tree = sanitize_text_field( wp_unslash( $_POST['tree'] ?? '' ) );
	$path = json_decode( wp_unslash( $_POST['path'] ?? '[]' ), true );
	$path = is_array( $path ) ? array_map( 'sanitize_text_field', $path ) : [];
	$from = sanitize_text_field( wp_unslash( $_POST['from'] ?? '' ) );
	$to   = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
		wp_send_json_error( 'Invalid range.' );
	}
	wp_send_json_success( [
		'html' => click_source_attrib_report_branch_html( $from, $to, $tree, $path ),
	] );
} );

function click_source_attrib_render_report() {
	list( $from, $to ) = click_source_attrib_range( $_GET );
	$lazy        = click_source_agg_use_table();
	$data        = click_source_attrib_collect_agg( $from, $to, ! $lazy );
	$custom      = ! empty( $_GET['from'] ) && ! empty( $_GET['to'] );
	$active_days = $custom ? 0 : ( ! empty( $_GET['days'] ) ? min( CLICK_SOURCE_MAX_REPORT_DAYS, max( 1, absint( $_GET['days'] ) ) ) : 30 );

	echo '<div class="wrap" id="click-source-report" data-branch-nonce="' . esc_attr( wp_create_nonce( 'click_source_report_branch' ) ) . '" data-from="' . esc_attr( $data['from'] ) . '" data-to="' . esc_attr( $data['to'] ) . '"><h1>Attribution Report</h1>';

	if ( click_source_attrib_range_was_clamped() ) {
		echo '<div class="notice notice-warning"><p>Custom report ranges are limited to 365 days. The displayed end date was capped accordingly.</p></div>';
	}

	echo '<p>';
	foreach ( [ 7, 30, 90, 180, 365 ] as $option ) {
		$url = admin_url( 'edit.php?post_type=click_source_link&page=click-source-report&days=' . $option );
		echo $option === $active_days
			? '<strong>Last ' . (int) $option . ' days</strong> &nbsp;'
			: '<a href="' . esc_url( $url ) . '">Last ' . (int) $option . ' days</a> &nbsp;';
	}
	echo '</p>';

	echo '<form method="get" style="margin:8px 0">';
	echo '<input type="hidden" name="post_type" value="click_source_link">';
	echo '<input type="hidden" name="page" value="click-source-report">';
	echo 'From <input type="date" name="from" value="' . esc_attr( $custom ? $data['from'] : '' ) . '"> ';
	echo 'To <input type="date" name="to" value="' . esc_attr( $custom ? $data['to'] : '' ) . '"> ';
	echo '<button class="button">Apply range</button> ';
	echo '<button type="button" class="button" id="click-source-export-orders"'
		. ' data-nonce="' . esc_attr( wp_create_nonce( 'click_source_export_step' ) ) . '"'
		. ' data-days="' . esc_attr( $custom ? '' : (string) $active_days ) . '"'
		. ' data-from="' . esc_attr( $custom ? $data['from'] : '' ) . '"'
		. ' data-to="' . esc_attr( $custom ? $data['to'] : '' ) . '">Export orders CSV</button> ';
	$summary_args = array_filter( [
		'action' => 'click_source_export_summary',
		'days'   => $custom ? '' : $active_days,
		'from'   => $custom ? $data['from'] : '',
		'to'     => $custom ? $data['to'] : '',
	] );
	$summary = wp_nonce_url( add_query_arg( $summary_args, admin_url( 'admin-post.php' ) ), 'click_source_export_summary' );
	echo '<a class="button" href="' . esc_url( $summary ) . '">Export summary CSV</a> ';
	echo '<button type="button" class="button" id="click-source-rebuild"'
		. ' data-nonce="' . esc_attr( wp_create_nonce( 'click_source_rebuild_step' ) ) . '"'
		. ' data-days="' . esc_attr( $custom ? '' : (string) $active_days ) . '"'
		. ' data-from="' . esc_attr( $custom ? $data['from'] : '' ) . '"'
		. ' data-to="' . esc_attr( $custom ? $data['to'] : '' ) . '">Rebuild data</button>';
	echo '</form>';

	echo '<p>Showing <strong>' . esc_html( $data['from'] ) . '</strong> to <strong>' . esc_html( $data['to'] ) . '</strong> &middot; '
		. '<strong>' . (int) $data['tracked']['orders'] . '</strong> direct orders (' . wp_kses_post( wc_price( $data['tracked']['revenue'] ) ) . ') &middot; '
		. (int) $data['untracked']['orders'] . ' untracked orders (' . wp_kses_post( wc_price( $data['untracked']['revenue'] ) ) . ')</p>';

	echo '<p class="description">AOV is revenue divided by orders; conversion rate is orders divided by tracked-link clicks.</p>';
	if ( ! empty( $data['group_truncated'] ) ) {
		echo '<div class="notice notice-info"><p>Showing the top ' . (int) CLICK_SOURCE_MAX_GROUP_VALUES . ' values in some dimensions. Expand a row for the rest of that path, or export the summary CSV for the same top slice.</p></div>';
	}

	// Breakdown branch renderer for direct attribution (legacy option store only).
	$render_branch = function ( $nodes, $depth ) use ( &$render_branch ) {
		uasort( $nodes, function ( $a, $b ) {
			return (float) $b['direct_revenue'] <=> (float) $a['direct_revenue'];
		} );
		foreach ( $nodes as $name => $node ) {
			$clicks        = (int) ( $node['clicks'] ?? 0 );
			$direct_orders = (int) ( $node['direct_orders'] ?? $node['orders'] ?? 0 );
			$average_order = $direct_orders > 0 ? (float) ( $node['direct_revenue'] ?? $node['revenue'] ?? 0 ) / $direct_orders : null;
			$direct_rate   = $clicks > 0 ? round( 100 * $direct_orders / $clicks, 1 ) . '%' : '—';
			$line   = '<strong>' . esc_html( $name ) . '</strong> &mdash; ' . ( $clicks ? $clicks . ' clicks' : 'clicks &mdash;' )
				. ' &middot; direct ' . $direct_orders . ' / ' . wp_kses_post( wc_price( (float) ( $node['direct_revenue'] ?? $node['revenue'] ?? 0 ) ) ) . ' / ' . esc_html( $direct_rate )
				. ' &middot; AOV ' . ( null === $average_order ? '—' : wp_kses_post( wc_price( $average_order ) ) );
			if ( ! empty( $node['children'] ) ) {
				echo '<details style="margin:2px 0 2px ' . (int) ( $depth * 18 ) . 'px"><summary style="cursor:pointer">' . $line . '</summary>';
				$render_branch( $node['children'], $depth + 1 );
				echo '</details>';
			} else {
				echo '<div style="margin:2px 0 2px ' . (int) ( $depth * 18 + 14 ) . 'px">' . $line . '</div>';
			}
		}
	};

	foreach ( $data['groups'] as $label => $rows ) {
		if ( ! $rows ) {
			continue;
		}
		echo '<details class="click-source-report-section" style="margin:14px 0;border:1px solid #c3c4c7;background:#fff">';
		echo '<summary style="cursor:pointer;padding:12px 14px"><span style="font-size:1.3em;font-weight:600">By ' . esc_html( $label ) . '</span>'
			. ' <span style="color:#646970;margin-left:8px">(' . count( $rows ) . ' values)</span></summary>';
		echo '<div style="padding:0 14px 14px">';
		echo '<div class="click-source-tools" style="margin:4px 0;display:flex;gap:6px;align-items:center;flex-wrap:wrap">';
		echo '<input type="search" placeholder="Filter… (comma = multiple)" style="max-width:280px">';
		echo '<button type="button" class="button cs-hide">Hide selected</button>';
		echo '<button type="button" class="button cs-only">Show only selected</button>';
		echo '<button type="button" class="button cs-reset">Reset</button>';
		echo '</div>';
		echo '<div style="overflow-x:auto"><table class="widefat striped" style="min-width:900px"><thead><tr>';
		echo '<th style="width:24px"></th><th>' . esc_html( $label ) . '</th><th>Clicks</th><th>Direct orders</th><th>Direct conv. rate</th><th>AOV</th><th>Direct revenue</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $value => $row ) {
			$clicks          = (int) ( $row['clicks'] ?? 0 );
			$direct_orders   = (int) ( $row['direct_orders'] ?? $row['orders'] ?? 0 );
			$direct_revenue  = (float) ( $row['direct_revenue'] ?? $row['revenue'] ?? 0 );
			$direct_rate     = $clicks > 0 ? round( 100 * $direct_orders / $clicks, 1 ) . '%' : '—';
			$can_expand      = in_array( $label, [ 'Channel', 'Campaign', 'Outreach' ], true );
			$branch          = ( ! $lazy && ! empty( $data['trees'][ $label ][ $value ]['children'] ) )
				? $data['trees'][ $label ][ $value ]['children']
				: null;
			echo '<tr><td><input type="checkbox" class="click-source-check"></td><td>';
			if ( $lazy ? $can_expand : $branch ) {
				echo '<button type="button" class="click-source-toggle" title="Expand breakdown" style="background:none;border:none;cursor:pointer;padding:0 6px 0 0"'
					. ( $lazy ? ' data-tree="' . esc_attr( $label ) . '" data-path="' . esc_attr( wp_json_encode( [ (string) $value ] ) ) . '"' : '' )
					. '>&#9656;</button>';
			}
			$average_order = $direct_orders > 0 ? wp_kses_post( wc_price( $direct_revenue / $direct_orders ) ) : '—';
			echo esc_html( $value ) . '</td><td>' . ( $clicks ? $clicks : '—' ) . '</td><td>' . $direct_orders . '</td><td>'
				. esc_html( $direct_rate ) . '</td><td>' . $average_order . '</td><td>' . wp_kses_post( wc_price( $direct_revenue ) ) . '</td></tr>';
			if ( $lazy ? $can_expand : $branch ) {
				echo '<tr class="click-source-exp" style="display:none"><td colspan="7" style="background:#fafafa;padding:8px 12px 8px 30px">';
				if ( $branch ) {
					$render_branch( $branch, 0 );
				} else {
					echo '<div class="click-source-branch-slot" data-loaded="0">Loading&hellip;</div>';
				}
				echo '</td></tr>';
			}
		}
		echo '</tbody></table></div>';
		echo '</div></details>';
	}

	echo '<script>
	(function(){
		var root = document.getElementById("click-source-report");
		var ajaxUrl = ' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ';
		function loadBranch(slot, tree, path, done) {
			if (slot.dataset.loaded === "1") { if (done) done(); return; }
			var body = new FormData();
			body.append("action", "click_source_report_branch");
			body.append("_wpnonce", root.getAttribute("data-branch-nonce"));
			body.append("from", root.getAttribute("data-from"));
			body.append("to", root.getAttribute("data-to"));
			body.append("tree", tree);
			body.append("path", JSON.stringify(path));
			fetch(ajaxUrl, { method: "POST", credentials: "same-origin", body: body }).then(function(r){ return r.json(); }).then(function(res){
				slot.innerHTML = (res && res.success && res.data && res.data.html) ? res.data.html : "<p>Could not load breakdown.</p>";
				slot.dataset.loaded = "1";
				bindNested(slot);
				if (done) done();
			}).catch(function(){
				slot.innerHTML = "<p>Could not load breakdown.</p>";
				if (done) done();
			});
		}
		function bindNested(scope) {
			scope.querySelectorAll("details.click-source-branch").forEach(function(d){
				if (d.dataset.bound) { return; }
				d.dataset.bound = "1";
				d.addEventListener("toggle", function(){
					if (!d.open) { return; }
					var inner = d.querySelector(".click-source-branch-body");
					if (!inner) { return; }
					var tree = d.getAttribute("data-tree");
					var path = [];
					try { path = JSON.parse(d.getAttribute("data-path") || "[]"); } catch(e) {}
					loadBranch(inner, tree, path);
				});
			});
		}
		document.querySelectorAll(".click-source-toggle").forEach(function (btn) {
			btn.addEventListener("click", function () {
				var exp = btn.closest("tr").nextElementSibling;
				if (!exp || !exp.classList.contains("click-source-exp")) { return; }
				var open = exp.style.display !== "none";
				if (open) {
					exp.style.display = "none";
					btn.textContent = "▸";
					return;
				}
				exp.style.display = "";
				btn.textContent = "▾";
				var slot = exp.querySelector(".click-source-branch-slot");
				if (!slot) { return; }
				var tree = btn.getAttribute("data-tree");
				var path = [];
				try { path = JSON.parse(btn.getAttribute("data-path") || "[]"); } catch(e) {}
				if (tree) { loadBranch(slot, tree, path); }
			});
		});
	})();
	document.querySelectorAll(".click-source-tools").forEach(function (bar) {
		var next = bar.nextElementSibling;
		var table = next && next.tagName === "TABLE" ? next : (next ? next.querySelector("table") : null);
		if (!table || table.tagName !== "TABLE") { return; }
		var inp = bar.querySelector("input[type=search]");
		function rows() {
			return Array.prototype.slice.call(table.querySelectorAll("tbody tr")).filter(function (tr) {
				return !tr.classList.contains("click-source-exp");
			});
		}
		function apply() {
			var terms = inp.value.toLowerCase().split(",").map(function (s) { return s.trim(); }).filter(Boolean);
			rows().forEach(function (tr) {
				var name = tr.cells[1].textContent.toLowerCase();
				var matches = !terms.length || terms.some(function (t) { return name.indexOf(t) !== -1; });
				var show = matches && tr.dataset.mmhide !== "1";
				tr.style.display = show ? "" : "none";
				var exp = tr.nextElementSibling;
				if (exp && exp.classList.contains("click-source-exp")) { exp.style.display = "none"; }
			});
			table.querySelectorAll(".click-source-toggle").forEach(function (b) { b.textContent = "▸"; });
		}
		inp.addEventListener("input", apply);
		bar.querySelector(".cs-hide").addEventListener("click", function () {
			rows().forEach(function (tr) {
				var cb = tr.querySelector(".click-source-check");
				if (cb && cb.checked) { tr.dataset.mmhide = "1"; cb.checked = false; }
			});
			apply();
		});
		bar.querySelector(".cs-only").addEventListener("click", function () {
			var selected=rows().filter(function(tr){var cb=tr.querySelector(".click-source-check");return cb&&cb.checked;});
			if(!selected.length){return;}
			rows().forEach(function (tr) {
				var cb = tr.querySelector(".click-source-check");
				if (!cb || !cb.checked) { tr.dataset.mmhide = "1"; }
			});
			apply();
		});
		bar.querySelector(".cs-reset").addEventListener("click", function () {
			rows().forEach(function (tr) {
				delete tr.dataset.mmhide;
				var cb = tr.querySelector(".click-source-check");
				if (cb) { cb.checked = false; }
			});
			apply();
		});
	});
	var expBtn = document.getElementById("click-source-export-orders");
	if (expBtn) {
		expBtn.addEventListener("click", function () {
			expBtn.disabled = true;
			expBtn.textContent = "Exporting…";
			var token = "";
			function step() {
				var fd = new FormData();
				fd.append("action", "click_source_export_step");
				fd.append("_ajax_nonce", expBtn.dataset.nonce);
				fd.append("days", expBtn.dataset.days || "");
				fd.append("from", expBtn.dataset.from || "");
				fd.append("to", expBtn.dataset.to || "");
				fd.append("token", token);
				fetch(ajaxurl, { method: "POST", credentials: "same-origin", body: fd })
					.then(function (r) {
						return r.text().then(function (text) {
							var json;
							try { json = JSON.parse(text); }
							catch (e) { throw new Error("Server returned HTTP " + r.status + ": " + text.slice(0, 300)); }
							if (!r.ok) { throw new Error(json && json.data ? json.data : "HTTP " + r.status); }
							return json;
						});
					})
					.then(function (res) {
						if (!res || !res.success) { throw new Error(res && res.data ? res.data : "export failed"); }
						token = res.data.token;
						if (res.data.done) {
							expBtn.textContent = "Export orders CSV";
							expBtn.disabled = false;
							window.location = res.data.url;
						} else {
							expBtn.textContent = "Exporting… " + res.data.pos + " / " + res.data.total;
							step();
						}
					})
					.catch(function (error) {
						expBtn.textContent = "Export failed — click to retry";
						expBtn.title = error.message || "Export failed";
						expBtn.disabled = false;
						window.alert("Order export failed:\n" + (error.message || "Unknown server error"));
					});
			}
			step();
		});
	}
	var rbBtn = document.getElementById("click-source-rebuild");
	if (rbBtn) {
		rbBtn.addEventListener("click", function () {
			rbBtn.disabled = true;
			rbBtn.textContent = "Rebuilding…";
			function step() {
				var fd = new FormData();
				fd.append("action", "click_source_rebuild_step");
				fd.append("_ajax_nonce", rbBtn.dataset.nonce);
				fd.append("days", rbBtn.dataset.days || "");
				fd.append("from", rbBtn.dataset.from || "");
				fd.append("to", rbBtn.dataset.to || "");
				fetch(ajaxurl, { method: "POST", credentials: "same-origin", body: fd })
					.then(function (r) {
						return r.text().then(function (text) {
							var json;
							try { json = JSON.parse(text); }
							catch (e) { throw new Error("Server returned HTTP " + r.status + ": " + text.slice(0, 300)); }
							if (!r.ok) { throw new Error(json && json.data ? json.data : "HTTP " + r.status); }
							return json;
						});
					})
					.then(function (res) {
						if (!res || !res.success) { throw new Error(res && res.data ? res.data : "rebuild failed"); }
						if (res.data.done) {
							rbBtn.textContent = "Rebuild complete — refreshing…";
							window.location.reload();
						} else {
							rbBtn.textContent = res.data.phase === "reset"
								? "Preparing report data…"
								: "Rebuilding… " + res.data.processed + " orders";
							step();
						}
					})
					.catch(function (error) {
						rbBtn.textContent = "Rebuild interrupted — click to resume";
						rbBtn.title = error.message || "Rebuild interrupted";
						rbBtn.disabled = false;
						window.alert("Report rebuild interrupted:\n" + (error.message || "Unknown server error"));
					});
			}
			step();
		});
	}
	</script>';
	echo '<p style="color:#666">Direct means cookie-based last-touch attribution.</p>';
	echo '</div>';
}

/**
 * 7) CSV export — the "Export orders CSV" button on the report page.
 *    One row per order in the selected window, attribution columns included.
 */
/**
 * The host kills long admin requests, so the orders export is built in short
 * AJAX steps (~12s each): step 1 collects the matching order IDs and starts a
 * encrypted file in uploads; each step appends encrypted CSV records. The key
 * exists only in the authenticated, user-bound transient. Download decrypts
 * while streaming and then deletes the file.
 */
function click_source_export_deny_htaccess() {
	return "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
}

function click_source_export_purge_bins( $dir ) {
	foreach ( (array) glob( trailingslashit( $dir ) . '*.bin' ) as $file ) {
		if ( ! is_file( $file ) ) {
			continue;
		}
		if ( '.aud.bin' === substr( $file, -8 ) ) {
			@unlink( $file );
			continue;
		}
		$token = basename( $file, '.bin' );
		if ( ! preg_match( '/^[a-f0-9]+$/', $token ) ) {
			continue;
		}
		if ( get_transient( 'click_source_exp_' . $token ) ) {
			continue;
		}
		if ( filemtime( $file ) < time() - 2 * HOUR_IN_SECONDS ) {
			@unlink( $file );
		}
	}
}

function click_source_export_dir() {
	$upload = wp_upload_dir();
	if ( ! empty( $upload['error'] ) ) {
		return '';
	}
	$dir = trailingslashit( $upload['basedir'] ) . 'click-source-exports';
	if ( ! is_dir( $dir ) ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
	}
	$ht = $dir . '/.htaccess';
	if ( ! is_file( $ht ) || false === strpos( (string) file_get_contents( $ht ), 'mod_authz_core' ) ) {
		@file_put_contents( $ht, click_source_export_deny_htaccess() );
	}
	if ( ! is_file( $dir . '/index.html' ) ) {
		@file_put_contents( $dir . '/index.html', '' );
	}
	if ( ! is_file( $dir . '/web.config' ) ) {
		@file_put_contents( $dir . '/web.config', "<?xml version=\"1.0\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>" );
	}
	click_source_export_purge_bins( $dir );
	return $dir;
}

add_action( 'click_source_export_cleanup', function () {
	$upload = wp_upload_dir();
	$dir    = empty( $upload['error'] ) ? trailingslashit( $upload['basedir'] ) . 'click-source-exports' : '';
	if ( $dir && is_dir( $dir ) ) {
		click_source_export_purge_bins( $dir );
	}
	global $wpdb;
	$cutoff = ( new DateTimeImmutable( 'today', wp_timezone() ) )
		->modify( '-' . ( CLICK_SOURCE_MAX_REPORT_DAYS + 30 ) . ' days' )
		->format( 'Y-m-d' );
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE %s
		   AND CHAR_LENGTH(option_name) = 22
		   AND SUBSTRING(option_name, 13) < %s",
		$wpdb->esc_like( 'click_source_agg_' ) . '%',
		$cutoff
	) );
	if ( click_source_clicks_use_table() ) {
		$clicks = click_source_table( 'clicks' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$clicks} WHERE day < %s", $cutoff ) );
	}
	if ( '1' === (string) get_option( 'click_source_schema_edge', '' ) ) {
		$edge_clicks = click_source_table( 'edge_clicks' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$edge_clicks} WHERE day < %s", $cutoff ) );
	}
	if ( click_source_agg_use_table() ) {
		$days_t   = click_source_table( 'agg_days' );
		$combos_t = click_source_table( 'agg_combos' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$days_t} WHERE day < %s", $cutoff ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$combos_t} WHERE day < %s", $cutoff ) );
	}
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'click_source_export_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'click_source_export_cleanup' );
	}
	if ( '1' === (string) get_option( 'click_source_schema_clicks', '' )
		&& ( '1' !== (string) get_option( 'click_source_clicks_migrate_done', '' )
			|| '1' !== (string) get_option( 'click_source_schema_agg', '' ) )
		&& ! wp_next_scheduled( 'click_source_schema_migrate' ) ) {
		wp_schedule_event( time() + 60, 'hourly', 'click_source_schema_migrate' );
	}
	if ( wp_next_scheduled( 'click_source_audience_backfill_cron' ) ) {
		wp_clear_scheduled_hook( 'click_source_audience_backfill_cron' );
	}
} );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'click_source_export_cleanup' );
	wp_clear_scheduled_hook( 'click_source_audience_backfill_cron' );
	wp_clear_scheduled_hook( 'click_source_drain_click_misses' );
	wp_clear_scheduled_hook( 'click_source_retry_agg_sync' );
	wp_clear_scheduled_hook( 'click_source_schema_migrate' );
	wp_clear_scheduled_hook( 'click_source_edge_process_outbox' );
	wp_clear_scheduled_hook( 'click_source_edge_reconcile_links' );
	wp_clear_scheduled_hook( 'click_source_edge_import_clicks' );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'click_source_audience_backfill_cron', [], CLICK_SOURCE_AS_GROUP );
		as_unschedule_all_actions( 'click_source_drain_click_misses' );
		as_unschedule_all_actions( 'click_source_retry_agg_sync' );
		as_unschedule_all_actions( 'click_source_edge_process_outbox' );
		as_unschedule_all_actions( 'click_source_edge_reconcile_links' );
		as_unschedule_all_actions( 'click_source_edge_import_clicks' );
	}
	delete_option( 'click_source_go_rewrite_version' );
	flush_rewrite_rules( false );
} );

const CLICK_SOURCE_EXPORT_COLUMNS = [ 'order_id', 'customer_id', 'customer_email', 'date', 'status', 'total', 'coupon_codes', 'discount_total', 'deal_applied', 'first_channel', 'first_campaign', 'first_outreach', 'last_channel', 'last_campaign', 'last_outreach', 'last_execution', 'last_link', 'touches', 'days_to_convert', 'journey' ];

function click_source_export_csv_line( $values ) {
	$stream = fopen( 'php://temp', 'w+' );
	if ( ! $stream || false === fputcsv( $stream, $values ) ) {
		if ( is_resource( $stream ) ) {
			fclose( $stream );
		}
		return false;
	}
	rewind( $stream );
	$line = stream_get_contents( $stream );
	fclose( $stream );
	return $line;
}

function click_source_export_encrypt_line( $line, $key ) {
	$nonce = random_bytes( 12 );
	$tag   = '';
	$data  = openssl_encrypt( $line, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );
	if ( false === $data ) {
		return false;
	}
	return base64_encode( $nonce . $tag . $data ) . "\n";
}

function click_source_export_decrypt_line( $record, $key ) {
	$raw = base64_decode( trim( $record ), true );
	if ( false === $raw || strlen( $raw ) < 29 ) {
		return false;
	}
	$nonce = substr( $raw, 0, 12 );
	$tag   = substr( $raw, 12, 16 );
	return openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );
}

function click_source_export_write_all( $fh, $data ) {
	$length = strlen( $data );
	$offset = 0;
	while ( $offset < $length ) {
		$written = fwrite( $fh, substr( $data, $offset ) );
		if ( false === $written || 0 === $written ) {
			return false;
		}
		$offset += $written;
	}
	return true;
}

function click_source_export_abort( $dir, $token ) {
	if ( $dir && $token ) {
		@unlink( $dir . '/' . $token . '.bin' );
	}
	delete_transient( 'click_source_exp_' . $token );
}

function click_source_export_store_state( $token, $state ) {
	set_transient( 'click_source_exp_' . $token, $state, HOUR_IN_SECONDS );
	return $state == get_transient( 'click_source_exp_' . $token );
}

/**
 * Stable ID-cursor query for export pagination. Offset pagination can skip or
 * duplicate orders when statuses change between AJAX requests.
 */
function click_source_counted_order_ids_after( $after_id, $max_id, $from, $to, $limit ) {
	global $wpdb;
	$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	if ( $hpos ) {
		$table     = $wpdb->prefix . 'wc_orders';
		$id_col    = 'id';
		$status_col = 'status';
		$date_col  = 'date_created_gmt';
		$type_sql  = "AND type = 'shop_order'";
		$from_date = gmdate( 'Y-m-d H:i:s', $from );
		$to_date   = gmdate( 'Y-m-d H:i:s', $to );
	} else {
		$table     = $wpdb->posts;
		$id_col    = 'ID';
		$status_col = 'post_status';
		$date_col  = 'post_date';
		$type_sql  = "AND post_type = 'shop_order'";
		$from_date = wp_date( 'Y-m-d H:i:s', $from, wp_timezone() );
		$to_date   = wp_date( 'Y-m-d H:i:s', $to, wp_timezone() );
	}
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT {$id_col} FROM {$table}
		WHERE {$id_col} > %d AND {$id_col} <= %d
		AND {$status_col} IN ('wc-processing','wc-completed') {$type_sql}
		AND {$date_col} BETWEEN %s AND %s
		ORDER BY {$id_col} ASC LIMIT %d",
		$after_id,
		$max_id,
		$from_date,
		$to_date,
		$limit
	) );
	if ( $wpdb->last_error ) {
		return new WP_Error( 'export_query_failed', 'Could not query export order IDs.' );
	}
	return array_map( 'intval', $ids );
}

function click_source_counted_order_bounds( $from, $to ) {
	global $wpdb;
	$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	if ( $hpos ) {
		$table      = $wpdb->prefix . 'wc_orders';
		$id_col     = 'id';
		$status_col = 'status';
		$date_col   = 'date_created_gmt';
		$type_sql   = "AND type = 'shop_order'";
		$from_date  = gmdate( 'Y-m-d H:i:s', $from );
		$to_date    = gmdate( 'Y-m-d H:i:s', $to );
	} else {
		$table      = $wpdb->posts;
		$id_col     = 'ID';
		$status_col = 'post_status';
		$date_col   = 'post_date';
		$type_sql   = "AND post_type = 'shop_order'";
		$from_date  = wp_date( 'Y-m-d H:i:s', $from, wp_timezone() );
		$to_date    = wp_date( 'Y-m-d H:i:s', $to, wp_timezone() );
	}
	$bounds = $wpdb->get_row( $wpdb->prepare(
		"SELECT COUNT(*) AS total, MAX({$id_col}) AS max_id FROM {$table}
		WHERE {$status_col} IN ('wc-processing','wc-completed') {$type_sql}
		AND {$date_col} BETWEEN %s AND %s",
		$from_date,
		$to_date
	), ARRAY_A );
	if ( $wpdb->last_error || ! is_array( $bounds ) ) {
		return new WP_Error( 'export_count_failed', 'Could not count export orders.' );
	}
	return [ 'total' => (int) $bounds['total'], 'max_id' => (int) $bounds['max_id'] ];
}

add_action( 'wp_ajax_click_source_export_step', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( 'Not allowed.' );
	}
	check_ajax_referer( 'click_source_export_step' );
	if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
		wp_send_json_error( 'Secure export requires the PHP OpenSSL extension with AES-256-GCM.' );
	}

	$dir   = click_source_export_dir();
	$token = isset( $_POST['token'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['token'] ) ) : '';
	if ( ! $dir ) {
		wp_send_json_error( 'Could not create the secure export directory.' );
	}

	if ( ! $token ) {
		list( $from, $to ) = click_source_attrib_range( $_POST );
		if ( click_source_attrib_range_was_clamped() ) {
			wp_send_json_error( 'Custom export ranges are limited to 365 days.' );
		}
		$token = bin2hex( random_bytes( 16 ) );
		$key   = random_bytes( 32 );
		$bounds = click_source_counted_order_bounds( $from, $to );
		if ( is_wp_error( $bounds ) ) {
			wp_send_json_error( $bounds->get_error_message() );
		}
		$initial_state = [
			'pos'      => 0,
			'total'    => (int) $bounds['total'],
			'batch_size' => 25,
			'last_id'  => 0,
			'max_id'   => (int) $bounds['max_id'],
			'from'     => $from,
			'to'       => $to,
			'user'     => get_current_user_id(),
			'key'      => base64_encode( $key ),
			'records'  => 1,
			'complete' => false,
		];
		$header = click_source_export_csv_line( CLICK_SOURCE_EXPORT_COLUMNS );
		$record = false !== $header ? click_source_export_encrypt_line( $header, $key ) : false;
		$bytes  = false !== $record ? file_put_contents( $dir . '/' . $token . '.bin', $record, LOCK_EX ) : false;
		if ( false === $record || strlen( $record ) !== $bytes ) {
			click_source_export_abort( $dir, $token );
			wp_send_json_error( 'Could not initialize the encrypted export.' );
		}
		if ( ! click_source_export_store_state( $token, $initial_state ) ) {
			click_source_export_abort( $dir, $token );
			wp_send_json_error( 'Could not persist the export session.' );
		}
	}

	$export_lock = click_source_agg_lock( 'export_' . $token, 1, 20 );
	if ( ! $export_lock ) {
		wp_send_json_error( 'Another export step is already running — retry shortly.' );
	}
	register_shutdown_function( 'click_source_agg_unlock', $export_lock );
	$state = get_transient( 'click_source_exp_' . $token );
	if ( ! is_array( $state ) ) {
		wp_send_json_error( 'Export session expired — click Export again.' );
	}
	if ( (int) ( $state['user'] ?? 0 ) !== get_current_user_id() ) {
		wp_send_json_error( 'This export belongs to another user.' );
	}
	$key = base64_decode( (string) ( $state['key'] ?? '' ), true );
	if ( false === $key || 32 !== strlen( $key ) ) {
		wp_send_json_error( 'Export encryption key is unavailable — start again.' );
	}
	$batch_size = (int) ( $state['batch_size'] ?? 25 );
	if ( $batch_size < 1 || $batch_size > 200 ) {
		click_source_export_abort( $dir, $token );
		wp_send_json_error( 'This export used an older format — click Export again.' );
	}

	$total = (int) $state['total'];
	$pos   = (int) $state['pos'];
	$fh    = fopen( $dir . '/' . $token . '.bin', 'ab' );
	if ( ! $fh ) {
		wp_send_json_error( 'Could not append to the encrypted export.' );
	}
	if ( ! flock( $fh, LOCK_EX ) ) {
		fclose( $fh );
		wp_send_json_error( 'Could not lock the encrypted export file.' );
	}
	$started = microtime( true );
	$budget  = (float) apply_filters( 'click_source_export_step_budget', 10.0 );
	while ( $pos < $total && ( microtime( true ) - $started ) < $budget ) {
		$ids = click_source_counted_order_ids_after(
			(int) ( $state['last_id'] ?? 0 ),
			(int) ( $state['max_id'] ?? 0 ),
			(int) $state['from'],
			(int) $state['to'],
			$batch_size
		);
		if ( is_wp_error( $ids ) ) {
			flock( $fh, LOCK_UN );
			fclose( $fh );
			click_source_export_abort( $dir, $token );
			wp_send_json_error( $ids->get_error_message() );
		}
		if ( ! $ids ) {
			flock( $fh, LOCK_UN );
			fclose( $fh );
			click_source_export_abort( $dir, $token );
			wp_send_json_error( 'The matching order set changed during export — start the export again.' );
		}
		$deals = click_source_attrib_order_deals_for_ids( $ids );
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				flock( $fh, LOCK_UN );
				fclose( $fh );
				click_source_export_abort( $dir, $token );
				wp_send_json_error( 'An order disappeared during export — start the export again.' );
			}
			$line   = click_source_export_csv_line( array_map( 'click_source_csv_safe', array_values( click_source_attrib_order_row( $order, $deals[ (int) $order_id ] ?? '' ) ) ) );
			$record = false !== $line ? click_source_export_encrypt_line( $line, $key ) : false;
			if ( false === $record || ! click_source_export_write_all( $fh, $record ) ) {
				flock( $fh, LOCK_UN );
				fclose( $fh );
				click_source_export_abort( $dir, $token );
				wp_send_json_error( 'Could not write the encrypted export.' );
			}
			$state['records'] = (int) ( $state['records'] ?? 1 ) + 1;
			$pos++;
			$state['last_id'] = max( (int) ( $state['last_id'] ?? 0 ), (int) $order_id );
		}
		if ( count( $ids ) < $batch_size && $pos < $total ) {
			flock( $fh, LOCK_UN );
			fclose( $fh );
			click_source_export_abort( $dir, $token );
			wp_send_json_error( 'The matching order set changed during export — start the export again.' );
		}
	}
	flock( $fh, LOCK_UN );
	fclose( $fh );
	if ( $pos > $total ) {
		click_source_export_abort( $dir, $token );
		wp_send_json_error( 'The matching order set changed during export — start the export again.' );
	}
	$state['pos']      = $pos;
	$state['complete'] = $pos === $total;
	if ( (int) $state['records'] !== $pos + 1 ) {
		click_source_export_abort( $dir, $token );
		wp_send_json_error( 'The export record count is inconsistent — start the export again.' );
	}
	if ( ! click_source_export_store_state( $token, $state ) ) {
		click_source_export_abort( $dir, $token );
		wp_send_json_error( 'Could not save export progress — start the export again.' );
	}
	@touch( $dir . '/' . $token . '.bin' );

	if ( $state['complete'] ) {
		$url = wp_nonce_url( admin_url( 'admin-ajax.php?action=click_source_export_download&token=' . $token ), 'click_source_export_download' );
		wp_send_json_success( [ 'done' => true, 'token' => $token, 'pos' => $pos, 'total' => $total, 'url' => $url ] );
	}
	wp_send_json_success( [ 'done' => false, 'token' => $token, 'pos' => $pos, 'total' => $total ] );
} );

add_action( 'wp_ajax_click_source_export_download', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'click_source_export_download' );
	$token = isset( $_GET['token'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_GET['token'] ) ) : '';
	$state = get_transient( 'click_source_exp_' . $token );
	if ( ! is_array( $state ) || empty( $state['complete'] ) || (int) ( $state['user'] ?? 0 ) !== get_current_user_id() ) {
		wp_die( 'Export not found, incomplete, expired, or owned by another user.' );
	}
	$key  = base64_decode( (string) ( $state['key'] ?? '' ), true );
	$dir  = click_source_export_dir();
	$path = $dir ? $dir . '/' . $token . '.bin' : '';
	if ( ! $token || false === $key || 32 !== strlen( $key ) || ! $path || ! file_exists( $path ) ) {
		wp_die( 'Export not found (already downloaded, or expired) — run the export again.' );
	}
	$name = 'attribution-orders-' . click_source_attrib_day( $state['from'] ) . '-to-' . click_source_attrib_day( $state['to'] ) . '.csv';
	$fh   = fopen( $path, 'rb' );
	if ( ! $fh ) {
		wp_die( 'Could not open the encrypted export.' );
	}
	$records = 0;
	while ( false !== fgets( $fh ) ) {
		$records++;
	}
	if ( $records !== (int) ( $state['records'] ?? 0 ) ) {
		fclose( $fh );
		click_source_export_abort( $dir, $token );
		wp_die( 'The encrypted export is incomplete — run it again.' );
	}
	rewind( $fh );

	while ( ob_get_level() ) {
		ob_end_clean();
	}
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=' . $name );
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	while ( false !== ( $record = fgets( $fh ) ) ) {
		$line = click_source_export_decrypt_line( $record, $key );
		if ( false === $line ) {
			fclose( $fh );
			click_source_export_abort( $dir, $token );
			exit;
		}
		echo $line;
	}
	fclose( $fh );
	click_source_export_abort( $dir, $token );
	exit;
} );

/**
 * Guard against CSV formula injection: Excel executes cells starting with
 * = + - @ (or tab/CR), and attribution values originate from public URLs.
 * Plain numbers (including negatives like refund totals) pass through intact.
 */
function click_source_csv_safe( $value ) {
	if ( is_int( $value ) || is_float( $value ) ) {
		return $value;
	}
	$value = (string) $value;
	return preg_match( '/^[=+\-@\t\r|]/', $value ) ? "'" . $value : $value;
}

/**
 * 7b) Summary CSV export — the report tables as data: one row per dimension
 *     value with orders, revenue, clicks, and conversion rate.
 */
add_action( 'admin_post_click_source_export_summary', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'click_source_export_summary' );

	list( $from, $to ) = click_source_attrib_range( $_GET );
	if ( click_source_attrib_range_was_clamped() ) {
		wp_die( 'Custom summary ranges are limited to 365 days.', 'Range too large', [ 'response' => 400 ] );
	}
	$data = click_source_attrib_collect_agg( $from, $to, false );

	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=attribution-summary-' . $data['from'] . '-to-' . $data['to'] . '.csv' );

	$out = fopen( 'php://output', 'w' );
	fputcsv( $out, [ 'dimension', 'value', 'orders', 'revenue', 'clicks', 'conv_rate_pct' ] );
	fputcsv( $out, [ 'Total', 'tracked', (int) $data['tracked']['orders'], round( $data['tracked']['revenue'], 2 ), '', '' ] );
	fputcsv( $out, [ 'Total', 'untracked', (int) $data['untracked']['orders'], round( $data['untracked']['revenue'], 2 ), '', '' ] );
	foreach ( $data['groups'] as $label => $rows ) {
		foreach ( $rows as $value => $row ) {
			$clicks = (int) ( $row['clicks'] ?? 0 );
			$orders = (int) ( $row['direct_orders'] ?? $row['orders'] ?? 0 );
			fputcsv( $out, [
				$label,
				click_source_csv_safe( $value ),
				$orders,
				round( (float) ( $row['direct_revenue'] ?? $row['revenue'] ?? 0 ), 2 ),
				$clicks,
				$clicks > 0 ? round( 100 * $orders / $clicks, 1 ) : '',
			] );
		}
	}
	exit;
} );

/**
 * 8) REST API
 *    GET /wp-json/click_source/v1/attribution — aggregate (+ optional detail rows)
 *    GET /wp-json/click_source/v1/links — Tracking Links catalog for external hierarchy
 *    GET /wp-json/wc-click-source/v1/links — the same catalog under a `wc-` namespace (2.0.4),
 *        so WooCommerce's REST authentication (consumer key + secret) serves it.
 *    Auth: WooCommerce manager via Application Password, or the store's WooCommerce
 *        API key on the `wc-` alias.
 *    Responses include plugin_version + export_schema_version for additive adapters.
 */
add_action( 'rest_api_init', function () {
	$manage_woo = function () {
		return current_user_can( 'manage_woocommerce' );
	};

	register_rest_route( 'click_source/v1', '/attribution', [
		'methods'             => 'GET',
		'permission_callback' => $manage_woo,
		'callback'            => function ( $request ) {
			list( $from, $to ) = click_source_attrib_range( $request->get_params() );
			if ( click_source_attrib_range_was_clamped() ) {
				return new WP_Error( 'click_source_range_too_large', 'Custom attribution ranges are limited to 365 days.', [ 'status' => 400 ] );
			}
			$want_detail = rest_sanitize_boolean( $request->get_param( 'detail' ) );
			$page        = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
			if ( ! $want_detail || 1 === $page ) {
				$data         = click_source_attrib_collect_agg( $from, $to );
				$data['tree'] = $data['trees']['Channel'];
			} else {
				$data = [
					'from' => click_source_attrib_day( $from ),
					'to'   => click_source_attrib_day( $to ),
				];
			}
			$data['plugin_version']        = click_source_plugin_version();
			$data['export_schema_version'] = CLICK_SOURCE_EXPORT_SCHEMA_VERSION;
			if ( ! $want_detail ) {
				return $data;
			}
			$per_page = min( 250, max( 1, absint( $request->get_param( 'per_page' ) ?: 100 ) ) );
			$result   = wc_get_orders( [
				'limit'        => $per_page,
				'page'         => $page,
				'paginate'     => true,
				'status'       => [ 'processing', 'completed' ],
				'date_created' => $from . '...' . $to,
				'orderby'      => 'ID',
				'order'        => 'ASC',
			] );
			$data['rows']       = array_map( 'click_source_attrib_order_row', (array) $result->orders );
			$data['pagination'] = [
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => (int) $result->total,
				'total_pages' => (int) $result->max_num_pages,
			];
			$response = new WP_REST_Response( $data );
			$response->header( 'X-WP-Total', (int) $result->total );
			$response->header( 'X-WP-TotalPages', (int) $result->max_num_pages );
			return $response;
		},
		'args'                => [
			'days'     => [ 'sanitize_callback' => 'absint' ],
			'from'     => [ 'sanitize_callback' => 'sanitize_text_field' ],
			'to'       => [ 'sanitize_callback' => 'sanitize_text_field' ],
			'detail'   => [ 'sanitize_callback' => 'rest_sanitize_boolean' ],
			'page'     => [ 'sanitize_callback' => 'absint' ],
			'per_page' => [ 'sanitize_callback' => 'absint' ],
		],
	] );

	$links_route = [
		'methods'             => 'GET',
		'permission_callback' => $manage_woo,
		'callback'            => 'click_source_rest_links_catalog',
		'args'                => [
			'page'     => [ 'sanitize_callback' => 'absint' ],
			'per_page' => [ 'sanitize_callback' => 'absint' ],
			'status'   => [ 'sanitize_callback' => 'sanitize_key' ],
		],
	];
	register_rest_route( 'click_source/v1', '/links', $links_route );

	// 2.0.4: the same catalog under a `wc-` namespace. WooCommerce authenticates
	// its consumer keys on any route whose namespace starts with `wc-` (and, since
	// WooCommerce 11.2, refuses them elsewhere), so a reader holding the store's
	// WooCommerce key can fetch the catalog without a WordPress Application
	// Password, which a store-side change can switch off or break for every
	// account at once, as happened on both stores on 2026-11-01. Same callback,
	// same capability check, same envelope. `click_source/v1` stays: the namespace is
	// frozen and this adds a route rather than renaming one.
	register_rest_route( CLICK_SOURCE_REST_WC_NAMESPACE, '/links', $links_route );
} );

/**
 * Export schema version for external API consumers. 2 = Direct-only (audience /
 * Indirect / Assist fields removed in 1.17.0).
 */
const CLICK_SOURCE_EXPORT_SCHEMA_VERSION = 2;

/**
 * Namespace alias for the catalog route that WooCommerce's REST authentication
 * covers (consumer key + secret). Added in 2.0.4; never served anything else.
 */
const CLICK_SOURCE_REST_WC_NAMESPACE = 'wc-click-source/v1';

function click_source_plugin_version() {
	static $version = null;
	if ( null !== $version ) {
		return $version;
	}
	$data = get_file_data( __FILE__, [ 'Version' => 'Version' ] );
	$version = isset( $data['Version'] ) ? (string) $data['Version'] : '';
	return $version;
}

/**
 * GET /click_source/v1/links — intentional Tracking Links catalog (hierarchy source).
 */
function click_source_rest_links_catalog( WP_REST_Request $request ) {
	$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
	$per_page = min( 250, max( 1, absint( $request->get_param( 'per_page' ) ?: 100 ) ) );
	$status   = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'any' ) );
	$query_args = [
		'post_type'              => 'click_source_link',
		'post_status'            => ( 'any' === $status ) ? [ 'publish', 'draft', 'pending', 'private' ] : $status,
		'posts_per_page'         => $per_page,
		'paged'                  => $page,
		'orderby'                => 'ID',
		'order'                  => 'ASC',
		'update_post_meta_cache' => true,
		'update_post_term_cache' => true,
	];
	$query = new WP_Query( $query_args );
	$links = [];
	foreach ( $query->posts as $post ) {
		$post_id = (int) $post->ID;
		$groups = [];
		$terms  = get_the_terms( $post_id, 'click_source_link_group' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$groups[] = [
					'id'   => (int) $term->term_id,
					'slug' => (string) $term->slug,
					'name' => (string) $term->name,
				];
			}
		}
		$links[] = [
			'id'          => $post_id,
			'stub'        => (string) $post->post_name,
			'title'       => (string) $post->post_title,
			'status'      => (string) $post->post_status,
			'channel'     => (string) get_post_meta( $post_id, '_click_source_ch', true ),
			'outreach'    => (string) get_post_meta( $post_id, '_click_source_md', true ),
			'campaign'    => (string) get_post_meta( $post_id, '_click_source_cmp', true ),
			'execution'   => (string) get_post_meta( $post_id, '_click_source_cr', true ),
			'destination' => (string) get_post_meta( $post_id, '_click_source_dest', true ),
			'clicks'      => (int) get_post_meta( $post_id, '_click_source_clicks', true ),
			'groups'      => $groups,
			'modified_gmt'=> (string) $post->post_modified_gmt,
		];
	}
	$data = [
		'plugin_version'        => click_source_plugin_version(),
		'export_schema_version' => CLICK_SOURCE_EXPORT_SCHEMA_VERSION,
		'links'                 => $links,
		'pagination'            => [
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
		],
	];
	$response = new WP_REST_Response( $data );
	$response->header( 'X-WP-Total', (int) $query->found_posts );
	$response->header( 'X-WP-TotalPages', (int) $query->max_num_pages );
	return $response;
}
