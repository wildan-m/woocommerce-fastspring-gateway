<?php
/**
 * Removes the plugin's own data on uninstall.
 *
 * Order meta written by the gateway stays: it is part of each order's payment record.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name from $wpdb->prefix.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fsg_webhook_events" );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock rows are written outside the options API.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'fsg_order_lock_' ) . '%' ) );

delete_option( 'woocommerce_fastspring_settings' );
delete_option( 'fsg_db_version' );
wp_clear_scheduled_hook( 'fsg_purge_webhook_events' );
