<?php
/**
 * Derived data only. Frozen order/user attribution meta is kept.
 * WordPress runs this on Delete, not Deactivate.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

wp_clear_scheduled_hook( 'click_source_export_cleanup' );
wp_clear_scheduled_hook( 'click_source_schema_migrate' );
wp_clear_scheduled_hook( 'click_source_drain_click_misses' );
wp_clear_scheduled_hook( 'click_source_retry_agg_sync' );
wp_clear_scheduled_hook( 'click_source_audience_purge' );
wp_clear_scheduled_hook( 'click_source_audience_backfill_cron' );
wp_clear_scheduled_hook( 'click_source_edge_process_outbox' );
wp_clear_scheduled_hook( 'click_source_edge_reconcile_links' );
wp_clear_scheduled_hook( 'click_source_edge_import_clicks' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'click_source_drain_click_misses' );
	as_unschedule_all_actions( 'click_source_retry_agg_sync' );
	as_unschedule_all_actions( 'click_source_audience_purge' );
	as_unschedule_all_actions( 'click_source_audience_backfill_cron' );
	as_unschedule_all_actions( 'click_source_edge_process_outbox' );
	as_unschedule_all_actions( 'click_source_edge_reconcile_links' );
	as_unschedule_all_actions( 'click_source_edge_import_clicks' );
}

foreach ( [ 'clicks', 'agg_days', 'agg_combos', 'edge_outbox', 'edge_clicks' ] as $suffix ) {
	$table = $wpdb->prefix . 'click_source_' . $suffix;
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

$link_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'click_source_link'" );
if ( $link_ids ) {
	foreach ( array_chunk( array_map( 'intval', $link_ids ), 500 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($placeholders)", $chunk ) );
	}
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'click_source_link'" );
}

$tt_ids = $wpdb->get_col( $wpdb->prepare(
	"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
	'click_source_link_group'
) );
if ( $tt_ids ) {
	$placeholders = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($placeholders)", $tt_ids ) );
	$term_ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
		'click_source_link_group'
	) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'click_source_link_group' ) );
	if ( $term_ids ) {
		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->terms} WHERE term_id IN ($placeholders)", $term_ids ) );
	}
}

$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE 'click\\_source\\_%'
	    OR option_name LIKE '_transient_click\\_source\\_%'
	    OR option_name LIKE '_transient_timeout_click\\_source\\_%'"
);

$upload = wp_upload_dir();
if ( empty( $upload['error'] ) ) {
	$dir = trailingslashit( $upload['basedir'] ) . 'click-source-exports';
	if ( is_dir( $dir ) ) {
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}
		@rmdir( $dir );
	}
}
