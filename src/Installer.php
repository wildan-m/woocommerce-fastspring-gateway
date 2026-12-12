<?php
/**
 * Activation, upgrades, scheduled clean-up and WooCommerce feature declarations.
 *
 * @package Kernfield\FastSpringGateway
 */

declare( strict_types=1 );

namespace Kernfield\FastSpringGateway;

use Kernfield\FastSpringGateway\Webhook\WpdbEventStore;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the webhook event table and keeps it current.
 */
final class Installer {

	public const DB_VERSION        = '1.0.0';
	public const DB_VERSION_OPTION = 'fsg_db_version';
	public const PURGE_HOOK        = 'fsg_purge_webhook_events';

	/**
	 * Days a webhook event stays in the log. Longer than FastSpring's seven-day retry
	 * window, so a redelivered event is always recognised.
	 */
	public const EVENT_RETENTION_DAYS = 180;

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		self::install_schema();
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Deactivation hook.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}

	/**
	 * Runs the schema upgrade after a plugin update, which does not fire the activation hook.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install_schema();
		}
	}

	/**
	 * Creates or updates the webhook event table.
	 */
	public static function install_schema(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = WpdbEventStore::table_name();
		$collate = $wpdb->get_charset_collate();

		// dbDelta needs two spaces after PRIMARY KEY and one column per line.
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_id varchar(64) NOT NULL,
				event_type varchar(64) NOT NULL,
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				resource_id varchar(64) NOT NULL DEFAULT '',
				live tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'processing',
				message varchar(255) NOT NULL DEFAULT '',
				received_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_id (event_id),
				KEY order_id (order_id),
				KEY received_at (received_at)
			) {$collate};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Declares support for order tables (HPOS) and the cart and checkout blocks.
	 */
	public static function declare_compatibility(): void {
		$features = 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil';
		if ( class_exists( $features ) ) {
			$features::declare_compatibility( 'custom_order_tables', FSG_PLUGIN_FILE, true );
			$features::declare_compatibility( 'cart_checkout_blocks', FSG_PLUGIN_FILE, true );
		}
	}
}
